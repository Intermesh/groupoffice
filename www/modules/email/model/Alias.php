<?php

/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @version $Id: LinkedEmail.php 7607 2011-09-01 15:38:01Z <<USERNAME>> $
 * @copyright Copyright Intermesh
 * @author <<FIRST_NAME>> <<LAST_NAME>> <<EMAIL>>@intermesh.nl
 */

/**
 * The Alias model
 * 
 * @property string $name
 * @property string $email
 * @property boolean $default
 * @property string $signature
 * @property int $account_id
 * @property int $id
 */

namespace GO\Email\Model;


use go\core\model\Principal;
use go\core\model\User;

class Alias extends \GO\Base\Db\ActiveRecord {

	/**
	 * Returns a static model of itself
	 * 
	 * @param String $className
	 * @return Alias
	 */
	public static function model($className=__CLASS__) {
		return parent::model($className);
	}


	/**
	 * Returns the table name
	 */
	public function tableName() {
		return 'em_aliases';
	}

	/**
	 * Here you can define the relations of this model with other models.
	 * See the parent class for a more detailed description of the relations.
	 */
	public function relations() {
		return array(
				'account' => array('type'=>self::BELONGS_TO, 'model'=>'GO\Email\Model\Account', 'field'=>'account_id')
		);
	}
	
	public function aclField() {
		return 'account.acl_id';
	}

	/**
	 * When aliases are disabled ($config['email_disable_aliases']), only users with the "Change accounts" right may
	 * change the address of an alias. Its name and signature can always be changed.
	 *
	 * @return string[]
	 */
	public function systemAttributes(): array
	{
		return Account::mayChangeAddresses() ? parent::systemAttributes() : array_merge(parent::systemAttributes(), ['email', 'account_id', 'default']);
	}

	protected function afterSave($wasNew)
	{
		$userId = $this->account->user_id;
		$user = User::findById($userId, ['id', 'aclId']);
		User::entityType()->change($user);
		Principal::entityType()->change($user);

		return parent::afterSave($wasNew);
	}


}
