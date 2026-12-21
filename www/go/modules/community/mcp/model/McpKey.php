<?php

namespace go\modules\community\mcp\model;

use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\jmap\Router;
use go\core\model\Acl;
use go\core\model\AppPassword;
use go\core\model\OauthClient;
use go\core\model\Principal;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\orm\Relation;
use go\core\util\DateTime;
use go\core\validate\ErrorCode;
use go\modules\community\mcp\Server;

/**
 * Key that an AI client uses to connect to the MCP server
 *
 * The client acts as the owner of the key and only reaches the entity types picked in {@see $entities}. The key isn't
 * a core token, so it doesn't work on the JMAP API.
 */
class McpKey extends Entity
{
	/**
	 * Entities that create or hold credentials. An AI client could create a key for itself that isn't limited to its
	 * connection, or read and change the passwords of e-mail accounts, so they can never be picked as a whole entity
	 * type. Single e-mail accounts are picked through the e-mail tool provider.
	 */
	const EXCLUDED_CLASSES = [
		self::class,
		AppPassword::class,
		OauthClient::class,
		'go\\modules\\community\\apikeys\\model\\Key',
		'GO\\Email\\Model\\Account',
		// the entity type of the accounts of both e-mail modules
		'go\\modules\\community\\email\\model\\EmailAccount',
		// The mail of the new e-mail module. Picked as a whole they would give every account of the user instead of the
		// picked ones, and EmailSubmission sends mail, which an assistant must never do. The e-mail tools give them per
		// picked account.
		'go\\modules\\community\\email\\model\\Email',
		'go\\modules\\community\\email\\model\\Mailbox',
		'go\\modules\\community\\email\\model\\Thread',
		'go\\modules\\community\\email\\model\\Identity',
		'go\\modules\\community\\email\\model\\EmailSubmission',
		// filters can redirect mail to any address, and the automatic reply sends mail
		'go\\modules\\community\\email\\model\\SieveScript',
		'go\\modules\\community\\email\\model\\VacationResponse',
		// the private keys of the accounts decrypt and sign mail, and the public certificates choose who can read it
		'go\\modules\\community\\smime\\model\\SmimeCertificate',
		'go\\modules\\community\\smime\\model\\SmimePublicCertificate'
	];

	/**
	 * Entities every key may read without picking them. Principal finds people, like the participants of an event.
	 */
	const ALWAYS_READABLE_CLASSES = [
		Principal::class
	];

	/**
	 * A key expires after this many days when no expiry date is given
	 */
	const DEFAULT_LIFETIME_DAYS = 90;

	const TOKEN_PREFIX = 'gomcp_';

	public ?string $id;

	public string $userId;

	public string $name;

	protected ?string $secretHash = null;

	/**
	 * The OAuth client of an AI assistant that connected with OAuth, like claude.ai. Such a key has no secret: the
	 * assistant uses OAuth access tokens. Null for a key that the user created.
	 */
	public ?string $oauthClientId = null;

	public ?DateTime $createdAt;

	public ?DateTime $expiresAt;

	public ?DateTime $lastUsedAt;

