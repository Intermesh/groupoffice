<?php

namespace go\modules\community\emailfavorites\model;

use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;

class Favoritefolder extends Entity
{
	public $id;
	public $userId;
	public $account_id;
	public $mailbox;
	public $name;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('em_folders_favorites', 'eff');
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('userId', function (Criteria $criteria, $value) {
				$criteria->where('userId', '=', $value);
			});
	}

	protected function internalGetPermissionLevel(): int
	{
		if ($this->userId == go()->getUserId()) {
			return Acl::LEVEL_MANAGE;
		} else {
			return 0;
		}
	}

	/**
	 * Users only see their own favorites
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		return $query->andWhere($query->getTableAlias() . '.userId', '=', $userId ?? go()->getUserId());
	}

	/**
	 * Only the user's own favorites. The owner of a deleted favorite isn't known anymore, so those id's are always sent.
	 */
	protected static function getEntityChangesQuery($sinceModSeq): Query
	{
		return parent::getEntityChangesQuery($sinceModSeq)
			->join('em_folders_favorites', 'eff', 'eff.id = change.entityId', 'LEFT')
			->andWhere((new Criteria())
				->where('eff.userId', '=', go()->getUserId())
				->orWhere('eff.id', 'IS', null));
	}

	protected function canCreate(): bool
	{
		return true;
	}

	public function internalSave(): bool
	{
		return parent::internalSave();
	}
}
