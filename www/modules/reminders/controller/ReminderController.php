<?php

/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @version $Id: File.class.inc.php 7607 2011-06-15 09:17:42Z mschering $
 * @copyright Copyright Intermesh
 * @author Merijn Schering <mschering@intermesh.nl>
 */

/**
 * 
 * The Note controller
 * 
 */

namespace GO\Reminders\Controller;


use go\core\util\StringUtil;

class ReminderController extends \GO\Base\Controller\AbstractModelController{
	
	protected $model = 'GO\Base\Model\Reminder';
	
	public function formatStoreRecord($record, $model, $store) {
		$record['time'] = \GO\Base\Util\Date::format_long_date($model->time);
		return parent::formatStoreRecord($record, $model, $store);
	}
		
	protected function getStoreParams($params) {
		
		return \GO\Base\Db\FindParams::newInstance()
						->select('t.*')
						->criteria(\GO\Base\Db\FindCriteria::newInstance()->addCondition('manual','1'));
	}
		
	/**
	 * This module manages manual reminders. The reminders of events and tasks of other users must not be read or changed.
	 *
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	private function checkManual($model): void {
		if(!$model || (!$model->isNew && !$model->manual)) {
			throw new \GO\Base\Exception\AccessDenied();
		}
	}

	protected function beforeDisplay(&$response, &$model, &$params) {
		$this->checkManual($model);
		return parent::beforeDisplay($response, $model, $params);
	}

	/**
	 * The grid deletes with delete_keys in the store request. That doesn't call beforeDelete(), so check them here.
	 *
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	protected function processStoreDelete($store, &$params) {
		if(isset($params['delete_keys'])) {
			$deleteIds = json_decode($params['delete_keys']);
			if(!empty($deleteIds)) {
				foreach((array) $deleteIds as $id) {
					$model = \GO\Base\Model\Reminder::model()->findByPk($id);
					if($model) {
						$this->checkManual($model);
					}
				}
			}
		}
		parent::processStoreDelete($store, $params);
	}

	/**
	 * Not used by this module. It saves without beforeSubmit(), so it would skip the checks there.
	 *
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	protected function actionSubmitMultiple($params) {
		throw new \GO\Base\Exception\AccessDenied();
	}

	protected function beforeDelete(&$response, &$model, &$params) {
		$this->checkManual($model);
		return parent::beforeDelete($response, $model, $params);
	}

	protected function beforeSubmit(&$response, &$model, &$params) {
		$this->checkManual($model);

		if(!empty($params['link']))
		{
			$link = explode(':', $params['link']);
			$params['model_id']=$link[1];
			$params['model_type_id']= \GO::getModel($link[0])->modelTypeId();
		}else
		{
			$params['model_id']=0;
			$params['model_type_id']=0;
		}

		// Removes scripts and event handlers. Text that only mentions a script, like "&lt;script&gt;", is allowed.
		$params['text'] =  StringUtil::sanitizeHtml($params['text'], false);
		
		$params['manual'] = 1;
		$params['vtime']=$params['time']=$params['date'].' '.$params['time'];
		
		return parent::beforeSubmit($response, $model, $params);
	}
	
	protected function actionReminderUsers($params) {
		
		$reminderModel = \GO\Base\Model\Reminder::model()->findByPk($params['reminder_id']);
		$this->checkManual($reminderModel);

		// Groups and users that the current user can't read are added here. Only switch the ACL off for this action,
		// so it doesn't stay off for the rest of the request.
		$oldIgnore = \GO::setIgnoreAclPermissions();
		try {
			$response['success'] = true;
			$response['total'] = 0;
			$response['results'] = array();
			$addUserIds = isset($params['add_users']) ? json_decode($params['add_users']) : array();
			$delUserIds = isset($params['delete_keys']) ? json_decode($params['delete_keys']) : array();
			$addGroupIds = isset($params['add_groups']) ? json_decode($params['add_groups']) : array();
		
			try {
				$response['deleteSuccess']=true;
				foreach($delUserIds as $delUserId)
				{
					$reminderModel->removeManyMany('users', $delUserId);
				}
			} catch(\Exception $e) {
				$response['deleteSuccess']=false;
				$response['deleteFeedback']=$e->getMessage();
			}

			foreach ($addGroupIds as $addGroupId) {
				$groupModel = \GO\Base\Model\Group::model()->findByPk($addGroupId);
				$stmt = $groupModel->users;
				while ($userModel = $stmt->fetch()) {
					if (!in_array($userModel->id,$addUserIds)) {
						$addUserIds[] = $userModel->id;
					}
				}
			}
		
			foreach ($addUserIds as $addUserId) {
				$remUserModel = \GO\Base\Model\ReminderUser::model()
					->findSingleByAttributes(array(
						'user_id' => $addUserId,
						'reminder_id' => $reminderModel->id
					));
				if (empty($remUserModel))
					$remUserModel = new \GO\Base\Model\ReminderUser();
			
				$remUserModel->setAttributes(array(
						'reminder_id'	=> $reminderModel->id,
						'user_id' => $addUserId,
						'time' => $reminderModel->time
					));
				$remUserModel->save();
			}
		
			if (!empty($reminderModel->users)) {
				$stmt = $reminderModel->users;
				while ($remUserModel = $stmt->fetch()) {
					$response['results'][] = array(
						'id' => $remUserModel->id,
						'name' => $remUserModel->name
					);
					$response['total']+=1;
				}
			}
		
			return $response;
		} finally {
			\GO::setIgnoreAclPermissions($oldIgnore);
		}
		
	}

	protected function beforeLoad(&$response, &$model, &$params) {
		$this->checkManual($model);

		if($model->model_id>0){
			$modelType = \GO\Base\Model\ModelType::model()->findByPk($model->model_type_id);
			
			$response['data']['link']=$modelType->model_name.':'.$model->model_id;
			$searchCacheRecord = \GO\Base\Model\SearchCacheRecord::model()
				->findSingleByAttributes( array('model_id' => $model->model_id,'model_type_id' => $model->model_type_id) );
			
			if ($searchCacheRecord)
				$response['data']['link_name'] = $searchCacheRecord->name;
		}else
		{
			$response['data']['link_name'] = '';
		}			
		return $response;
	}
	
	protected function afterLoad(&$response, &$model, &$params) {
		$response['data']['date'] = date(\GO::user()->completeDateFormat, $model->time);
		$response['data']['time'] = date(\GO::user()->time_format, $model->time);
		return parent::afterLoad($response, $model, $params);
	}
	
}

