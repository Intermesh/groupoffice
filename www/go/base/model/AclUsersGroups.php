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

/**
 * 
 * The Group model
 * 
 * @version $Id: Group.php 7607 2011-08-04 13:41:42Z mschering $
 * @copyright Copyright Intermesh BV.
 * @author Wesley Smits <wsmits@intermesh.nl>
 * @package GO.base.model
 * 
 * @property int $aclId
  * @property int $groupId
 * @property int $level {@see Acl::READ_PERMISSION etc}
 */

namespace GO\Base\Model;

use GO;
use GO\Base\Db\ActiveRecord;
use go\core\App;
use go\core\jmap\Entity;
use go\core\orm\Property;
use go\core\orm\StateManager;


class AclUsersGroups extends ActiveRecord {

	/**
	 * Returns a static model of itself
	 * 
	 * @param String $className
	 * @return AclUsersGroups 
	 */
	public static function model($className=__CLASS__)
	{	
		return parent::model($className);
	}
	
	public function tableName() {
		return 'core_acl_group';
	}
	
	/**
	 * The ACL record itself never has an ACL field so always return false
	 * @return boolean
	 */
	public function aclField() {
	  return false;
	}
  
  public function primaryKey() {
    return array('aclId','groupId');
  }
	
	
	public function relations() {
		return array('aclItem'=>array(
			"type"=>self::BELONGS_TO,
			"model"=>"GO\Base\Model\Acl",
			"field"=>'aclId'
		));
	}
	
	protected function afterDelete() {
		
		if($this->aclItem){
			$this->aclItem->touch();
		}

		if(!Entity::$trackChanges){
			return true;
		}

		$success = $this->logChange(false);
		
		if(!$success) {
			return false;
		}
		
		return parent::afterDelete();
	}
	

	
	protected function afterSave($wasNew) {
		if($this->aclItem){
			$this->aclItem->touch();
		}

		if(!Entity::$trackChanges){
			return true;
		}

		$success = $this->logChange(true);
		if(!$success) {
			return false;
		}
		
		return parent::afterSave($wasNew);
	}

	/**
	 * Logs the permission change for the JMAP state of the users in the group.
	 *
	 * The modSeq and the change are committed together. Otherwise a client could read the new modSeq of the ACLs before
	 * the change exists and keep a state without it, see {@see \go\core\model\Acl::getHighestModSeqForUser()}.
	 *
	 * @param bool $granted
	 * @return bool
	 */
	private function logChange(bool $granted): bool
	{
		$db = App::get()->getDbConnection();
		$db->beginTransaction();
		try {
			$success = $db->insert('core_acl_group_changes',
				[
					'aclId' => $this->aclId,
					'groupId' => $this->groupId,
					'modSeq' => \go\core\model\Acl::entityType()->nextModSeq(),
					'granted' => $granted
				]
			)->execute();
		} catch(\Throwable $e) {
			$db->rollBack();
			throw $e;
		}

		if(!$success) {
			$db->rollBack();
			return false;
		}

		return $db->commit();
	}
}
