<?php

namespace go\modules\community\documentserver\model;

use go\core\jmap\Entity;
use go\core\mail\Address;
use go\core\model\Acl;
use go\core\model\Module as ModuleModel;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\core\validate\ErrorCode;
use go\modules\community\documentserver\service\DocumentService;
use go\modules\community\files\service\FilesService;

/**
 * An invite for someone without a GroupOffice account to open a file in the editor
 *
 * The guest gets an e-mail with a link that contains a secret token. Only a hash of the token is stored. The guest
 * can do what the invite allows, but never more than the user who created it can do with the file at that moment, see
 * {@see getEffectivePermission()}.
 *
 * Users who may change a file may invite guests to it, and see and revoke its invites. An invite can't be changed
 * after it's created, only revoked. The link can be sent again, which replaces the token.
 */
class DocumentInvite extends Entity
{
	public const PERMISSION_VIEW = 'view';
	public const PERMISSION_COMMENT = 'comment';
	public const PERMISSION_REVIEW = 'review';
	public const PERMISSION_EDIT = 'edit';

	/**
	 * The permissions from low to high
	 */
	public const PERMISSIONS = [self::PERMISSION_VIEW, self::PERMISSION_COMMENT, self::PERMISSION_REVIEW, self::PERMISSION_EDIT];

	public const STATUS_PENDING = 'pending';
	public const STATUS_ACTIVE = 'active';
	public const STATUS_EXPIRED = 'expired';
	public const STATUS_REVOKED = 'revoked';

	public const MAX_GUEST_NAME_LENGTH = 100;

	public ?string $id;

	public string $fileId;

	public string $email;

	/**
	 * One of the PERMISSION_* constants
	 */
	public string $permission = self::PERMISSION_EDIT;

	/**
	 * When the link stops working. Null when it doesn't expire.
	 */
	public ?DateTime $expiresAt = null;

	public ?string $createdBy;

	public ?DateTime $createdAt;

	public ?DateTime $modifiedAt;

	public ?DateTime $revokedAt = null;

	/**
	 * When the guest last opened the document
	 */
	public ?DateTime $lastAccessAt = null;

	/**
	 * The name the guest entered. It's shown as the author of their changes and comments.
	 */
	public ?string $guestName = null;

	protected ?string $passwordHash = null;

	protected string $tokenHash;

