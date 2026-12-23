<?php

namespace GO\Site\Model;

use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;

/**
 * Permissions of records that belong to a website and don't have an ACL of their own, like content and menus.
 *
 * Changing and deleting always needs permission on the website. Reading a record doesn't, because the public website
 * shows it to guests. Controllers of the backend must call {@see requireSitePermission()} before they return a record.
 */
trait SitePermissionTrait
{
	/**
	 * The id's of the websites the user needs permission for: the current one, the one before a move and the one of the
	 * parent.
	 *
	 * @return int[]
	 */
	abstract public function getPermissionSiteIds(): array;

	public function checkPermissionLevel($level)
	{
		return $level <= Acl::READ_PERMISSION || $this->checkSitePermission($level);
	}

	public function checkSitePermission(int $level): bool
	{
		if (\GO::$ignoreAclPermissions || (\GO::user() && \GO::user()->isAdmin())) {
			return true;
		}

		$ids = $this->getPermissionSiteIds();
		foreach ($ids as $id) {
			$site = Site::model()->findByPk($id, false, true);
			if (!$site || !$site->checkPermissionLevel($level)) {
				return false;
			}
		}

		return !empty($ids);
	}

	/**
	 * @throws AccessDenied
	 */
	public function requireSitePermission(int $level): void
	{
		if (!$this->checkSitePermission($level)) {
			throw new AccessDenied();
		}
	}
}
