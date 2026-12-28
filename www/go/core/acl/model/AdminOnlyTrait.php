<?php
namespace go\core\acl\model;

use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\core\orm\Query;

/**
 * For entities with system settings that only administrators may read and change
 *
 * Without it every logged-in user can read an entity that extends {@see \go\core\jmap\Entity}. It only applies to the
 * API: the server can still find and save these entities for any user.
 */
trait AdminOnlyTrait
{
	protected function internalGetPermissionLevel(): int
	{
		return go()->getAuthState()?->isAdmin() ? Acl::LEVEL_MANAGE : 0;
	}

	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$isAdmin = isset($groups) ? in_array(Group::ID_ADMINS, $groups) : User::isAdminById((int) ($userId ?? go()->getUserId()));

		return $isAdmin ? $query : $query->andWhere('1 = 0');
	}
}
