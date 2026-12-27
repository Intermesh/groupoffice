<?php
	/*
	 * Copyright Intermesh BV.
	 *
	 * This file is part of Group-Office. You should have received a copy of the
	 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
	 *
	 * If you have questions write an e-mail to info@intermesh.nl
	 *
	 */
namespace GO\Base\Model;

/**
 * A group for a Email template
 *
 * @property string $name
 * @property int $id
 */
class TemplateGroup extends \GO\Base\Db\ActiveRecord
{
	public function tableName(){
		return "go_template_group";
	}

	/**
	 * The groups are shared by all users, so everybody may read them and only managers of the e-mail module may add,
	 * change or delete them.
	 *
	 * @return int
	 */
	public function getPermissionLevel()
	{
		if (\GO::$ignoreAclPermissions) {
			return Acl::MANAGE_PERMISSION;
		}

		$module = \go\core\model\Module::findByName('legacy', 'email');
		return $module && !empty($module->getUserRights()->mayManage) ? Acl::MANAGE_PERMISSION : Acl::READ_PERMISSION;
	}

	/**
	 * The model has no ACL, so the default check allows everything
	 */
	public function checkPermissionLevel($level)
	{
		return $this->getPermissionLevel() >= $level;
	}

}