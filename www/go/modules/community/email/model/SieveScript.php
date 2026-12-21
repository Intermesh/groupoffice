<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;

/**
 * A Sieve script of an e-mail account, which filters the incoming mail on the server (RFC 9661)
 *
 * The scripts live on the ManageSieve server. The table is an index of them, which {@see \go\modules\community\email\sieve\ScriptIndex}
 * updates from the server, so clients get the changes with SieveScript/changes. The content is a blob. All changes go
 * through the controller, which makes them on the server first: none of the properties can be set like those of
 * other entities.
 *
 * Filters are account settings, like in the old sieve module: reading and changing them needs manage permission on the
 * account.
 *
 * @link https://www.rfc-editor.org/rfc/rfc9661.html#section-2
 */
class SieveScript extends AclItemEntity
{
	/**
	 * The permission level on the account that filters need
	 */
	const LEVEL = Acl::LEVEL_MANAGE;

	public ?string $id;

	protected ?int $emailAccountId = null;

	protected string $name = '';

	protected string $blobId = '';

	protected bool $isActive = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_sieve_script');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['emailAccountId' => 'id'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('emailAccountId', function (Criteria $criteria, $value) {
				$criteria->where('emailAccountId', '=', $value);
			})
			->addText('name', function (Criteria $criteria, $comparator, $value, Query $query) {
				$criteria->where('name', $comparator, $value);
			})
			->add('isActive', function (Criteria $criteria, $value) {
				$criteria->where('isActive', '=', (bool) $value);
			});
	}

	/**
	 * Only users with manage permission on the account find the scripts
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		return parent::applyAclToQuery($query, max($level, self::LEVEL), $userId, $groups);
	}

	/**
	 * The level on the account, or none without manage permission
	 */
	protected function internalGetPermissionLevel(): int
	{
		$level = parent::internalGetPermissionLevel();
		return $level >= self::LEVEL ? $level : 0;
	}

	public function getEmailAccountId(): ?string
	{
		return isset($this->emailAccountId) ? (string) $this->emailAccountId : null;
	}

	/**
	 * The name of the script on the server. Unique within the account and case sensitive.
	 */
	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * The blob with the content of the script
	 */
	public function getBlobId(): string
	{
		return $this->blobId;
	}

	/**
	 * Whether this is the script that filters the incoming mail. One script of an account at most is active.
	 */
	public function getIsActive(): bool
	{
		return $this->isActive;
	}

	/**
	 * Take the state of the server, for {@see \go\modules\community\email\sieve\ScriptIndex}
	 *
	 * Not a setter, so clients can't set the properties.
	 */
	public function applyServerState(int $emailAccountId, string $name, string $blobId, bool $isActive): void
	{
		$this->emailAccountId = $emailAccountId;
		$this->name = $name;
		$this->blobId = $blobId;
		$this->isActive = $isActive;
	}
}