	/**
	 * The token of the link, only on the instance that created it, to send the link
	 */
	private ?string $plainToken = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('documentserver_invite', 'di');
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('fileId', function (\go\core\db\Criteria $criteria, $value) {
				$criteria->where('di.fileId', '=', $value);
			});
	}

	public static function readOnlyProps(): array
	{
		return array_merge(parent::readOnlyProps(), ['revokedAt', 'lastAccessAt', 'guestName']);
	}

	/**
	 * The permission level of a user on a file of the files module
	 *
	 * The folders of the files module inherit the access list of their parent when they have none, so this can't be
	 * checked with a join.
	 *
	 * @return int One of the Acl::LEVEL_* constants, 0 without access
	 */
	public static function filePermissionLevel(int $fileId, int $userId): int
	{
		try {
			$file = FilesService::system()->getFile($fileId);
			$aclId = FilesService::system()->getFolder($file->folderId)->aclId;
		} catch (\go\core\exception\NotFound) {
			return 0;
		}
		if (!$aclId) {
			return 0;
		}

		if (User::isAdminById($userId)) {
			return Acl::LEVEL_MANAGE;
		}

		return (int) \GO\Base\Model\Acl::getUserPermissionLevel($aclId, $userId);
	}

	/**
	 * The files with invites that a user may change
	 *
	 * @return int[]
	 */
	private static function writableFileIds(int $userId): array
	{
		$fileIds = go()->getDbConnection()->selectSingleValue('DISTINCT fileId')->from('documentserver_invite')->all();
		return array_values(array_filter(
			array_map('intval', $fileIds),
			fn(int $fileId) => self::filePermissionLevel($fileId, $userId) >= Acl::LEVEL_WRITE
		));
	}

	/**
	 * Only invites of files the user may change are found
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$userId = (int) ($userId ?? go()->getUserId());
		if (!User::isAdminById($userId)) {
			$query->andWhere('di.fileId', 'IN', self::writableFileIds($userId) ?: [0]);
		}
		return $query;
	}

	/**
	 * Users who may change the file may manage its invites. Others don't see them, because they contain e-mail
	 * addresses.
	 */
	protected function internalGetPermissionLevel(): int
	{
		if (empty($this->fileId)) {
			return 0;
		}

		return self::filePermissionLevel((int) $this->fileId, (int) go()->getUserId()) >= Acl::LEVEL_WRITE ? Acl::LEVEL_MANAGE : 0;
	}

	/**
	 * Set a password the guest must enter. An empty password removes it. Only on create.
	 */
	public function setPassword(?string $password): void
	{
		$this->passwordHash = $password === null || $password === '' ? null : \go\core\util\Password::hash($password);
	}

	/**
	 * Whether the guest must enter a password
	 */
	public function getHasPassword(): bool
	{
		return isset($this->passwordHash);
	}

	/**
	 * Check the password of the guest
	 */
	public function checkPassword(string $password): bool
	{
		return isset($this->passwordHash) && password_verify($password, $this->passwordHash);
	}

	/**
	 * Revoke the invite. It can't be undone.
	 */
	public function setRevoked(bool $revoked): void
	{
		if ($revoked && !isset($this->revokedAt)) {
			$this->revokedAt = new DateTime();
		}
	}

	public function getRevoked(): bool
	{
		return isset($this->revokedAt);
	}

	/**
	 * Pending, active, expired or revoked
	 */
	public function getStatus(): string
	{
		return match (true) {
			isset($this->revokedAt) => self::STATUS_REVOKED,
			$this->isExpired() => self::STATUS_EXPIRED,
			isset($this->lastAccessAt) => self::STATUS_ACTIVE,
			default => self::STATUS_PENDING
		};
	}

	public function isExpired(): bool
	{
		return isset($this->expiresAt) && $this->expiresAt < new DateTime();
	}

	/**
	 * Whether the link can be used: not revoked and not expired
	 */
	public function isUsable(): bool
	{
		return !isset($this->revokedAt) && !$this->isExpired();
	}

	/**
	 * Hash of a token, as stored
	 */
	public static function hashToken(string $token): string
	{
		return hash('sha256', $token);
	}

	/**
	 * Check the token of a link
	 */
	public function checkToken(string $token): bool
	{
		return $token !== '' && hash_equals($this->tokenHash, self::hashToken($token));
	}

	/**
	 * A short value that changes when the token is replaced, so sessions of the old link stop working
	 */
	public function getTokenGeneration(): string
	{
		return substr($this->tokenHash, 0, 16);
	}

	/**
	 * Make a new token. The old link stops working.
	 */
	private function newToken(): void
	{
		$this->plainToken = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
		$this->tokenHash = self::hashToken($this->plainToken);
	}

	/**
	 * The link for the guest. Only known on the instance that made the token.
	 *
	 * It's not a getter, so it's never sent to the browser of the user who invites: only the guest gets the link.
	 */
	public function link(): ?string
	{
		if (!isset($this->plainToken)) {
			return null;
		}
		return rtrim(go()->getSettings()->URL, '/') . '/api/page.php/community/documentserver/guest/' . $this->id . '#' . $this->plainToken;
	}

	/**
	 * The highest permission the user who created the invite can give on the file now
	 *
	 * Null when that user has no access to the file anymore.
	 */
	public static function maxPermission(int $fileId, int $userId): ?string
	{
		$level = self::filePermissionLevel($fileId, $userId);
		if ($level < Acl::LEVEL_READ) {
			return null;
		}

		$user = User::findById($userId, ['id', 'enabled']);
		if (!$user || !$user->enabled) {
			return null;
		}

		$file = FilesService::system()->getFile($fileId);
		$module = ModuleModel::findByName('community', 'documentserver');
		if ($level >= Acl::LEVEL_WRITE && Document::canEditDocument($file) && !$file->isTemporary
			&& $module && !empty($module->getUserRights($userId)->mayEdit)) {
			return self::PERMISSION_EDIT;
		}

		return self::PERMISSION_VIEW;
	}

	/**
	 * The lower of two permissions
	 */
	public static function minPermission(string $a, string $b): string
	{
		return array_search($a, self::PERMISSIONS, true) <= array_search($b, self::PERMISSIONS, true) ? $a : $b;
	}

	/**
	 * What the guest can do now: what the invite allows, but never more than its creator can do with the file
	 *
	 * Null when the guest can't open the file: the invite is revoked or expired, or its creator lost access.
	 */
	public function getEffectivePermission(): ?string
	{
		if (!$this->isUsable()) {
			return null;
		}

		$max = self::maxPermission((int) $this->fileId, (int) $this->createdBy);
		return $max === null ? null : self::minPermission($this->permission, $max);
	}

	protected function internalValidate()
	{
		if ($this->isNew()) {
			$this->validateNew();
		} else {
			foreach (['fileId', 'email', 'permission', 'expiresAt', 'passwordHash'] as $prop) {
				if ($this->isModified($prop)) {
					$this->setValidationError($prop, ErrorCode::FORBIDDEN, go()->t("An invite can't be changed. Revoke it and invite again.", "community", "documentserver"));
				}
			}
		}

		parent::internalValidate();
	}

	private function validateNew(): void
	{
		if (empty(Settings::get()->documentServerSecret)) {
			$this->setValidationError('fileId', ErrorCode::INVALID_INPUT, go()->t("Guests can only be invited when a server secret is configured.", "community", "documentserver"));
		}

		$this->email = trim($this->email ?? '');
		if (!filter_var($this->email, FILTER_VALIDATE_EMAIL) || strlen($this->email) > 190) {
			$this->setValidationError('email', ErrorCode::INVALID_INPUT, go()->t("Enter a valid e-mail address.", "community", "documentserver"));
		}

		if (!in_array($this->permission, self::PERMISSIONS, true)) {
			$this->setValidationError('permission', ErrorCode::INVALID_INPUT, go()->t("Choose a valid permission.", "community", "documentserver"));
			return;
		}

		if (isset($this->expiresAt) && $this->expiresAt < new DateTime()) {
			$this->setValidationError('expiresAt', ErrorCode::INVALID_INPUT, go()->t("The expiry date must be in the future.", "community", "documentserver"));
		}

		// Only users who may change the file invite, and they can't give more than they can do
		$userId = (int) go()->getUserId();
		$max = self::maxPermission((int) $this->fileId, $userId);
		if ($max === null || self::filePermissionLevel((int) $this->fileId, $userId) < Acl::LEVEL_WRITE
			|| self::minPermission($this->permission, $max) !== $this->permission) {
			$this->setValidationError('permission', ErrorCode::FORBIDDEN, go()->t("You can't give a guest more permission than you have on this file.", "community", "documentserver"));
		}
	}

	protected function internalSave(): bool
	{
		$isNew = $this->isNew();
		$revoked = !$isNew && $this->isModified('revokedAt') && isset($this->revokedAt);

		if ($isNew) {
			$this->newToken();
		}

		if (!parent::internalSave()) {
			return false;
		}

		if ($isNew) {
			Audit::log(Audit::INVITE_CREATE, (int) $this->fileId, (int) $this->id, null, ['email' => $this->email, 'permission' => $this->permission]);
			return $this->sendLink();
		}

		if ($revoked) {
			Audit::log(Audit::INVITE_REVOKE, (int) $this->fileId, (int) $this->id);
			$this->disconnect();
		}

		return true;
	}

	/**
	 * Send the link again with a new token. The old link stops working, and a guest who has the document open is
	 * disconnected.
	 */
	public function resend(): bool
	{
		if (!$this->isUsable()) {
			$this->setValidationError('id', ErrorCode::INVALID_INPUT, go()->t("A revoked or expired invite can't be sent again.", "community", "documentserver"));
			return false;
		}

		$this->newToken();
		if (!$this->save()) {
			return false;
		}

		Audit::log(Audit::INVITE_RESEND, (int) $this->fileId, (int) $this->id);
		$this->disconnect();
		return $this->sendLink();
	}

	/**
	 * Disconnect the guest from the open session of the file, with the "drop" command
	 *
	 * Failures are logged: the guest can't open the document again anyway, because the link and their session
	 * don't work anymore.
	 */
	private function disconnect(): void
	{
		$session = EditSession::findOpen((int) $this->fileId);
		if ($session) {
			self::drop($session, [Author::guest((int) $this->id)]);
		}
	}

	/**
	 * @param string[] $authorIds The editor user ids of the guests, see {@see Author}
	 */
	private static function drop(EditSession $session, array $authorIds): void
	{
		try {
			$response = (new DocumentService())->command('drop', ['key' => $session->docKey, 'users' => array_values($authorIds)]);
			// 1 means the document server has no open document with the key anymore
			if (!in_array($response['error'], [0, 1], true)) {
				\go\core\ErrorHandler::log("Document server: drop of " . implode(', ', $authorIds) . " failed with error " . $response['error']);
			}
		} catch (\Exception $e) {
			\go\core\ErrorHandler::logException($e);
		}
	}

	/**
	 * The guests in a session whose invite doesn't work anymore: it expired or was revoked or deleted, or the user who
	 * invited them can't open the file anymore
	 *
	 * @return string[] Their editor user ids, see {@see Author}
	 */
	public static function unusableGuests(EditSession $session): array
	{
		$unusable = [];
		foreach ($session->getConnectedUsers() as $authorId) {
			$inviteId = Author::inviteId((string) $authorId);
			if ($inviteId === null) {
				continue;
			}
			$invite = self::findById($inviteId);
			if (!$invite || (int) $invite->fileId !== (int) $session->fileId || $invite->getEffectivePermission() === null) {
				$unusable[] = (string) $authorId;
			}
		}
		return $unusable;
	}

	/**
	 * Disconnect the guests who have the document open while their invite doesn't work anymore
	 *
	 * An invite that expires doesn't end the connection that the guest already has with the document server. This is
	 * called when the document server reports who is connected, and for all open sessions by garbage collection.
	 *
	 * @return int The number of guests that were disconnected
	 */
	public static function disconnectUnusableGuests(EditSession $session): int
	{
		$unusable = self::unusableGuests($session);
		if (!empty($unusable)) {
			self::drop($session, $unusable);
		}
		return count($unusable);
	}

	/**
	 * Send the link to the guest
	 */
	private function sendLink(): bool
	{
		try {
			$fileName = FilesService::system()->getFile((int) $this->fileId)->name;
		} catch (\go\core\exception\NotFound) {
			$fileName = '';
		}
		$user = go()->getAuthState()->getUser(['id', 'displayName', 'email']);
		$settings = go()->getSettings();

		$userName = $user ? $user->displayName : $settings->title;
		$replace = [
			'{name}' => $userName,
			'{file}' => $fileName,
			'{link}' => $this->link(),
			'{expires}' => isset($this->expiresAt) ? $this->expiresAt->toUserFormat(true) : ''
		];

		$body = go()->t("{name} invited you to open the document \"{file}\" in the browser. You don't need an account.\n\nOpen the document: {link}", "community", "documentserver");
		if (isset($this->expiresAt)) {
			$body .= "\n\n" . go()->t("The link works until {expires}.", "community", "documentserver");
		}
		if (isset($this->passwordHash)) {
			$body .= "\n\n" . go()->t("You also need a password. Ask {name} for it.", "community", "documentserver");
		}

		$message = go()->getMailer()->compose()
			->setFrom($settings->systemEmail, $userName . ' (' . $settings->title . ')')
			->setTo(new Address($this->email))
			->setSubject(strtr(go()->t("{name} invited you to \"{file}\"", "community", "documentserver"), $replace))
			->setBody(strtr($body, $replace));

		if ($user && !empty($user->email)) {
			$message->setReplyTo(new Address($user->email, $user->displayName));
		}

		try {
			$message->send();
		} catch (\Exception $e) {
			\go\core\ErrorHandler::logException($e);
			$this->setValidationError('email', ErrorCode::GENERAL, go()->t("The invitation couldn't be sent.", "community", "documentserver"));
			return false;
		}

		return true;
	}
}
