<?php


namespace GO\Files\Controller;

use Exception;
use GO;
use GO\Base\Db\FindCriteria;
use GO\Base\Exception\AccessDenied;
use go\core\db\DbException;
use go\core\exception\Forbidden;
use go\core\fs\Blob;
use go\core\fs\FileSystemObject;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\model\Alert as CoreAlert;
use go\core\orm\SearchableTrait;
use go\core\orm\EntityType;
use go\core\util\StringUtil;
use GO\Files\Model\File;
use GO\Files\Model\Folder;

class FolderController extends \GO\Base\Controller\AbstractModelController {

	protected $model = 'GO\Files\Model\Folder';
	
	

	protected function allowGuests() {
		if($this->isCli())
			return array('syncfilesystem', 'removeempty', 'cleanaddressbook', 'deletebypath');
		else
			return parent::allowGuests();
	}

  protected function allowWithoutModuleAccess() {
    return ['images'];
  }


	/**
	 * After migration of the addressbook there where some left over folder. Clean them up with:
	 *
	 * sudo -u www-data groupofficecli.php -r=files/folder/cleanAddressbook -c=/etc/groupoffice/multi_instance/intermesh.group-office.com/config.php --dryRun=0
	 *
	 * @param $dryRun
	 * @return void
	 * @throws AccessDenied
	 * @throws GO\Base\Exception\CliOnly
	 * @throws \go\core\db\DbException
	 */

	public function actionCleanAddressBook($dryRun = 1) {
		$this->requireCli();;
		GO::session()->runAsRoot();
		$folder = Folder::model()->findByPath('addressbook');

		if(!$folder) {
			exit("Root address book not found");
		}

		$admin = GO\Base\Model\User::model()->findByPk(1);
		$home = Folder::model()->findHomeFolder($admin);
		$trashPath = $home->getFullPath() . "/__ABTRASH__";

		echo "Trash path: " . $trashPath ."\n";

		if(!$dryRun) {
			$trash = Folder::model()->findByPath($trashPath, true);
			if (!$trash) {
				exit("Couldn't create trash folder");
			}
		}

		$subWithoutAcl = Folder::model()->findByAttributes(['parent_id'=> $folder->id, 'acl_id' => 0]);
		echo "Found " . $subWithoutAcl->rowCount() .' folders without ACL'."\n";
		foreach($subWithoutAcl as $f) {
			echo "Moving " . $f->name ."\n";

			if(!$dryRun) {
				$f->parent_id = $trash->id;
				$f->save();
			}
		}

		echo "Done\n";
	}


	public function actionRemoveEmpty() {
		// Maintenance for administrators. Deletes the empty folders of all users.
		if(!$this->isCli() && (!\GO::user() || !\GO::user()->isAdmin())) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		\GO\Base\Fs\File::setAllowDeletes(false);
		GO::session()->runAsRoot();

		// Speed things up.
		Entity::$trackChanges = false;
		\go\modules\community\history\Module::$enabled = false;

		$count = $total = $this->removeEmpty();
		while($count != 0) {
			$count = $this->removeEmpty();
			$total += $count;
		}

		echo "Removed " . $count ." empty folders\n";
	}

