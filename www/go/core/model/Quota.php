<?php

namespace go\core\model;

use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\orm\EntityType;
use go\core\orm\exception\SaveException;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;

/**
 * A quota of a user, as JMAP Quota (RFC 9425)
 *
 * Modules provide the quotas: they listen to {@see self::EVENT_REFRESH} and call {@see self::put()} for the user, or
 * {@see self::remove()} when the user has no such quota. The quotas are refreshed when the user asks for them, so a
 * change shows in the state of Quota then. Modules may also call put() when the usage changes.
 *
 * A user only sees their own quotas. There's no Quota/set: the RFC doesn't cover managing quotas, and the modules have
 * their own settings for them. GroupOffice doesn't keep the capabilities of a request, so "types" isn't filtered by
 * them as the RFC asks.
 *
 * @link https://www.rfc-editor.org/rfc/rfc9425.html
 */
class Quota extends Entity
{
	/**
	 * Fired with the user ID before the quotas of a user are read. Listeners call put() or remove() for that user.
	 */
	const EVENT_REFRESH = 'refresh';

	const RESOURCE_COUNT = 'count';
	const RESOURCE_OCTETS = 'octets';

	const SCOPE_ACCOUNT = 'account';

	public ?string $id;

	protected ?int $userId = null;

	/**
	 * Identifies the quota of a module for the user, like "community/files". It's not sent to the client.
	 */
	protected string $provider = '';

	public string $name = '';

	public ?string $description = null;

	/**
	 * "count" or "octets"
	 */
	public string $resourceType = self::RESOURCE_OCTETS;

	/**
	 * Only "account" for now: quotas of the domain or the server should only be visible to admins
	 */
	public string $scope = self::SCOPE_ACCOUNT;

	/**
	 * The data types it counts, comma separated in the table
	 */
	protected string $types = '';

	public int $used = 0;

	public int $hardLimit = 0;

	public ?int $warnLimit = null;

	public ?int $softLimit = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('core_quota', 'quota');
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('name', function (Criteria $criteria, $value) {
				$criteria->where('name', 'LIKE', '%' . $value . '%');
			})
			->add('scope', function (Criteria $criteria, $value) {
				$criteria->where('scope', '=', $value);
			})
			->add('resourceType', function (Criteria $criteria, $value) {
				$criteria->where('resourceType', '=', $value);
			})
			->add('type', function (Criteria $criteria, $value) {
				// the list is comma separated
				$value = (string) $value;
				$criteria->where((new Criteria())
					->where('types', '=', $value)
					->orWhere('types', 'LIKE', $value . ',%')
					->orWhere('types', 'LIKE', '%,' . $value)
					->orWhere('types', 'LIKE', '%,' . $value . ',%'));
			});
	}

	/**
	 * The data types it counts, like ["FileNode"]
	 *
	 * @return string[]
	 */
	public function getTypes(): array
	{
		return $this->types === '' ? [] : explode(',', $this->types);
	}

	/**
	 * Only the user's own quotas
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$query->andWhere($query->getTableAlias() . '.userId', '=', $userId ?? go()->getUserId());
		return $query;
	}

	protected function internalGetPermissionLevel(): int
	{
		// read only: modules change quotas with put()
		return $this->userId !== null && $this->userId === (int) go()->getUserId() ? Acl::LEVEL_READ : 0;
	}

	/**
	 * Only the changes of the user's own quotas. A destroyed quota is gone from the table, so it shows for everyone, but
	 * only with its ID.
	 */
	protected static function getEntityChangesQuery($sinceModSeq): Query
	{
		return parent::getEntityChangesQuery($sinceModSeq)
			->join('core_quota', 'q', 'q.id = change.entityId', 'LEFT')
			->andWhere((new Criteria())->where('q.userId', '=', (int) go()->getUserId())->orWhere('q.id', 'IS', null));
	}

	/**
	 * Let the modules refresh the quotas of a user, and write the changes
	 */
	public static function refresh(int $userId): void
	{
		static::fireEvent(self::EVENT_REFRESH, $userId);
		// changes are written at the end of a /set or of the request; the state must show them now
		EntityType::push();
	}

	/**
	 * Create or update the quota of a module for a user. Nothing is saved, and the state doesn't change, when nothing
	 * changed.
	 *
	 * @param string $provider Identifies the quota of the module for the user, like "community/files"
	 * @param array{name: string, types: string[], used: int, hardLimit: int, resourceType?: string, description?: ?string, warnLimit?: ?int, softLimit?: ?int} $values
	 * @throws SaveException
	 */
	public static function put(int $userId, string $provider, array $values): void
	{
		$quota = static::find()->where(['userId' => $userId, 'provider' => $provider])->single();
		if (!$quota) {
			$quota = new self();
			$quota->userId = $userId;
			$quota->provider = $provider;
		}
		$quota->types = implode(',', $values['types']);
		unset($values['types']);
		foreach ($values as $name => $value) {
			$quota->$name = $value;
		}
		if ($quota->isNew() || $quota->isModified()) {
			if (!$quota->save()) {
				throw new SaveException($quota);
			}
		}
	}

	/**
	 * Remove the quota of a module for a user, when the user has none
	 */
	public static function remove(int $userId, string $provider): void
	{
		static::delete(['userId' => $userId, 'provider' => $provider]);
	}
}
