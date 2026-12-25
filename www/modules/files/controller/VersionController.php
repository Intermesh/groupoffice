<?php

/*
 * Copyright Intermesh BV.
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 */

/**
 * The GO\Files\Model\Template controller
 *
 * @package GO.modules.files
 * @version $Id: GO\Files\Model\Template.php 7607 2011-09-29 08:42:37Z <<USERNAME>> $
 * @copyright Copyright Intermesh BV.
 * @author <<FIRST_NAME>> <<LAST_NAME>> <<EMAIL>>@intermesh.nl
 */

namespace GO\files\Controller;

use \GO\Base\Db\FindParams;
use \GO\Files\Model\Version;

class VersionController extends \GO\Base\Controller\AbstractModelController {

	protected $model = 'GO\Files\Model\Version';

	/**
	 * Versions are made when a file is replaced. They can't be made or changed by a request.
	 *
	 * @apiPermission Nobody
	 */
	protected function actionSubmit($params) {
		throw new \GO\Base\Exception\AccessDenied();
	}

	protected function actionDownload($params){
		$version = \GO\Files\Model\Version::model()->findByPk($params['id']);
		if(!$version) {
			throw new \GO\Base\Exception\NotFound();
		}
		$file = $version->getFilesystemFile();
		// Old versions are always downloaded. They are never shown inside the browser.
		\GO\Base\Util\Http::outputDownloadHeaders($file, false);
		$file->output();
	}
	
	/**
	 * Will find all versioning files and put the filesize in the database
	 */
	protected function actionRecalculate() {
		// Maintenance for administrators
		if(!$this->isCli() && (!\GO::user() || !\GO::user()->isAdmin())) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		$fp = FindParams::newInstance()->ignoreAcl();
		$stmt = Version::model()->find($fp);
		
		$success = 0; $failed = 0;
		while($version = $stmt->fetch()) {
			$path = \GO::config()->file_storage_path.$version->path;
			if(file_exists($path)) {
				$pdo_statement = \GO::getDbConnection()->query('UPDATE '.Version::model()->tableName(). ' SET `size_bytes` = '.(int) filesize($path).' WHERE id = '.(int) $version->id.';');
				if($pdo_statement->execute()) {
					$success++;
				} else
					$failed++;
			}
		}
		echo $success.' Done<br> '.$failed. ' Failed';
	}
	
	protected function getStoreParams($params) {
		// The store ignores the ACL. findByPk checks read permission on the file.
		if(!\GO\Files\Model\File::model()->findByPk($params['file_id'] ?? 0)) {
			throw new \GO\Base\Exception\NotFound();
		}
		$findParams = \GO\Base\Db\FindParams::newInstance()->ignoreAcl();
		$findParams->getCriteria()->addCondition('file_id', $params['file_id']);		
		
		return $findParams;
	}
	protected function formatColumns(\GO\Base\Data\ColumnModel $columnModel) {
		
		$columnModel->formatColumn('user_name', '$model->user->name');
		
		return parent::formatColumns($columnModel);
	}
}