	private function removeEmpty() {
		$ids = go()->getDbConnection()->query("select id FROM fs_folders f
    where not exists(
            select * from fs_folders sub where sub.parent_id=f.id
        ) and
        not exists(
                select * from fs_files fi where fi.folder_id=f.id
            )")->fetchAll(\PDO::FETCH_COLUMN);

		if(empty($ids)) {
			echo "Nothing empty\n";
			return;
		}

		$count = 0;
		$folders = Folder::model()->findByAttribute('id', $ids);
		foreach($folders as $folder) {

			if($folder->hasFolderChildren() || $folder->hasFileChildren()) {
				//should never happen
				var_dump($folder->getAttributes());
				throw new \Exception("FOlder has children!");
			}
			$folder->readonly= true;//prevent acl delete
			echo ".";
			$folder->delete(true);
			$count++;
		}

		echo "\n";

		return $count;
	}

	protected function actionCache($params){
		\GO\Files\Model\SharedRootFolder::model()->rebuildCache(\GO::user()->id);
	}

	/**
	 * Delete folder
	 *
	 * docker compose exec -u www-data groupoffice ./www/groupofficecli.php -r=files/folder/deleteByPath --path=tmp
	 *
	 *
	 * @param $params
	 * @return void
	 * @throws GO\Base\Exception\CliOnly
	 */
	protected function actionDeleteByPath($params){


		$this->requireCli();
		GO::session()->runAsRoot();

		if(empty($params['path'])) {
			throw new \Exception("No path given");
		}

		$folder = Folder::model()->findByPath($params['path']);


		if(!$folder) {
			throw new \Exception("Folder not found");
		}

		FileSystemObject::allowRootFolderDelete(true);

		$folder->delete(true);

		echo "Deleted ".$params['path']."\n";
	}

	protected function actionSyncFilesystem(array $params)
	{
		
		if(!$this->isCli() && !\GO::user()->isAdmin()) {
			throw new \GO\Base\Exception\AccessDenied();
		}
		
		$oldAllowDeletes = \GO\Base\Fs\File::setAllowDeletes(false);

		\GO::$disableModelCache=true; //for less memory usage
		//disable history logging
		ini_set('max_execution_time', '0');

		\GO::session()->runAsRoot();

		if(isset($params['path'])){
			$folders = array($params['path']);
		}else
		{
//			$folders = array('users','projects2','addressbook','notes','tickets', 'calendar', 'tasks', 'projects', 'log');

			$folders = go()->getDbConnection()->selectSingleValue('name')
				->from('fs_folders')
				->where('(parent_id=0 OR parent_id is null) and name != "billing" and name != "email" and name != "trash"')
				->all();

			$billingFolder = new \GO\Base\Fs\Folder(\GO::config()->file_storage_path.'billing');
			if($billingFolder->exists()){
				$bFolders = $billingFolder->ls();

				foreach($bFolders as $folder){		
						if($folder->isFolder() && $folder->name()!='notifications'){
							$folders[]='billing/'.$folder->name();
						}
				}		
			}
		}

		echo "<pre>";
		foreach($folders as $name){
			echo "Syncing ".$name."\n";
			try{
				$folder = Folder::model()->findByPath($name, true);
				
				if(!$folder)
					throw new \Exception("Could not find or create folder");
				
				$folder->syncFilesystem(true);
				
				EntityType::push();
			}
			catch(\Exception $e){
				if (PHP_SAPI != 'cli')
					echo "<span style='color:red;'>".$e->getMessage()."</span>\n";
				else
					echo $e->getMessage()."\n";
			}
		}

		echo "Done\n";


		if(!isset($params['path'])){
			\GO\Base\Fs\File::setAllowDeletes($oldAllowDeletes);
			$folders = array('email', 'billing/notifications');

			foreach($folders as $name){

				echo "Deleting ".$name."\n";
				Folder::$deleteInDatabaseOnly=true;
				\GO\Files\Model\File::$deleteInDatabaseOnly=true;
				try{
					$folder = Folder::model()->findByPath($name);
					if($folder)
							$folder->delete();

					EntityType::push();
				}
				catch(\Exception $e){
					if (PHP_SAPI != 'cli')
						echo "<span style='color:red;'>".$e->getMessage()."</span>\n";
					else
						echo $e->getMessage()."\n";
				}
			}
		}
	}
	
	public function actionDeleteInvalid(){
		$folders = array('email', 'billing/notifications');

		foreach($folders as $name){

			echo "Deleting ".$name."\n";
			Folder::$deleteInDatabaseOnly=true;
			\GO\Files\Model\File::$deleteInDatabaseOnly=true;
			try{
				$folder = Folder::model()->findByPath($name);
				if($folder)
						$folder->delete();
			}
			catch(\Exception $e){
				if (PHP_SAPI != 'cli')
					echo "<span style='color:red;'>".$e->getMessage()."</span>\n";
				else
					echo $e->getMessage()."\n";
			}
		}
			
			
		$findParams = \GO\Base\Db\FindParams::newInstance();

		$findParams->getCriteria()->addCondition('parent_id', null,'IS');

		$stmt = Folder::model()->find($findParams);

		foreach($stmt as $folder){

			if(!$folder->fsFolder->exists()){

				echo "Deleting ".$folder->path."\n";
				$folder->delete();
			}

		}	
	}

	private function _getExpandFolderIds($params){
		$expandFolderIds=array();
		if(!empty($params['expand_folder_id']) && $params['expand_folder_id']!='shared') {
			$expandFolderIds=  Folder::model()->getFolderIdsInPath($params['expand_folder_id']);
		}
		return $expandFolderIds;
	}

	private function _buildSharedTree($expandFolderIds){
		
		
		\GO\Files\Model\SharedRootFolder::model()->rebuildCache(\GO::user()->id);
		
		$response=array();
		
		
		$findParams = \GO\Base\Db\FindParams::newInstance()
						->joinRelation('sharedRootFolders')
						->ignoreAcl()
						->order('name','ASC')
						->limit(500);
		
		$findParams->getCriteria()
					->addCondition('user_id', \GO::user()->id,'=','sharedRootFolders');
		
		
		
		$shares = Folder::model()->find($findParams);
		foreach($shares as $folder){
			$node = $this->_folderToNode($folder, $expandFolderIds, false);
			$node['path'] = $folder->path;
			$response[]=$node;
		}

		return $response;

	}


	protected function actionTree(array $params)
	{

		//refresh forces sync with db
		if(!empty($params['sync_folder_id'])){
			if($params['sync_folder_id']=="shared"){
				\GO\Files\Model\SharedRootFolder::model()->rebuildCache(\GO::user()->id, true);
			}else
			{
				if(empty(GO::config()->files_disable_filesystem_sync)){
					$syncFolder = Folder::model()->findByPk($params['sync_folder_id']);
					if($syncFolder)
						$syncFolder->syncFilesystem();
				}
			}
		}

		$response = array();

		$expandFolderIds = $this->_getExpandFolderIds($params);

		$showFiles = isset($params['showFiles']);

		switch ($params['node']) {
			case 'trash':
				// no children in trash
				break;
			case 'shared':
				$response=$this->_buildSharedTree($expandFolderIds);
				break;
			case 'root':
				if (!empty($params['root_folder_id'])) {
					$folder = Folder::model()->findByPk($params['root_folder_id']);
					$node = $this->_folderToNode($folder, $expandFolderIds, true, $showFiles);
					$response[] = $node;
				} else {
					$folder = Folder::model()->findHomeFolder(\GO::user());

					$node = $this->_folderToNode($folder, $expandFolderIds, true, $showFiles);
					$node['text'] = \GO::t("Personal", "files");
					$node['iconCls'] = 'ic-home';
					$node['path'] = $folder->path;
					$response[] = $node;


					$node = array(
							'text' => \GO::t("Shared", "files"),
							'id' => 'shared',
							'readonly' => true,
							'draggable' => false,
							'allowDrop' => false,
							'parent_id'=>0,
							'iconCls' => 'ic-folder-shared',
							'path'=>"shared"							
					);
					
					//expand shares for non admins only. Admin may see too many folders.
					if(!\GO::user()->isAdmin()){
						$node['expanded']=true;
						$node['children']=$this->_buildSharedTree($expandFolderIds);
					}
					
					$response[] = $node;

					if (GO::config()->files_show_addressbooks && GO::modules()->addressbook) {
						$contactsFolder = Folder::model()->findByPath('addressbook');

						if ($contactsFolder) {
							$node = $this->_folderToNode($contactsFolder, $expandFolderIds, false, $showFiles);
							$node['path'] = $contactsFolder->path;
							$node['text'] = \GO::t("Address book", "addressbook");
							$response[] = $node;
						}
					}


					if (GO::config()->files_show_projects && GO::modules()->projects) {
						$projectsFolder =  Folder::model()->findByPath('projects');

						if ($projectsFolder) {
							$node = $this->_folderToNode($projectsFolder, $expandFolderIds, false, $showFiles);
							$node['path'] = $projectsFolder->path;
							$node['text'] = \GO::t("Projects", "projects2");
							$response[] = $node;
						}
					}
					

					if (GO::config()->files_show_projects && GO::modules()->projects2) {
						$projectsFolder = Folder::model()->findByPath('projects2');

						if ($projectsFolder) {
							$node = $this->_folderToNode($projectsFolder, $expandFolderIds, false, $showFiles);
							$node['path'] = $projectsFolder->path;
							$node['text'] = \GO::t("Projects", "projects2");
							$response[] = $node;
						}
					}
					
					if(\GO::user()->isAdmin()){
						$logFolder = Folder::model()->findByPath('log', true);

						$node = $this->_folderToNode($logFolder, $expandFolderIds, false, $showFiles);
						$node['path'] = $logFolder->path;
						$node['text']=\GO::t("Log files");
						
						$response[]=$node;
					}
					$trashFolder = Folder::model()->findByPath('trash', true);
					$node = $this->_folderToNode($trashFolder, $expandFolderIds, false, $showFiles);
					$node['iconCls'] = 'ic-delete';
					$node['id'] = 'trash';
					$node['allowDrop'] = true;
					$node['path'] = $trashFolder->path;
					$node['text'] = \GO::t("Trash", "files");
					$node['expanded']=true;
					$node['children']=[];

					$response[] = $node;
				}



				break;

			default:
				$folder = Folder::model()->findByPk($params['node']);
				if(!$folder)
					return false;
				
//				$folder->checkFsSync();

				$stmt = $folder->getSubFolders(\GO\Base\Db\FindParams::newInstance()
							->order(new \go\core\db\Expression('name COLLATE utf8mb4_unicode_ci ASC')));

				while ($subfolder = $stmt->fetch()) {
					$response[] = $this->_folderToNode($subfolder, $expandFolderIds, false, $showFiles);
					
				}

				if ($showFiles) {
						$response = array_merge($response, $this->_addFileNodes($folder));
					}

				break;
		}

		return $response;
	}

	private function _folderToNode(Folder $folder, $expandFolderIds=array(), $withChildren=true, $withFiles = false) {
		$expanded = $withChildren || in_array($folder->id, $expandFolderIds);
		$node = array(
				// the tree shows the text as HTML
				'text' => htmlspecialchars($folder->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
				'id' => $folder->id,
				'draggable' => $folder->parent_id && $folder->getPermissionLevel() >= Acl::LEVEL_WRITE,
				'iconCls' => !$folder->acl_id || $folder->readonly ? 'ic-folder' : 'ic-folder-shared',
				'expanded' => $expanded,
				'parent_id'=>$folder->parent_id,
				'path'=>$folder->path
		);

		if ($expanded) {
			$node['children'] = array();
			$stmt = $folder->getSubFolders(\GO\Base\Db\FindParams::newInstance()
							->limit(300)//not so nice hardcoded limit
							->order(new \go\core\db\Expression('name COLLATE utf8mb4_unicode_ci ASC')));
			while ($subfolder = $stmt->fetch()) {
				$node['children'][] = $this->_folderToNode($subfolder, $expandFolderIds, false, $withFiles);
			}

			if ($withFiles) {
				$node['children'] = array_merge($node['children'], $this->_addFileNodes($folder));
			}
		} else {
			if (!$folder->hasChildren()) {
				//it doesn't habe any subfolders so instruct the client about this
				//so it can present the node as a leaf.
				$node['children'] = array();
				$node['expanded'] = true;

				if ($withFiles) {
					$node['children'] = array_merge($node['children'], $this->_addFileNodes($folder));
				}
			}
		}

		return $node;
	}

	private function _addFileNodes($folder) {
		$stmt = $folder->files();

		$files = array();
		while($file = $stmt->fetch()) {
			$fileNode = array(
				'text' => htmlspecialchars($file->name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
				'name' => $file->name,
				'id' => $file->id,
				'size' => $file->size,
				'extension' => $file->extension,
				'draggable' => false,
				'leaf' => true,
				'path'=> $folder->path . '/' . $file->name,
				'iconCls' => 'filetype-' . strtolower($file->extension),
				'checked' => false
			);

			$files[] = $fileNode;
			\GO::debug($file);
		}
		return $files;
	}

	/**
	 * Properties of a folder that the system sets. Only administrators may send them.
	 *
	 * With "acl_id" a user would give a folder the permissions of something else, and sharing is done with "share".
	 */
	const SYSTEM_ATTRIBUTES = ['acl_id', 'user_id', 'muser_id', 'quota_user_id', 'readonly', 'visible', 'ctime', 'mtime'];

	protected function removeProtectedAttributes(\GO\Base\Db\ActiveRecord $model, array $attributes): array
	{
		$attributes = parent::removeProtectedAttributes($model, $attributes);

		if(!\GO::user() || !\GO::user()->isAdmin()) {
			$attributes = array_diff_key($attributes, array_flip(self::SYSTEM_ATTRIBUTES));
		}

		return $attributes;
	}

	protected function getModelFromParams($params) {
		// A new folder gets its attributes from the request here, before actionSubmit() removes the protected ones
		return parent::getModelFromParams($this->removeProtectedAttributes(Folder::model(), $params));
	}

	protected function beforeSubmit(&$response, &$model, &$params) {

		if(isset($params['share']) && !$model->readonly && !$model->isSomeonesHomeFolder() && $model->checkPermissionLevel(\GO\Base\Model\Acl::MANAGE_PERMISSION)){
			if ($params['share']==1 && $model->acl_id == 0) {
				$model->visible = 1;
				if(GO::modules()->isInstalled('hidesharedprojectfs')) {
					$parentId = ($model->getIsNew()) ? $params['parent_id'] : $model->parent_id;
					$parent = Folder::model()->findByPk($parentId);
					if(!empty($parent)) { 
						while($parent = $parent->parent) {
							if($parent->parent_id == 0 && in_array($parent->name, array('projects2', 'addressbook'))) {
								$model->visible = 0;
							}
						}
					}
				}
				
				$shared_folder = $model;
				while(!$shared_folder->isSomeonesHomeFolder() && $shared_folder->parent_id!=0) {
					$shared_folder = $shared_folder->parent;
				}
				$acl = $model->setNewAcl($shared_folder->user_id);
				$userGroup = \GO\Base\Model\Group::model()->findSingleByAttribute('isUserGroupFor', \GO::user()->id);
				if($userGroup) {
					$acl->addGroup($userGroup->id, \GO\Base\Model\Acl::MANAGE_PERMISSION);
				}
				$acl->save(); // again
				
				//for enabling the acl permissions panel
				$response['acl_id']=$model->acl_id;
			}

			if ($params['share']==0 && $model->acl_id > 0) {
				$model->acl->delete();
				$model->acl_id = $response['acl_id'] = 0;
			}
		}

		if(!empty($params['name']) && \GO::config()->convert_utf8_filenames_to_ascii)
			$params['name']=\GO\Base\Util\StringHelper::utf8ToASCII ($params['name']);

		return parent::beforeSubmit($response, $model, $params);
	}

	protected function afterSubmit(&$response, &$model, &$params, $modifiedAttributes) {

		//output the new path of the file if we changed the name.
		if (isset($modifiedAttributes['name']))
			$response['new_path'] = $model->path;

		$notifyRecursive = !empty($params['notifyRecursive']) && $params['notifyRecursive']=='true' ? true : false;

		if(isset($params['notify'])){
			if ($params['notify']==1)
				$model->addNotifyUser(\GO::user()->id,$notifyRecursive);

			if ($params['notify']==0)
				$model->removeNotifyUser(\GO::user()->id,$notifyRecursive);
		}

		parent::afterSubmit($response, $model, $params, $modifiedAttributes);
	}

	protected function afterLoad(&$response, &$model, &$params) {

		$response['data']['path'] = $model->path;
		$response['data']['notify'] = $model->hasNotifyUser(\GO::user()->id);
		$response['data']['is_someones_home_dir'] = $model->isSomeonesHomeFolder();
		$response['data']['username'] = !empty($model->user) ? $model->user->name : '';
		$response['data']['musername'] = !empty($model->mUser) ? $model->mUser->name : '';
		
		$response['data']['url']=$model->externalUrl;

		return parent::afterLoad($response, $model, $params);
	}

	protected function afterDisplay(&$response, &$model, &$params) {
		$response['data']['path'] = $model->path;
		$response['data']['type'] = \GO::t("Folder", "files");
		$response['data']['notify'] = $model->hasNotifyUser(\GO::user()->id);
		$response['data']['url']=$model->externalUrl;

		return parent::afterDisplay($response, $model, $params);
	}

	/**
	 * Paste one or more files into a folder
	 *
	 * @todo: handle pasting into trash folder propahly
	 * @param array $params
	 * @return array
	 * @throws AccessDenied
	 * @throws DbException
	 * @throws GO\Base\Exception\RelationDeleteRestrict
	 */
	protected function actionPaste(array $params): array
	{

		$response['success'] = true;

		if (!isset($params['overwrite']))
			$params['overwrite'] = 'ask'; //can be ask, yes, no


		if (isset($params['ids']) && $params['overwrite'] == 'ask')
			\GO::session()->values['files']['pasteIds'] = $this->_splitFolderAndFileIds(json_decode($params['ids'], true));

		if ($params['destination_folder_id'] === 'trash') {
			$destinationFolder = Folder::model()->findByPath('trash');
			$store = \GO\Base\Data\Store::newInstance(Folder::model());

			//set sort aliases
			$store->getColumnModel()->formatColumn('type', '',array(),'name');
			$store->getColumnModel()->formatColumn('size', '"-"',array(),'name');
			$store->getColumnModel()->formatColumn('locked_user_id', '"0"');


			//handle delete request for both files and folder
			try {
				$securityToken = GO::request()->get["security_token"];
				$this->_processDeletes([
					'trash_keys' => $params['ids'],
					'folder_id' => $params['id'],
					'limit' => 20,
					'security_token' => $securityToken
				], $store);
			} catch(\Exception $e) {
				$response['deleteSuccess'] = false;
				$response['deleteFeedback'] = $e->getMessage();
				$this->logDeleteException($e);
			}

			if (!isset($response['deleteSuccess'])){
				$response['deleteSuccess'] = true;
			}

			// Pasting into the trash is moving to the trash, which is done above with the delete permission of every
			// item. Nothing is copied or moved into the trash folder itself.
			unset(\GO::session()->values['files']['pasteIds']);
			return $response;
		}

		$destinationFolder = Folder::model()->findByPk($params['destination_folder_id']);

		if (!$destinationFolder->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION))
			throw new \GO\Base\Exception\AccessDenied();

		while ($file_id = array_shift(\GO::session()->values['files']['pasteIds']['files'])) {
			$file = \GO\Files\Model\File::model()->findByPk($file_id);

			$newFileName=$file->name;

			$existingFile = $destinationFolder->hasFile($file->name);

			//if it's a copy-paste in the same folder then append a number.
			if($existingFile && $existingFile->id==$file->id){
				if($params['paste_mode'] == 'cut')
					continue;
				else
				{
					$fsFile = $existingFile->fsFile;
					$fsFile->appendNumberToNameIfExists();
					$newFileName = $fsFile->name();
					$existingFile=false;
				}
			}

			if ($existingFile) {
				switch ($params['overwrite']) {
					case 'ask':
						array_unshift(\GO::session()->values['files']['pasteIds']['files'], $file_id);
						$response['fileExists'] = $file->name;
						return $response;
						break;

					case 'yestoall':
					case 'yes':
						$existingFile->delete();

						if ($params['overwrite'] == 'yes')
							$params['overwrite'] = 'ask';
						break;

					case 'notoall':
					case 'no':
						if ($params['overwrite'] == 'no')
							$params['overwrite'] = 'ask';
						continue 2;
				}
			}

			if ($params['paste_mode'] == 'cut') {
				if (!$file->move($destinationFolder))
					throw new \Exception("Could not move " . $file->name);
			}else {
				if (!$file->copy($destinationFolder,$newFileName))
					throw new \Exception("Could not copy " . $file->name);
			}
		}

		while ($folder_id = array_shift(\GO::session()->values['files']['pasteIds']['folders'])) {
			$folder = Folder::model()->findByPk($folder_id);
			
			if($params['paste_mode']=='copy' && $folder->parent_id==$destinationFolder->id){
				//pasting in the same folder. Append (1).
				$fsFolder = $folder->fsFolder;
				$fsFolder->appendNumberToNameIfExists();
				$folderName=$fsFolder->name();				
			}  else {
				$folderName = $folder->name;
			}

			$existingFolder = $destinationFolder->hasFolder($folderName);
			if ($existingFolder) {
				switch ($params['overwrite']) {
					case 'ask':
						array_unshift(\GO::session()->values['files']['pasteIds']['folders'], $folder_id);
						$response['fileExists'] = $folderName;
						return $response;

					case 'yestoall':
					case 'yes':

						if ($params['overwrite'] == 'yes')
							$params['overwrite'] = 'ask';
						break;

					case 'notoall':
					case 'no':
						if ($params['overwrite'] == 'no')
							$params['overwrite'] = 'ask';

						continue 2;
				}
			}

			if ($params['paste_mode'] == 'cut') {

				if($existingFolder) {
					// The contents are moved without permission checks, so they are done here
					if(!$existingFolder->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION)) {
						throw new AccessDenied();
					}
					$this->checkMoveContentsPermission($folder);
					$existingFolder->moveContentsFrom($folder, true);
				}else if (!$folder->move($destinationFolder))
					throw new \Exception("Could not move " . $folder->name);
			}else {
				if($existingFolder) {
					$existingFolder->copyContentsFrom($folder, true);
				}else if (!$folder->copy($destinationFolder, $folderName))
					throw new \Exception("Could not copy " . $folder->name);
			}
		}

		return $response;
	}

	/**
	 * Check if the user may move everything out of this folder: it requires delete permission on the folder and on
	 * every folder in it. System folders can't be moved.
	 *
	 * @throws AccessDenied
	 */
	private function checkMoveContentsPermission(Folder $folder): void
	{
		if(!$folder->checkPermissionLevel(\GO\Base\Model\Acl::DELETE_PERMISSION)) {
			throw new AccessDenied();
		}

		// folders() also returns the folders that the user may not read
		foreach($folder->folders()->fetchAll() as $subFolder) {
			if($subFolder->readonly && !\GO::user()->isAdmin()) {
				throw new AccessDenied();
			}
			$this->checkMoveContentsPermission($subFolder);
		}
	}

	private function _splitFolderAndFileIds($ids) {
		$fileIds = array();
		$folderIds = array();


		foreach ($ids as $typeId) {
			if (substr($typeId, 0, 1) == 'd') {
				$folderIds[] = substr($typeId, 2);
			} else {
				$fileIds[] = substr($typeId, 2);
			}
		}

		return array('files' => $fileIds, 'folders' => $folderIds);
	}

	private function _listShares($params) {
		$cm = new \GO\Base\Data\ColumnModel('GO\Files\Model\Folder');
		$cm->setFormatRecordFunction(array($this, 'formatListRecord'));
		
		
		$findParams = \GO\Base\Db\FindParams::newInstance()
						->joinRelation('sharedRootFolders')
						->ignoreAcl()
						->order(new \go\core\db\Expression('name COLLATE utf8mb4_unicode_ci ASC'));
		
		$findParams->getCriteria()
					->addCondition('user_id', \GO::user()->id,'=','sharedRootFolders');
		
		
		$store = new \GO\Base\Data\DbStore('GO\Files\Model\Folder',$cm, $params, $findParams);
		$response = $store->getData();
		$response['permission_level']=\GO\Base\Model\Acl::READ_PERMISSION;
		return $response;
	}

	private $_listFolderPermissionLevel;

	/**
	 * List folder contents
	 *
	 * @param array $params
	 * @return array
	 * @throws DbException
	 * @throws Forbidden
	 * @throws AccessDenied
	 * @throws Exception
	 */
	protected function actionList(array $params): array
	{
		if (!empty($params['query'])) {
			return $this->_searchFiles($params);
		}

		//get the folder that contains the files and folders to list.
		//This will check permissions too.
		if (empty($params['folder_id'])) {
			$folder = Folder::model()->findHomeFolder(GO::user());
		} else {
			if ($params['folder_id'] == 'shared') {
				return $this->_listShares($params);
			} elseif ($params['folder_id'] == 'trash') {
				return $this->listTrash($params);
			} else {
				$folder = Folder::model()->findByPk($params['folder_id']);
			}
		}

		// findByPk() returns false when the folder doesn't exist
		if (empty($folder)) {
			throw new \GO\Base\Exception\NotFound('No Folder found with id ' . (int) $params['folder_id']);
		}



		// if it is the users folder tha get the shared folders
		if($folder->name == 'users' && $folder->parent_id == 0) {
			return $this->_listShares($params);
		}

		
		$user = $folder->quotaUser;
		$this->_listFolderPermissionLevel=$folder->permissionLevel;

		$response['permission_level']=$folder->permissionLevel;

		if(empty($params['skip_fs_sync']) && empty(GO::config()->files_disable_filesystem_sync))
			$folder->checkFsSync();

		//useful information for the view.
		$response['path'] = $folder->path;

		//Show this page in thumbnails or list
		$folderPreference = \GO\Files\Model\FolderPreference::model()->findByPk(array('user_id'=>\GO::user()->id,'folder_id'=>$folder->id));
		if($folderPreference)
			$response['thumbs']=$folderPreference->thumbs;
		else
			$response['thumbs']=0;

		$response['parent_id'] = $folder->parent_id;

		//locked state
		$response['lock_state']=!empty($folder->apply_state);
		$response['cm_state']=isset($folder->cm_state) && !empty($folder->apply_state) ? $folder->cm_state : "";
		$response['may_apply_state']=\GO\Base\Model\Acl::hasPermission($folder->getPermissionLevel(), \GO\Base\Model\Acl::MANAGE_PERMISSION);

		$store = \GO\Base\Data\Store::newInstance(Folder::model());

		//set sort aliases
		$store->getColumnModel()->formatColumn('type', '',array(),'name');
		$store->getColumnModel()->formatColumn('size', '"-"',array(),'name');
		$store->getColumnModel()->formatColumn('locked_user_id', '"0"');


		//handle delete request for both files and folder
		try {
			$this->_processDeletes($params, $store);
		}catch(\Exception $e) {
			$response['deleteSuccess'] = false;
			$response['deleteFeedback'] = $e->getMessage();
			$this->logDeleteException($e);
		}

		if(!isset($response['deleteSuccess'])){
			$response['deleteSuccess'] = true;
		}

		$store->getColumnModel()->setFormatRecordFunction(array($this, 'formatListRecord'));

		// The grid saves its sort per user. Columns like path, username and musername have no database column and
		// would break the query, so fall back to sorting on name.
		if(isset($params['sort']) && !in_array($params['sort'], ['name', 'type', 'size', 'mtime', 'ctime', 'id']) && substr($params['sort'],0,13) != 'customFields.') {
			unset($params['sort']);
		}

		$findParams = $store->getDefaultParams($params);

		//sorting on custom fields doesn't work for folders
		//TODO
		if(!isset($params['sort']) || substr($params['sort'],0,13)=='customFields.' || $params['sort'] == 'name') {
			$findParams->order(new \go\core\db\Expression('name COLLATE utf8mb4_unicode_ci ' . (!isset($params['dir']) || $params['dir'] == 'ASC' ? 'ASC' : 'DESC')));
		}


		$findParamsArray = $findParams->getParams();
		if(!isset($findParamsArray['start']))
			$findParamsArray['start']=0;

		if(!isset($findParamsArray['limit']))
			$findParamsArray['limit']=0;

		//$stmt = $folder->folders($findParams);

		$stmt = $folder->getSubFolders($findParams);

		$store->setStatement($stmt);

		$response = array_merge($response, $store->getData());

		//add files to the listing if it fits
		$folderPages = floor($stmt->foundRows / $findParamsArray['limit']);
		$foldersOnLastPage = $stmt->foundRows - ($folderPages * $findParamsArray['limit']);

		//$isOnLastPageofFolders = $stmt->foundRows < ($findParams['limit'] + $findParams['start']);

		if (count($response['results'])) {
			$fileStart = $findParamsArray['start'] - $folderPages * $findParamsArray['limit'];
			$fileLimit = $findParamsArray['limit'] - $foldersOnLastPage;
		} else {
			$fileStart = $findParamsArray['start'] - $stmt->foundRows;
			$fileLimit = $findParamsArray['limit'];
		}

		if ($fileStart >= 0) {

			$store->resetResults();

			$store->getColumnModel()->formatColumn('size', '"-"',array(),'size');
			$store->getColumnModel()->formatColumn('type', '',array(),'extension');
			$store->getColumnModel()->formatColumn('locked', '$model->isLocked()');
			// An expired lock of WOPI, DAV or OnlyOffice, like when Office didn't unlock the file, must not show as locked
			$store->getColumnModel()->formatColumn('locked_user_id', '$model->isLocked(true) ? $model->locked_user_id : 0');
			$store->getColumnModel()->formatColumn('folder_id', '$model->folder_id');
			$store->getColumnModel()->formatColumn('username', '$model->user->displayName');
			$store->getColumnModel()->formatColumn('musername', '$model->mUser->displayName');

			$findParams = $store->getDefaultParams($params)
							->limit($fileLimit)
							->start($fileStart);
			
			// Handle the files filter
			if(!empty($params['files_filter'])){
				$extensions= explode(',',$params['files_filter']);
				$findParams->getCriteria()->addInCondition('extension', $extensions);
			}

			if(!isset($params['sort']) || $params['sort'] == 'name') {
				$findParams->order(new \go\core\db\Expression('name COLLATE utf8mb4_unicode_ci ' . (!isset($params['dir']) || $params['dir'] == 'ASC' ? 'ASC' : 'DESC')));
			}

			$stmt = $folder->files($findParams);
			$store->setStatement($stmt);

			$filesResponse = $store->getData();

			$response['total']+=$filesResponse['total'];
			$response['results'] = array_merge($response['results'], $filesResponse['results']);
		} else {
			$record = $folder->files(\GO\Base\Db\FindParams::newInstance()->single()->select('count(*) as total'));
			$response['total']+=$record->total;
		}
		if(empty($user)) {
			$user = \GO::user();
		}
		
		$response['owner_id'] = $user->id;
		$response['disk_usage']=round($user->disk_usage/1024/1024,2);
		$response['disk_quota']=$user->disk_quota;

		return $response;
	}

	protected function actionTrash(array $params): array
	{
		return $this->listTrash($params);
	}

	private function listTrash(array $params): array
	{
		$cm = new \GO\Base\Data\ColumnModel('GO\Files\Model\TrashedItem');
		$cm->setFormatRecordFunction(array($this, 'formatTrashListRecord'));

		$findParams = \GO\Base\Db\FindParams::newInstance()
			->order(new \go\core\db\Expression('name COLLATE utf8mb4_unicode_ci ASC'));
		if (isset($params['sort'])) {
			if($params['sort'] == 'deletedByUser') {
				$findParams->order("t.deletedBy", $params['dir']);
			} else {
				$findParams->order("t." . $params['sort'], $params['dir']);
			}
		}
		$store = new \GO\Base\Data\DbStore('GO\Files\Model\TrashedItem',$cm, $params, $findParams);
		$response = $store->getData();
		$response['permission_level'] = \GO\Base\Model\Acl::READ_PERMISSION;
		return $response;
	}

		/**
	 * Process deletes, separate function because it needs to be called from different places.
	 *
	 * @param array $params
	 * @param type $store
	 * @throws Exception
	 */
	/**
	 * Log an exception of a delete or move to the trash that is shown to the user as feedback
	 *
	 * Without it, the cause of a failed delete is only in the dialog the user saw. Missing permissions are expected.
	 */
	private function logDeleteException(\Throwable $e): void
	{
		if (!$e instanceof AccessDenied) {
			\go\core\ErrorHandler::logException($e);
		}
	}

	private function _processDeletes(array $params, $store=false){
		if(!$store){
			$store = \GO\Base\Data\Store::newInstance(Folder::model());
		}

		//handle delete request for both files and folder
		if (isset($params['delete_keys'])) {

			$ids = $this->_splitFolderAndFileIds(json_decode($params['delete_keys'], true));

			$params['delete_keys'] = json_encode($ids['folders']);
			$store->processDeleteActions($params, "GO\Files\Model\Folder");

			$params['delete_keys'] = json_encode($ids['files']);
			$store->processDeleteActions($params, "GO\Files\Model\File");
			$this->fireEvent('afterListDeleteActionFolder', [$params]);
		}

		if (isset($params['trash_keys'])) {
			$ids = $this->_splitFolderAndFileIds(json_decode($params['trash_keys'], true));

				// moveToTrash() checks the delete permission. All items are checked before anything is moved too, so
				// nothing is trashed when one of them may not be deleted.
				$items = [];
				foreach ($ids['folders'] as $folderId) {
					$items[] = Folder::model()->findByPk($folderId);
				}
				foreach ($ids['files'] as $fileId) {
					$items[] = File::model()->findByPk($fileId);
				}
				$items = array_filter($items);

				foreach ($items as $f) {
					if(!$f->checkPermissionLevel(\GO\Base\Model\Acl::DELETE_PERMISSION)) {
						throw new AccessDenied();
					}
				}

				foreach ($items as $f) {
					$f->moveToTrash();
				}
		}
	}

	private function _searchFiles($params) {
		$searchInSharedFolders = $params['folder_id'] === 'shared';
		if(!$searchInSharedFolders) {
			$params['folder_id'] = intval($params['folder_id']);
			$folder = Folder::model()->findByPk($params['folder_id']);

			$stripPath = $folder->path;
		}
		//handle delete request for both files and folder
		try {
			$this->_processDeletes($params);
		}catch(\Exception $e) {
			$response['deleteSuccess'] = false;
			$response['deleteFeedback'] = $e->getMessage();
			$this->logDeleteException($e);
		}

		if(!isset($response['deleteSuccess'])){
			$response['deleteSuccess'] = true;
		}

		$response['success'] = true;

		$queryStr = !empty($params['query']) ? $params['query'] : '';
		$limit = !empty($params['limit']) ? $params['limit'] : 30;
		$start = !empty($params['start']) ? $params['start'] : 0;

		$findParams = \GO\Base\Db\FindParams::newInstance()
				->calcFoundRows()
				->select('t.*')
				->joinCustomFields()
				->join("core_search", "s.entityId = t.id AND s.entityTypeId = " . \GO\Files\Model\File::entityType()->getId(), "s")
			->start($start)
			->limit($limit)
			->group(['t.id']);

		if(!$searchInSharedFolders) {
			$findParams->getCriteria()->addCondition("filter", $folder->getIdPath() ."/%", "LIKE", "s");
		}
		// restrict to the current folder hierarchy

		if(!go()->getAuthState()->isAdmin()) {
			$aclJoinCriteria = \GO\Base\Db\FindCriteria::newInstance()->addRawCondition('a.aclId', 's.aclId', '=', false);

			$aclWhereCriteria = \GO\Base\Db\FindCriteria::newInstance()
				->addInCondition("groupId", \GO\Base\Model\User::getGroupIds(\GO::user()->id), "a", false);


			$findParams->ignoreAcl()
				->join(\GO\Base\Model\AclUsersGroups::model()->tableName(), $aclJoinCriteria, 'a', 'INNER')->debugSql()
				->criteria($aclWhereCriteria);
		}

		$i = 0;

		$words = StringUtil::splitTextKeywords($queryStr, false);

		foreach($words as $word) {

			$findParams->join("core_search_word", 'w'.$i.'.searchId = s.id', 'w'.$i);
			$findParams->getCriteria()->addCondition('word', $word . '%', 'LIKE', 'w'.$i);
			$i++;
		}

		if(isset($params['sort'])){

			if($params['sort'] == 'name') {
				 $findParams->order(new \go\core\db\Expression('t.name COLLATE utf8mb4_unicode_ci ' . (!isset($params['dir']) || $params['dir'] == 'ASC' ? 'ASC' : 'DESC')));
			}else {
				$findParams->order("t.".$params['sort'], $params['dir']);
			}
		}

		$filesStmt = \GO\Files\Model\File::model()->find($findParams);

		$response['total'] = $filesStmt->foundRows;
		$response['results'] = array();
		$response['cm_state'] = '';
		$response['may_apply_state'] = false;
		$response['lock_state'] = false;
		$response['permission_level'] = 0;

		foreach ($filesStmt as $searchFileModel) {
			$record = $searchFileModel->getAttributes();
			$record['customFields'] = $searchFileModel->getCustomFields()->toArray();
			$record = $this->formatListRecord($record, $searchFileModel);
			if(!$searchInSharedFolders) {
				$record['name'] = substr($searchFileModel->path, strlen($stripPath) + 1);
			} else {
				$arPath = explode("/", $searchFileModel->path);
				$record['name'] = array_pop($arPath);
			}
			// the grid shows the name as HTML, like the list of a folder where the store encodes it
			$record['name'] = htmlspecialchars($record['name'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			$response['results'][] = $record;
		}

		return $response;
	}
        
	public function formatListRecord($record, $model) {

		$record['path'] = $model->path;

		if ($model instanceof Folder) {
			$record['type_id'] = 'd:' . $model->id;
			$record['type'] = \GO::t("Folder", "files");
			$record['size'] = '-';
			$record['extension'] = 'folder';
			$record['readonly']=$model->readonly;
		} else {
			$record['type_id'] = 'f:' . $model->id;
			$record['type'] = \GO\Base\Fs\File::getFileTypeDescription($model->extension);
			$record['extension'] = strtolower($model->extension);
			$record['size']=$model->size;
			$record['permission_level']=$this->_listFolderPermissionLevel;
			$record['unlock_allowed']=$model->unlockAllowed();

			if(empty($_REQUEST['noHandler'])){ // Added this line because the json_decode function cannot handle javascript. When noHandler is set to true, this line will be skipped
				$record['handler']=\GO\Base\Data\JsonResponse::javascript('function(){'.$model->getDefaultHandler()->getHandler($model).'}');
			}
		}
		$record['thumb_url'] = $model->thumbURL;

		return $record;
	}

	public function formatTrashListRecord($record, $model)
	{
		$record['fullPath'] = htmlspecialchars($model->fullPath);
		$record['entity'] = $model->entityType->name === "Folder" ? "d": "f";
		$record['deletedByUser'] = htmlspecialchars($model->deletedByUser->displayName, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		return $record;
	}

	private function _checkExistingModelFolder($model, $folder, $mustExist=false) {

		\GO::debug("Check existing model folder ".$model->className()."(ID:".$model->id." Folder ID: ".$folder->id." ACL ID: ".$model->findAclId().")");

		if(!$folder->fsFolder->exists())
		{
			//throw new \Exception("Fs folder doesn't exist! ".$folder->fsFolder->path());
			\GO::debug("Deleting it because filesystem folder doesn't exist");
			$folder->readonly = 1; //makes sure acl is not deleted
			$folder->delete(true);
			if($mustExist)
				return $this->_createNewModelFolder($model);
			else
				return 0;
		}

		$currentPath = $folder->path;
		$newPath = \go\core\util\StringUtil::normalize(rtrim($model->buildFilesPath(),'.'));
		

		if(!$newPath)
			return false;

		if(\GO::router()->getControllerAction()=='checkdatabase'){
			//Always ensure folder exists on check database
			$destinationFolder = Folder::model()->findByPath(
							dirname($newPath), true, array('acl_id'=>$model->findAclId(),'readonly'=>1));
		}

		if ($currentPath != $newPath) {

			\GO::debug("Moving folder ".$currentPath." to ".$newPath);

			//model has a new path. We must move the current folder
			$destinationFolder = Folder::model()->findByPath(
							dirname($newPath), true, array('acl_id'=>$model->findAclId(),'readonly'=>1));


			//sometimes the folder must be moved into a folder with the same. name
			//for example:
			//projects/Name must be moved into projects/Name/Name
			//then we temporarily move it to a temp name
			if($destinationFolder->id==$folder->id || $destinationFolder->fsFolder->isSubFolderOf($folder->fsFolder)){
				\GO::debug("Destination folder is the same!");
				$folder->name=uniqid();
				$folder->systemSave=true;
				$folder->save(true);

				\GO::debug("Moved folder to temp:".$folder->fsFolder->path());

				\GO::modelCache()->remove("GO\Files\Model\Folder");

				$destinationFolder = Folder::model()->findByPath(
							dirname($newPath), true);
				

				\GO::debug("Now moving to:".$destinationFolder->fsFolder->path());

			}

			if($destinationFolder->id==$folder->id){
				throw new \Exception("Same ID's!");
			}

			$fsFolder = new \GO\Base\Fs\Folder($newPath);
//          $fsFolder->appendNumberToNameIfExists();

			if(($existingFolder = $destinationFolder->hasFolder($fsFolder->name()))){
				\GO::debug("Merging into existing folder.".$folder->path.' ('.$folder->id.') -> '.$existingFolder->path.' ('.$existingFolder->id.')');
				//if (!empty($model->acl_id))
				$existingFolder->acl_id = $model->findAclId();
				$existingFolder->visible = 0;
				$existingFolder->readonly = 1;
				$existingFolder->save(true);

				$folder->systemSave = true;

				$existingFolder->moveContentsFrom($folder, true);

				//delete empty folder.
				$folder->readonly = 1; //makes sure acl is not deleted
				$folder->delete(true);

				return $existingFolder->id;

			}else
			{
//              if ($model->acl_id>0)
//                  $folder->acl_id = $model->acl_id;
//              else
//                  $folder->acl_id=0;
				$folder->acl_id = $model->findAclId();

				$folder->name = $fsFolder->name();
				$folder->parent_id = $destinationFolder->id;
				$folder->systemSave = true;
				$folder->visible = 0;
				$folder->readonly = 1;
				if($folder->isModified())
					if(!$folder->save(true)){
						throw new \Exception(var_export($folder->getValidationErrors(), true));
					}
			}
		}else
		{
			\GO::debug("No change needed");
//          if ($model->acl_id>0)
//              $folder->acl_id = $model->acl_id;
//          else
//              $folder->acl_id=0;
			$folder->acl_id = $model->findAclId();
			$folder->systemSave = true;
			$folder->visible = 0;
			$folder->readonly = 1;
			if($folder->isModified())
				$folder->save(true);
		}

		return $folder->id;
	}

	private function _createNewModelFolder(\GO\Base\Db\ActiveRecord $model) {

		GO::debug("Create new model folder ".$model->className()."(ID:".$model->id.")");
		$filesPath = \go\core\util\StringUtil::normalize(rtrim($model->buildFilesPath(),'.'));
		$folder = Folder::model()->findByPath($filesPath,true, array('readonly'=>1));
		
		if(!$folder){
			throw new \Exception("Failed to create folder ".$filesPath);
		}
//      if (!empty($model->acl_id))
//          $folder->acl_id = $model->acl_id;

		$folder->acl_id=$model->findAclId();
		
		$folder->visible = 0;
		$folder->readonly = 1;
		$folder->systemSave = true;
		$folder->save(true);
		
		return $folder->id;
	}

	/**
	 * @param array $params
	 * @return array
	 * @throws AccessDenied
	 */
	protected function checkEntityFolder($params)
	{
		$entityType = \go\core\orm\EntityType::findByName($params['model']);
		$cls = $entityType->getClassName();

		$entity = $cls::findById($params['id']);
		if(!$entity) {
			throw new \go\core\exception\NotFound();
		}
		if(!$entity->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new Forbidden();
		}

		// Creating the folder saves the entity, so it requires write permission like for legacy models
		$folder = Folder::model()->findForEntityWithPermission($entity);
		return [
			"success" => true,
			"files_folder_id" => $folder->id,
			"path" =>  $folder->path
		];
	}

	/**
	 * check if a model folder exists
	 *
	 * @param array $params
	 * @return array
	 * @throws Exception
	 */
	protected function actionCheckModelFolder($params)
	{

		$cls = $params['model'];
		try {
			$cls = EntityType::findByName($params['model'])->getClassName();
		} catch(Exception $e) {
			// Notihing to see here. Probably a legagy model. Move along.
		}

		if(strpos($params['model'], '\\') === false && is_a($cls, '\\go\\core\\orm\\Entity', true)) {
			return $this->checkEntityFolder($params);
		}

		// Only models that have a files folder
		// Checked with is_a() on this line.
		// nosemgrep: go-class-from-request
		if(!is_string($cls) || !is_a($cls, \GO\Base\Db\ActiveRecord::class, true) || !$cls::model()->hasFiles()) {
			throw new \GO\Base\Exception\NotFound();
		}

		$model = $cls::model()->findByPk($params['id']);
		if(!$model) {
			throw new \GO\Base\Exception\NotFound();
		}

		// Creating the folder of the model requires write permission on the model
		$folderExists = $model->files_folder_id > 0 && Folder::model()->findByPk($model->files_folder_id, false, true);
		if(!$folderExists && !$model->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION)) {
			throw new AccessDenied();
		}

		$folderId =  $this->checkModelFolder($model, true, !empty($params['mustExist']));
		$folder = Folder::model()->findByPk($folderId);

		$response = [
			'success' => true,
			'files_folder_id' => $folderId,
			'path' => $folder->path
		];
		$this->fireEvent('afterCheckModelFolder', [$model, $folder, &$response]);

		return $response;
	}

	/**
	 * @param GO\Base\Db\ActiveRecord $model
	 * @param false $saveModel
	 * @param false $mustExist
	 * @return bool|int|mixed|string|null
	 * @throws AccessDenied
	 */
	public function checkModelFolder(\GO\Base\Db\ActiveRecord $model, $saveModel=false, $mustExist=false) {
		$oldAllowDeletes = \GO\Base\Fs\File::setAllowDeletes(false);
	
		$newFolder = false;
		$folder = false;
		if ($model->files_folder_id > 0){
			
			GO::debug('Model has files_folder_id '.$model->files_folder_id);

			$folder = Folder::model()->findByPk($model->files_folder_id, false, true);
			
			//record has an ID but the folder is missing from the database. Attempt to create new one.
			$mustExist = true;
		}

		if ($folder) {
			
			GO::debug('Folder exists in database');
					
			$model->files_folder_id = $this->_checkExistingModelFolder($model, $folder, $mustExist);

			if ($saveModel && $model->isModified()) {
				$model->save(true);
			}
		} elseif ($model->alwaysCreateFilesFolder() || $mustExist) {
			
			GO::debug('Folder does not exist in database. Will create it.');
		
			//this model has an acl_id. So we should create a shared folder with this acl.
			//this folder should always exist.
			//only new models that have it's own acl field should always have a folder.
			//otherwise it will be created when first accessed.
			$model->files_folder_id = $this->_createNewModelFolder($model);
			
			$newFolder = true;

			if ($saveModel && $model->isModified())
				$model->save(true);
		}

		if (empty($model->files_folder_id)) {
			$model->files_folder_id = 0;
		}

		 \GO\Base\Fs\File::setAllowDeletes($oldAllowDeletes);
		 
		 if($model->files_folder_id) {
			$this->fireEvent('checkmodelfolder', array($model, $folder, $newFolder));
		 }

		return $model->files_folder_id;
	}

	protected function actionProcessUploadQueue($params) {

		GO::setMaxExecutionTime(3600);

		$response['success'] = true;

		if (!isset($params['overwrite'])) {
			$params['overwrite'] = 'ask'; //can be ask, yes, no
		}

		$destinationFolder = Folder::model()->findByPk($params['destination_folder_id']);

		if (!$destinationFolder->checkPermissionLevel(\GO\Base\Model\Acl::CREATE_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		if(isset($params['blobs'])) {
			$paths = json_decode($params['blobs']);
		} else if(isset(\GO::session()->values['files']['uploadqueue'])) {
			$paths = \GO::session()->values['files']['uploadqueue'];
		} else {
			throw new \Exception("Nothing to process");
		}

		$this->processPaths($paths, $destinationFolder, $params['overwrite'], $response);
		$this->fireEvent('afterUpload', [$params, $destinationFolder]);
		return $response;
	}

	private function processPaths($paths, Folder $currentFolder, $overwrite, &$response) {

		while ($tmpfile = array_shift($paths)){
			if(!is_string($tmpfile)) {
				// its a json object with blob data
				$blob = $tmpfile;

				$tmpfile = Blob::buildPath($blob->id);
			} else{
				unset($blob);

				// A path may only point to the user's own temporary files. It could be any file on the server otherwise.
				if(!(new \GO\Base\Fs\File($tmpfile))->isTempFile()) {
					throw new \GO\Base\Exception\AccessDenied();
				}
			}

			$destinationFolder = $currentFolder;
			if (is_dir($tmpfile)) {
				$folder = new \GO\Base\Fs\Folder($tmpfile);
				if ($folder->exists()) {
					$folder->move($destinationFolder->fsFolder, false, true);
					$destinationFolder->addFileSystemFolder($folder);
				}
			} else {
				$file = new \GO\Base\Fs\File($tmpfile);
				$filename = $file->name();
				if(isset($blob)) {
					if(isset($blob->subfolder)) {
						while($fname = array_shift($blob->subfolder)){

							// Client input: never allow path separators or "..".
							$fname = StringUtil::normalize(FileSystemObject::stripInvalidChars((string) $fname));

							if($f = $destinationFolder->hasFolder($fname)) {
								$destinationFolder = $f;
							} else {
								$destinationFolder = $destinationFolder->addFolder($fname);
							}
						}
					}
					// Client input: never allow path separators or "..".
					$filename = FileSystemObject::stripInvalidChars((string) $blob->name);

				}

				if ($file->exists()) {

					$existingFile = $destinationFolder->hasFile($filename);
					if ($existingFile) {
						switch ($overwrite) {
							case 'ask':
//								array_unshift($paths, $tmpfile);
								$response['fileExists'] = $filename;
								continue 2;
							case 'yes':
								$params['overwrite'] = 'ask';
							case 'yestoall':
								//we dont want overwrite file in no case
								$newFile = GO\Base\Fs\File::tempFile();
								$file = $file->linkOrCopy($newFile);

								$existingFile->replace($file);

								break;
							case 'no':
								$params['overwrite'] = 'ask';
							case 'notoall':
								continue 2;
						}
					} else {
						$newFile = GO\Base\Fs\File::tempFile();
						$file = $file->linkOrCopy($newFile);

						$destinationFolder->addFileSystemFile($file, false, $filename);

					}
					$response['success'] = true;
				}
			}
		}

	}

	/**
	 * Check if user uploaded the same blob more than once so the blob must be copied
	 *
	 * @param $id
	 * @param $blobs
	 */
	private function blobIsNeededAgain($id, $blobs) {
		foreach($blobs as $blob) {
			if($blob->id == $id) {
				return true;
			}
		}
		return false;
	}

	private function removeBlob($blobId) {
		$blob = Blob::findById($blobId);
		if(!$blobId) {
			throw new \Exception("Blob not found");
		}
		return isset($blob->staleAt) ? $blob : false;

	}

	/**
	 * Find the files and folders to put in an archive and check that the user may read them.
	 *
	 * @param mixed $sources Paths relative to the file storage, from the client
	 * @return array<\GO\Files\Model\File|Folder>
	 * @throws NotFound
	 * @throws AccessDenied
	 */
	private function findArchiveSources($sources): array
	{
		if(!is_array($sources)) {
			throw new NotFound();
		}

		$models = [];
		foreach($sources as $source) {
			if(!is_string($source) || $source === '') {
				throw new NotFound();
			}

			$model = \GO\Files\Model\File::model()->findByPath($source);
			if(!$model) {
				$model = $this->findArchiveFolder($source);
			}

			if(!$model->getPermissionLevel()) {
				throw new AccessDenied();
			}

			$fsObject = $model instanceof Folder ? $model->fsFolder : $model->fsFile;
			$fsObject->checkFileStoragePath();

			$models[] = $model;
		}

		return $models;
	}

	/**
	 * Find a folder to put in an archive. It may be on disk only, when it was put there by something else than the
	 * file browser.
	 *
	 * @throws NotFound
	 * @throws AccessDenied
	 */
	private function findArchiveFolder(string $source): Folder
	{
		$folder = Folder::model()->findByPath($source);
		if($folder) {
			return $folder;
		}

		// The permissions of a folder that is not in the database are those of the last folder that is.
		$lastFound = Folder::model()->findByPath($source, false, [], true);
		if(!$lastFound) {
			throw new NotFound("Couldn't find '" . $source . "'");
		}
		if(!$lastFound->getPermissionLevel()) {
			throw new AccessDenied();
		}

		// nosemgrep: go-path-from-request
		$fsFolder = new \GO\Base\Fs\Folder(\GO::config()->file_storage_path . $source);
		$fsFolder->checkFileStoragePath();
		if(!$fsFolder->exists() || !$fsFolder->isFolder()) {
			throw new NotFound("Couldn't find '" . $source . "'");
		}

		$folder = Folder::model()->findByPath($source, true);
		if(!$folder) {
			throw new NotFound("Couldn't find '" . $source . "'");
		}
		$folder->syncFilesystem(true);

		return $folder;
	}

	/**
	 * Get what goes into an archive: the given files, and from the given folders only what the user may read.
	 *
	 * @param array<\GO\Files\Model\File|Folder> $models
	 * @param \GO\Base\Fs\Folder $workingFolder Names in the archive are relative to this folder
	 * @return array<string, string|null> see {@see \GO\Base\Fs\Zip::createFromEntries()}
	 */
	private function getArchiveEntries(array $models, \GO\Base\Fs\Folder $workingFolder): array
	{
		$prefix = $workingFolder->path() . '/';

		$entries = [];
		foreach($models as $model) {
			$path = $model instanceof Folder ? $model->fsFolder->path() : $model->fsFile->path();
			$name = str_starts_with($path, $prefix) ? substr($path, strlen($prefix)) : $model->name;

			if($model instanceof Folder) {
				$entries += $model->getArchiveEntries($name);
			} else {
				$entries[$name] = $path;
			}
		}

		return $entries;
	}

	protected function actionCompress($params) {

		ini_set('max_execution_time', 600);
		ini_set('memory_limit', '512M');
		//So other actions can run simultanuously
		GO::session()->closeWriting();

		$sources = json_decode($params['compress_sources'], true);

		$workingFolder = Folder::model()->findByPk($params['working_folder_id']);
		$destinationFolder = Folder::model()->findByPk($params['destination_folder_id']);
		// Checked with checkFileStoragePath() below.
		// nosemgrep: go-path-from-request
		$archiveFile = new \GO\Base\Fs\File(\GO::config()->file_storage_path.$destinationFolder->path . '/' . $params['archive_name'] . '.zip');
		$archiveFile->checkFileStoragePath();

		if(!$destinationFolder->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION)){
			throw new AccessDenied();
		}

		if($archiveFile->exists())
			throw new \Exception(sprintf(\GO::t("Filename %s already exists", "files"), $archiveFile->stripFileStoragePath()));
		
		$entries = $this->getArchiveEntries($this->findArchiveSources($sources), $workingFolder->fsFolder);

		if(\GO\Base\Fs\Zip::createFromEntries($archiveFile, $entries)){
			\GO\Files\Model\File::importFromFilesystem($archiveFile);
			$response['success']=true;
		}  else {
			throw new \Exception("ZIP creation failed");
		}


		return $response;
	}
	
	/**
	 * Compress the selected files and return as download
	 * 
	 * @param array $params
	 * @return boolean
	 * @throws \Exception
	 */
	protected function actionCompressAndDownload($params) {

		if(!isset($params['archive_name']))
			Throw new \Exception('No name for the archive given');
		
		ini_set('max_execution_time', 600);
		ini_set('memory_limit', '512M');
		GO::session()->closeWriting();

		$sources = json_decode($params['sources'], true);
		
		$workingFolder = false;
		
		// Read the sources and create objects from them
		$sourceObjects = array();
		
		// The total filesize in bytes
		$totalFileSize = 0;
		
		// The maximum filesize that is allowed to zip (Default is 256MB)
		$maxFilesize = GO::config()->zip_max_file_size;
		
		$sourceModels = $this->findArchiveSources($sources);

		foreach($sourceModels as $model){
			$sourceFile = $model instanceof Folder ? $model->fsFolder : $model->fsFile;
			
			// Increase the total filesize
			$totalFileSize += $sourceFile->size();
			
			if($totalFileSize >= $maxFilesize){
				throw new \Exception(sprintf(
					\GO::t("The total size of the files that are selected to be zipped is too big. (Only %s is allowed.)"),
					\GO\Base\Util\Number::formatSize($maxFilesize,2)
				));
			}
			
			// Set the workingFolder
			if(!$workingFolder){
				$workingFolder = $sourceFile->parent();
			}
		}

		if(!$workingFolder) {
			throw new NotFound();
		}

		$entries = $this->getArchiveEntries($sourceModels, $workingFolder);
		
		// Create the zipped temp file object
		$archiveFile = \GO\Base\Fs\File::tempFile($params['archive_name'],'zip');
		if($archiveFile->exists())
			throw new \Exception(sprintf(\GO::t("Filename %s already exists", "files"), $archiveFile->stripFileStoragePath()));
		
		// Create the zipfile
		if(\GO\Base\Fs\Zip::createFromEntries($archiveFile, $entries)){
			
			// Output download headers
//			\GO\Base\Util\Http::outputDownloadHeaders($archiveFile,false,true);
//			$archiveFile->output();
			$response['archive'] = $archiveFile->stripTempPath();
			$response['success'] = true;
		} else {
			throw new \Exception("ZIP creation failed");
		}
		
		return $response;
	}


	protected function actionDecompress($params){

		//So other actions can run simultanuously
		GO::session()->closeWriting();


		if (!\GO\Base\Util\Common::isWindows())
			putenv('LANG=en_US.UTF-8');

		$sources = json_decode($params['decompress_sources'], true);


		$workingFolder = Folder::model()->findByPk($params['working_folder_id']);
		
		if(!$workingFolder->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION)){
			throw new \GO\Base\Exception\AccessDenied("No permission to write in the target folder.");
		}

		$workingFsFolder = $workingFolder->fsFolder;
		$workingFsFolder->checkFileStoragePath();

		if(!is_array($sources)) {
			throw new \Exception("Invalid request");
		}

		// Check all archives first, so nothing is extracted when one of them may not be read
		$files = [];
		foreach($sources as $filePath) {
			$fileModel = \GO\Files\Model\File::model()->findReadableByPath($filePath);
			$fileModel->fsFile->checkFileStoragePath();
			$files[] = $fileModel->fsFile;
		}

		foreach ($files as $file) {
			// Extract in a staging folder so links and other special files in the archive never end up in the file storage
			$stagingFolder = \GO\Base\Fs\Folder::tempFolder(uniqid('decompress'));
			try {
				$this->extractArchive($file, $stagingFolder);
				$this->removeUnsafeItems($stagingFolder);
				if(strtolower($file->extension()) == 'zip') {
					$this->_convertZipEncoding($stagingFolder);
				}
				$this->importExtracted($stagingFolder, $workingFsFolder);
			} finally {
				// deleting a link removes the link only, not what it points to
				$stagingFolder->delete();
			}
		}

		$workingFolder->syncFilesystem(true);

		return array('success'=>true);

	}

	/**
	 * Extract an archive into an empty folder
	 *
	 * @throws \Exception
	 */
	private function extractArchive(\GO\Base\Fs\File $file, \GO\Base\Fs\Folder $destination): void
	{
		switch(strtolower($file->extension())) {
			case 'zip':
				if(class_exists("\ZipArchive")){
					$zip = new \ZipArchive;
					if($zip->open($file->path()) !== true) {
						throw new \Exception("Could not decompress");
					}
					$zip->extractTo($destination->path());
					$zip->close();
				} else {
					$cmd = \GO::config()->cmd_unzip.' -n '.escapeshellarg($file->path()).' -d '.escapeshellarg($destination->path());
					exec($cmd, $output, $ret);
					if($ret!=0) {
						throw new \Exception("Could not decompress\n".implode("\n",$output));
					}
				}
				break;

			case 'gz':
			case 'tgz':
			case 'tar':
				$flags = strtolower($file->extension()) == 'tar' ? '' : 'z';

				// Refuse archives with anything else than files and folders, like (hard) links or devices. A hard link
				// through a link extracted earlier would share its data with a file outside the archive.
				exec(\GO::config()->cmd_tar.' -t'.$flags.'vf '.escapeshellarg($file->path()), $output, $ret);
				if($ret!=0) {
					throw new \Exception("Could not decompress\n".implode("\n",$output));
				}
				foreach($output as $line) {
					if($line !== '' && $line[0] !== '-' && $line[0] !== 'd') {
						throw new \Exception(\GO::t("The archive contains links or other special files and can't be decompressed", "files"));
					}
				}

				$output = [];
				$cmd = \GO::config()->cmd_tar.' -x'.$flags.'f '.escapeshellarg($file->path()).' --no-same-owner --no-same-permissions -C '.escapeshellarg($destination->path());
				exec($cmd, $output, $ret);
				if($ret!=0) {
					throw new \Exception("Could not decompress\n".implode("\n",$output));
				}
				break;

			default:
				throw new \Exception("Unsupported archive type");
		}
	}

	/**
	 * Remove symbolic links and everything that isn't a regular file or folder from an extracted archive
	 *
	 * @throws \Exception when a file has more than one hard link, because writing it would change another file too
	 */
	private function removeUnsafeItems(\GO\Base\Fs\Folder $folder): void
	{
		$dir = @opendir($folder->path());
		if(!$dir) {
			return;
		}
		while(false !== ($name = readdir($dir))) {
			if($name === '.' || $name === '..') {
				continue;
			}
			$path = $folder->path() . '/' . $name;
			// check for links first, because is_dir() and is_file() follow them
			if(is_link($path)) {
				unlink($path);
			} else if(is_dir($path)) {
				$this->removeUnsafeItems(new \GO\Base\Fs\Folder($path));
			} else if(!is_file($path)) {
				unlink($path);
			} else if(stat($path)['nlink'] > 1) {
				closedir($dir);
				throw new \Exception(\GO::t("The archive contains links or other special files and can't be decompressed", "files"));
			}
		}
		closedir($dir);
	}

	/**
	 * Move the extracted files and folders into the destination, merging with folders that already exist.
	 *
	 * Hidden files are skipped like the file storage does.
	 *
	 * @throws \GO\Base\Exception\AccessDenied when an existing item in the destination is a link
	 */
	private function importExtracted(\GO\Base\Fs\Folder $source, \GO\Base\Fs\Folder $destination): void
	{
		foreach($source->ls() as $item) {
			$target = $destination->path() . '/' . $item->name();
			if(is_link($target)) {
				throw new \GO\Base\Exception\AccessDenied();
			}

			if($item->isFolder()) {
				$targetFolder = new \GO\Base\Fs\Folder($target);
				if(!$targetFolder->exists()) {
					$targetFolder->create();
				} else if(!is_dir($target)) {
					continue;
				}
				$this->importExtracted($item, $targetFolder);
			} else {
				if(is_dir($target)) {
					continue;
				}
				$item->move($destination);
			}
		}
	}
	
	private function _convertZipEncoding(\GO\Base\Fs\Folder $folder, $charset='CP850'){
		$items = $folder->ls();
		
		foreach($items as $item){
			
			if(!\GO\Base\Util\StringHelper::isUtf8($item->name()))
				$item->rename(\GO\Base\Util\StringHelper::clean_utf8($item->name(), $charset));

			if($item->isFolder()){
				$this->_convertZipEncoding($item, $charset);
			}
		}
	}


	/**
	 * The savemailas module can send attachments along to be stored as files with
	 * a note, task, event etc.
	 *
	 * @param type $response
	 * @param type $model
	 * @param type $params
	 */
	public function processAttachments(&$response, &$model, &$params){
		//Does this belong in the controller?
		if (!empty($params['tmp_files'])) {
			$tmp_files = json_decode($params['tmp_files'], true);

			if(count($tmp_files)){
				$folder_id = $this->checkModelFolder($model, true, true);

				$folder = Folder::model()->findByPk($folder_id);

				while ($tmp_file = array_shift($tmp_files)) {
					if (!empty($tmp_file['tmp_file'])) {

						$file = new \GO\Base\Fs\File(\GO::config()->tmpdir.$tmp_file['tmp_file']);
						$file->move(new \GO\Base\Fs\Folder(\GO::config()->file_storage_path . $folder->path));
						$file->shortenFileName();
						$folder->addFile($file->name());
					}
				}
			}
		}
	}


	protected function actionImages($params){
		if(isset($params["id"])){
			$currentFile = \GO\Files\Model\File::model()->findByPk($params["id"]);
			if(!$currentFile) {
				throw new \GO\Base\Exception\NotFound();
			}
		}else
		{
			// The images of the folder are listed, so the user must be allowed to read it
			$currentFile = \GO\Files\Model\File::model()->findReadableByPath($params["path"] ?? '');
		}

		$folder = $currentFile->folder();

		$thumbParams = json_decode($params['thumbParams'], true);

		$response["success"]=true;
		$response['images']=array();
		$response['index']=$index=0;

		if(!isset($params["sort"]))
			$params["sort"]="name";

		if(!isset($params["dir"]))
			$params["dir"]="ASC";

		$findParams = \GO\Base\Db\FindParams::newInstance()
						->order($params["sort"], $params["dir"]);

		$stmt = $folder->files($findParams);
		while($file = $stmt->fetch()){
			if($file->isImage()){
				if($file->id == $currentFile->id)
					$response['index']=$index;

				$index++;

				$isHeic = $file->extension == 'heic' || $file->extension == 'heif';
				$downloadUrl = $file->getDownloadURL(false);
				$response['images'][]=array(
					"name"=>$file->name,
					"download_path"=> $downloadUrl,
					"full_size_url"=> !$isHeic ? $downloadUrl : $file->getThumbUrl(['noop' => true]),
					"src"=>$file->getThumbUrl($thumbParams)
				);
			}
		}

		return $response;
	}
	
	
	/**
	 * Delete a single not. Must be a POST request
	 *
	 * @param int $id
	 * @throws Exception
	 * @throws \GO\Base\Exception\NotFound
	 */
	protected function actionDelete($id) {

		if (!GO::request()->isPost() && !GO::environment()->isCli()) {
			throw new Exception('Delete must be a POST request');
		}

		$model = Folder::model()->findByPk($id);
		if (!$model)
			throw new \GO\Base\Exception\NotFound();

		$model->delete();

		echo $this->render('delete', array('success'=> true, 'model' => $model));
	}

	/**
	 * Try to restore a trashed item to its original place.
	 *
	 * @param array $params
	 * @return true[]
	 * @throws AccessDenied
	 * @throws DbException
	 * @throws GO\Base\Exception\NotFound
	 * @throws \go\core\http\Exception
	 */
	protected function actionRestore(array $params): array
	{
		return $this->doTrashAction($params, "restore");
	}

	/**
	 * Remove trashed items permanently
	 *
	 * @param array $params
	 * @return true[]
	 * @throws GO\Base\Exception\NotFound
	 * @throws \go\core\http\Exception
	 */
	protected function actionDeleteFromTrash(array $params): array
	{
		return $this->doTrashAction($params, "deletePermanently");
	}


	private function doTrashAction(array $params, string $action): array
	{
		if (!isset($params['ids'])) {
			throw new \go\core\http\Exception(412, "Missing ids");
		}

			foreach (explode(',', $params['ids']) as $id) {
				$trashPanda = GO\Files\Model\TrashedItem::model()->findByPk($id);
				if (!$trashPanda) {
					// Do we need an exception here?
					throw new \GO\Base\Exception\NotFound();
				}
//			try {
				if (method_exists($trashPanda, $action)) {
					$trashPanda->$action();
				} else {
					throw new \go\core\http\Exception(412, "Unknown action '$action'");
				}
//			}
//			catch (\Exception $e) {
//				throw new \go\core\http\Exception(500, $e->getMessage());
//			}
			}


		return ['success' => true];
	}

	/**
	 * @param $model
	 * @return mixed
	 */
	protected function checkLoadPermissionLevel($model)
	{
		return $model->checkPermissionLevel($model->isNew() ?\GO\Base\Model\Acl::CREATE_PERMISSION : \GO\Base\Model\Acl::READ_PERMISSION);
	}

}