	/** @var McpKeyEntity[] */
	public array $entities = [];

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("mcp_key", "mk")
			->add("entities", Relation::array(McpKeyEntity::class)->keys(['id' => 'keyId']));
	}

	public static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('user', function (Criteria $criteria, $value) {
				$criteria->where('userId', '=', $value);
			});
	}

	/**
	 * Non admins only see their own keys
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$userId = $userId ?? go()->getUserId();
		if (!User::isAdminById($userId)) {
			$query->andWhere('mk.userId', '=', $userId);
		}

		return $query;
	}

	protected function internalGetPermissionLevel(): int
	{
		if ($this->userId == go()->getUserId() || go()->getAuthState()->isAdmin()) {
			return Acl::LEVEL_MANAGE;
		}
		return 0;
	}

	/**
	 * The generated secret, only on the instance that created the key
	 */
	private ?string $plainSecret = null;

	/**
	 * The token to give to the AI client. Only returned in the response of the request that created the key. It's
	 * never stored.
	 */
	public function getToken(): ?string
	{
		if (!isset($this->plainSecret) || !isset($this->id)) {
			return null;
		}
		return self::TOKEN_PREFIX . $this->id . '_' . $this->plainSecret;
	}

	/**
	 * The secret is a long random string, so a fast hash is enough. A slow one would cost CPU on every request.
	 */
	private static function hashSecret(string $secret): string
	{
		return hash('sha256', $secret);
	}

	/**
	 * Find the key of a token
	 *
	 * @param string $token The token as given to the AI client
	 * @return self|null Null when the token is invalid or the key expired
	 */
	public static function findByToken(string $token): ?self
	{
		if (!preg_match('/^' . self::TOKEN_PREFIX . '(\d+)_([a-f0-9]{64})$/', $token, $matches)) {
			return null;
		}

		$key = self::findById($matches[1]);
		if (!$key || !isset($key->secretHash) || !hash_equals($key->secretHash, self::hashSecret($matches[2]))) {
			return null;
		}

		if ($key->isExpired()) {
			return null;
		}

		return $key;
	}

	/**
	 * Whether the key may no longer be used
	 */
	public function isExpired(): bool
	{
		return isset($this->expiresAt) && $this->expiresAt <= new DateTime();
	}

	/**
	 * Record that the key was used today
	 *
	 * Written directly, without a save, so a request doesn't change the key's modification sequence.
	 */
	public function markUsed(): void
	{
		$today = new DateTime('today');
		if (isset($this->lastUsedAt) && $this->lastUsedAt->format('Y-m-d') == $today->format('Y-m-d')) {
			return;
		}
		go()->getDbConnection()->update('mcp_key', ['lastUsedAt' => $today], ['id' => $this->id])->execute();
		$this->lastUsedAt = $today;
	}

	/**
	 * Find the picked entity type of a name
	 *
	 * @param string $entityName For example "CalendarEvent"
	 * @return McpKeyEntity|null Null when the entity type wasn't picked for this key. An entity of
	 *   {@see ALWAYS_READABLE_CLASSES} that wasn't picked is returned read only.
	 */
	public function findEntity(string $entityName): ?McpKeyEntity
	{
		if (!EntityType::existsByName($entityName)) {
			return null;
		}
		$entityType = EntityType::findByName($entityName);
		if (self::isExcluded($entityType)) {
			return null;
		}
		foreach ($this->getAllEntities() as $entity) {
			if ($entity->entityTypeId == $entityType->getId()) {
				return $entity;
			}
		}
		return null;
	}

	/**
	 * The picked entities and the ones every key may read
	 *
	 * @return McpKeyEntity[]
	 */
	public function getAllEntities(): array
	{
		// Single items of a tool provider, like an e-mail account, never give access to the whole entity type. Entity
		// types that can't be picked anymore, like one picked before it was excluded, are left out.
		$all = array_values(array_filter($this->entities, function ($e) {
			if (isset($e->entityId)) {
				return false;
			}
			try {
				return !self::isExcluded(EntityType::findById((int) $e->entityTypeId));
			} catch (\Exception $ex) {
				return false;
			}
		}));
		$picked = array_map(fn($e) => (string) $e->entityTypeId, $all);
		foreach (self::ALWAYS_READABLE_CLASSES as $cls) {
			$id = (string) $cls::entityType()->getId();
			if (!in_array($id, $picked)) {
				$entity = new McpKeyEntity($this);
				$entity->entityTypeId = $id;
				$entity->mayWrite = false;
				$all[] = $entity;
			}
		}
		return $all;
	}

	/**
	 * The picked items of a tool provider's entity type, like the e-mail accounts
	 *
	 * @return McpKeyEntity[]
	 */
	public function getItems(int|string $entityTypeId): array
	{
		return array_values(array_filter($this->entities, fn($e) => isset($e->entityId) && (string) $e->entityTypeId === (string) $entityTypeId));
	}

	/**
	 * The picked item of a tool provider, or null when it isn't picked for this key
	 */
	public function findItem(int|string $entityTypeId, int|string $entityId): ?McpKeyEntity
	{
		foreach ($this->getItems($entityTypeId) as $item) {
			if ((string) $item->entityId === (string) $entityId) {
				return $item;
			}
		}
		return null;
	}

	/**
	 * Whether an entity type can never be picked
	 */
	public static function isExcluded(EntityType $entityType): bool
	{
		return in_array(ltrim($entityType->getClassName(), '\\'), self::EXCLUDED_CLASSES);
	}

	/**
	 * Whether an entity type has a JMAP controller, so an AI client can call its methods
	 */
	public static function isPickable(EntityType $entityType): bool
	{
		return !self::isExcluded($entityType)
			// The items of a tool provider are picked one by one
			&& !Server::toolProvider($entityType->getId())
			&& Router::isRoutableController(Router::entityControllerClass($entityType));
	}

	protected function init()
	{
		parent::init();

		// The owner is known before the permission check of a create
		if ($this->isNew() && !isset($this->userId) && go()->getUserId()) {
			$this->userId = (string) go()->getUserId();
		}
	}

	protected function internalValidate()
	{
		if ($this->isNew() && !isset($this->userId)) {
			$this->setValidationError('userId', ErrorCode::REQUIRED, go()->t("An MCP key needs an owner", "community", "mcp"));
		}

		if (!$this->isNew() && $this->isModified('userId')) {
			$this->setValidationError('userId', ErrorCode::FORBIDDEN, go()->t("The owner of an MCP key can't be changed", "community", "mcp"));
		}

		if ($this->isModified('userId') && $this->userId != go()->getUserId() && !go()->getAuthState()->isAdmin()) {
			$this->setValidationError('userId', ErrorCode::FORBIDDEN, go()->t("You can only create MCP keys for yourself", "community", "mcp"));
		}

		if ($this->isNew() && !isset($this->expiresAt)) {
			$this->expiresAt = new DateTime('+' . self::DEFAULT_LIFETIME_DAYS . ' days');
		}

		if (!isset($this->expiresAt)) {
			$this->setValidationError('expiresAt', ErrorCode::REQUIRED, go()->t("An MCP key needs an expiry date", "community", "mcp"));
		}

		if ($this->isModified('entities')) {
			foreach ($this->entities as $entity) {
				if (!$this->isValidEntity($entity)) {
					$this->setValidationError('entities', ErrorCode::INVALID_INPUT, str_replace('{entity}', $entity->entityTypeId . (isset($entity->entityId) ? '/' . $entity->entityId : ''), go()->t("This item can't be used by an AI assistant: {entity}", "community", "mcp")));
					break;
				}
			}
		}

		parent::internalValidate();
	}

	/**
	 * Whether a picked entity type or item may be used
	 *
	 * An item of a tool provider is only checked when it's added or gets write access. When the user lost access to it
	 * later, the key can still be saved: the tools refuse the item on every call.
	 */
	private function isValidEntity(McpKeyEntity $entity): bool
	{
		try {
			$entityType = EntityType::findById((int) $entity->entityTypeId);
		} catch (\Exception $e) {
			$entityType = null;
		}
		if (!$entityType) {
			return false;
		}

		if (!isset($entity->entityId)) {
			return self::isPickable($entityType);
		}

		$provider = Server::toolProvider($entityType->getId());
		if (!$provider) {
			return false;
		}

		foreach ($this->isNew() ? [] : $this->getOldValue('entities') as $old) {
			if ((string) $old->entityTypeId === (string) $entity->entityTypeId && (string) $old->entityId === (string) $entity->entityId && ($old->mayWrite || !$entity->mayWrite)) {
				return true;
			}
		}

		return $provider->mayPick((string) $entity->entityId, $entity->mayWrite);
	}

	protected function internalSave(): bool
	{
		// A key of an OAuth client has no secret
		if ($this->isNew() && !isset($this->oauthClientId)) {
			$this->plainSecret = bin2hex(random_bytes(32));
			$this->secretHash = self::hashSecret($this->plainSecret);
		}

		return parent::internalSave();
	}

	public static function readOnlyProps(): array
	{
		return array_merge(parent::readOnlyProps(), ['createdAt', 'lastUsedAt', 'oauthClientId']);
	}

	/**
	 * Deleting the key of an OAuth client revokes its tokens, so the AI assistant can't connect anymore
	 */
	protected static function internalDelete(Query $query): bool
	{
		$grants = go()->getDbConnection()->select('mk.userId, mk.oauthClientId')->from('mcp_key', 'mk')
			->where('mk.id', 'IN', (clone $query)->selectSingleValue('mk.id'))
			->andWhere('mk.oauthClientId', 'IS NOT', null)
			->all();

		foreach ($grants as $grant) {
			foreach (['core_oauth_access_token', 'core_oauth_refresh_token'] as $table) {
				go()->getDbConnection()->delete($table, ['userIdentifier' => $grant['userId'], 'clientId' => $grant['oauthClientId']])->execute();
			}
		}

		return parent::internalDelete($query);
	}
}
