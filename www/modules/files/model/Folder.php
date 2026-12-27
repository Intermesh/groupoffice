<?php

/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @version $Id: Folder.php 7607 2011-09-01 15:44:36Z <<USERNAME>> $
 * @copyright Copyright Intermesh
 * @author <<FIRST_NAME>> <<LAST_NAME>> <<EMAIL>>@intermesh.nl
 */

namespace GO\Files\Model;

use Exception;
use GO;
use go\core\fs\FileSystemObject;
use go\core\fs\Folder as GoFolder;
use go\core\model\Acl;
use go\core\model\Module;
//use modules\files\model\TrashedItem;

/**
 * The Folder model
 *
 * Top level folders with parent_id=0 are readable to everyone with access to
 * the files module automatically. This is done in the validate() function of this model.
 *
 * A shared folder has an acl_id set. When the system checks permissions it will
 * recursively search up the tree until it finds a folder that has an acl_id.
 *
 * @property int $user_id
 * @property int $id
 * @property int $parent_id
 * @property StringHelper $name
 * @property StringHelper $path Relative path from \GO::config()->file_storage_path
 * @property boolean $visible When this folder is shared it only shows up in the tree when visible is set to true
 * @property int $acl_id
 * @property StringHelper $comments
 * @property boolean $thumbs Show this folder in thumbnails
 * @property int $ctime
 * @property int $mtime
 * @property int $muser_id
 * @property int $quota_user_id The filesize will be substracted from this user its quota
 * @property boolean $readonly Means this folder is readonly even to the administrator! eg. Home folders may never be edited.
 * @property StringHelper $cm_state The stored state of the column model whebn apply state is true
 * @property boolean $apply_state Apply the configured state of the column model to everybody.
 * @property \GO\Base\Fs\Folder $fsFolder
 * @property int $acl_write
 *
 * @property GO\Files\Model\Folder $parent
 * @property GO\Base\Model\User $quotaUser
 * @property GO\Files\Model\Folder[]|\GO\Base\Db\ActiveStatement $folders
 * @property GO\Files\Model\File[]|\GO\Base\Db\ActiveStatement $files
 * @property GO\Files\Model\FolderNotification[] $notifyUsers
 * @property GO\Files\Model\FolderPreference[] $preferences
 * @property GO\Files\Model\SharedRootFolder[] $sharedRootFolders
 */
class Folder extends \GO\Base\Db\ActiveRecord {
	
	use \go\core\orm\CustomFieldsTrait;

	private $_path;
	
	public $recursiveApplyCustomFieldCategories = false;

	//prevents acl id's to be generated automatically by the activerecord.
	public $isJoinedAclField = true;

	public static $trimOnSave = false;

	public function aclOverwrite() {
		return false;
	}

	/**
	 *
	 * @var boolean Set to true by a system save so the readonly flag won't take effect in beforeSave
	 */
	public $systemSave = false;

	public static $deleteInDatabaseOnly = false;

	/**
	 * Properties of a folder that the system sets. Only administrators may send them.
	 *
	 * With "acl_id" a user would give a folder the permissions of something else, and sharing is done with "share".
	 * "readonly" marks the folders that the system made, like home folders.
	 *
	 * @return string[]
	 */
	public function systemAttributes(): array {
		return ['acl_id', 'user_id', 'muser_id', 'quota_user_id', 'readonly', 'visible', 'ctime', 'mtime'];
	}

	protected function init() {
		$this->columns['name']['required'] = true;
		return parent::init();
	}

	public static function getUserHomePath($username, $full = false) {
		if(isset(go()->getConfig()['userHomePath'])) {
			$path = str_replace('{username}', $username, go()->getConfig()['userHomePath']);
		} else{
			$path = 'users/' . $username;
		}

		return $full ? \GO::config()->file_storage_path . $path : $path;
	}


	protected function getCacheAttributes()
	{
		//	Otherwise it would break 3.7 to 4.X upgrade
		if (\GO::router()->getControllerRoute() == 'maintenance/upgrade') {
			return false;
		}

		// Don't search these folders because it may show too much
		// Not $this->visible: it is 0 for most folders, only shared folders are visible.
		if ($this->parent_id == 0) {
			return false;
		}

		$path = $this->path;
		//Don't cache tickets files because there are permissions issues. Everyone has read access to the types but may not see other peoples files.
		if (str_starts_with($path, 'tickets/')) {
			return false;
		}

		// Trashed items should not be cached either. You should NOT be able to use global search for Trash items.
		if (str_starts_with($path, 'trash/')) {
			return false;
		}

		return array('name' => $this->name, 'description' => $path);
	}

	/**
	 * Enable this function if you want this model to check the acl's automatically.
	 */
	public function aclField() {
		return 'acl_id';
	}

	public function findAclId()
	{
		//folder may have an acl ID if they don't have one we must recurse up the tree to find the acl.
		if ($this->acl_id > 0) {
			return $this->acl_id;
		} elseif($this->parent) {
			return $this->parent->findAclId();
		}
		return false;
	}

	public function hasLinks() {
		return true;
	}
	
	/**
	 * New records derrive the customfield settings from their parent
	 * @see customfields/CategoryController::actionSetAnabled
	 */
	public function deriveCustomfieldSettings(Folder $from) {
		return true;

	}
	
	public function recursivlyApplyCustomfieldSettings() {
		
		return true;
	}

	/**
	 * Returns the table name
	 */
	public function tableName() {
		return 'fs_folders';
	}

	public function getLogMessage($action){
                return $this->path;
	}

	/**
	 * Here you can define the relations of this model with other models.
	 * See the parent class for a more detailed description of the relations.
	 */
	public function relations() {
		return array(
				'parent' => array('type' => self::BELONGS_TO, 'model' => 'GO\Files\Model\Folder', 'field' => 'parent_id'),
				'quotaUser' => array('type' => self::BELONGS_TO, 'model' => 'GO\Base\Model\User', 'field' => 'quota_user_id'),
				'folders' => array('type' => self::HAS_MANY, 'model' => 'GO\Files\Model\Folder', 'field' => 'parent_id', 'delete' => true, 'findParams'=>  \GO\Base\Db\FindParams::newInstance()->order('name','ASC')),
				'files' => array('type' => self::HAS_MANY, 'model' => 'GO\Files\Model\File', 'field' => 'folder_id', 'delete' => true),
				'notifyUsers'=>array('type' => self::HAS_MANY, 'model' => 'GO\Files\Model\FolderNotification', 'field' => 'folder_id', 'delete' => true),
				'preferences'=>array('type' => self::HAS_MANY, 'model' => 'GO\Files\Model\FolderPreference', 'field' => 'folder_id', 'delete' => true),
				'sharedRootFolders'=>array('type' => self::HAS_MANY, 'model' => 'GO\Files\Model\SharedRootFolder', 'field' => 'folder_id', 'delete' => true),
		);
	}

	protected function getLocalizedName() {
		return \GO::t("Folder", "files");
	}

	/**
	 * This getter recursively builds the folder path.
	 * @return string
	 */
	protected function getPath($forceResolve = false)
	{

		if ($forceResolve || !isset($this->_path)) {
			$this->_path = $this->name;
			$currentFolder = $this;

			$ids = array();

			if (!empty($this->id)) {
				$ids[] = $this->id;
			}

			while ($currentFolder = $currentFolder->parent) {
				if (in_array($currentFolder->id, $ids)) {
					throw new Exception("Infinite folder loop detected in " . $this->_path . " " . implode(",", $ids));
				} else {
					$ids[] = $currentFolder->id;
				}

				$this->_path = $currentFolder->name . '/' . $this->_path;
			}
		}
		return $this->_path;
	}


	public function getIdPath() {
		$currentFolder = $this;
		$path = $this->id;
		$ids[]=$this->id;
		while ($currentFolder = $currentFolder->parent) {

			if(in_array($currentFolder->id, $ids))
				throw new Exception("Infinite folder loop detected in ".$this->_path." ".implode(",", $ids));
			else
				$ids[]=$currentFolder->id;

			$path = $currentFolder->id . '/' . $path;
		}

		return $path;
	}

	public function getFullPath() {
		$currentFolder = $this;
		
		$ids=array();
		if(!empty($this->id))
			$ids[]=$this->id;
			
		$fullPath = $this->name;
		while ($currentFolder = $currentFolder->parent) {

			if(in_array($currentFolder->id, $ids))
				throw new Exception("Infinite folder loop detected in ".$this->_path." ".implode(",", $ids));
			else
				$ids[]=$currentFolder->id;

			$fullPath = $currentFolder->name . '/' . $fullPath;

		}

		
		return $fullPath;
	}
	
	/**
	 * Get a URL to show the folder directy in the files module.
	 *
	 * @return string
	 */
	public function getExternalURL(): string
	{
		return \GO::config()->orig_full_url . '#folder/' .$this->id;
	}

	public function getFolderIdsInPath($folder_id){
		$ids=array();
		$currentFolder = Folder::model()->findByPk($folder_id);

		if(!$currentFolder)
			return $ids;

		while ($currentFolder = $currentFolder->parent) {
			$ids[] = $currentFolder->id;
		}
		return $ids;
	}

	protected function getFsFolder() {
		
		//\go\core\util\StringUtil::debugUTF8($this->path);
		
		return new \GO\Base\Fs\Folder(\GO::config()->file_storage_path . $this->path);
	}


	private function _checkParentId(){
		if($this->isModified("parent_id") && !empty($this->id)){
			$currentFolder=$this;

			while ($currentFolder = $currentFolder->parent) {
				if($currentFolder->id==$this->id){
					$this->setValidationError ("parent_id", "Can not move folder into this folder because it's a child");
					break;
				}
			}

			//throw new \Exception("test");
		}
	}

	public function validate() {

		$this->_checkParentId();

		// The name is appended to the parent path on disk, so it must not contain a path separator or be "..".
		if(($this->getIsNew() || $this->isModified('name')) && !\go\core\fs\FileSystemObject::isValidName((string) $this->name)) {
			$this->setValidationError('name', \GO::t("Invalid file or folder name", "files"));
		}

		if($this->parent_id==0 && $this->acl_id==0){
			//top level folders are readonly to everyone.
			$this->readonly=1;

			$mod = Module::findByName(null, "files", null);

			$this->acl_id = $mod->getShadowAclId();
		}
		return parent::validate();
	}

	/**
	 *
	 * @return \GO\Base\Fs\Folder
	 */
	private function _getOldFsFolder(){

		if($this->isNew)
			return $this->fsFolder;

		$filename = $this->isModified('name') ? $this->getOldAttributeValue('name') : $this->name;
		if($this->isModified('parent_id')){
			//file will be moved so we need the old folder path.
			$oldFolderId = $this->getOldAttributeValue('parent_id');
			$oldFolder = Folder::model()->findByPk($oldFolderId, false, true);
			if($oldFolder){
				$oldRelPath = $oldFolder->path;
				$oldPath = \GO::config()->file_storage_path . $oldRelPath . '/' . $filename;
			}else
			{
				return false;
			}

		}else{
			
			$parentPath = $this->parent ? $this->parent->path.'/' : '';
			
			$oldPath = \GO::config()->file_storage_path . $parentPath.$filename;
		}
		return new \GO\Base\Fs\Folder($oldPath);
	}
	
	public function checkNormalization() {
		
		if(!\go\core\util\StringUtil::isNormalized($this->name)) {
			\GO::debug("Normalizing $this->name to Unicode Form C");
			
			$name = \go\core\util\StringUtil::normalize($this->name);		
			
			if($this->getFsFolder()->exists()) {
				$this->getFsFolder()->rename($name);
			}
			
			if(!$this->getIsNew()) {
				go()->getDbConnection()->update('fs_folders',['name' => $name], ['id' => $this->id])->execute();
			}
			$this->name = $name;
			$this->_path = null;
		}
	}

	protected function beforeDelete()
	{
		// Never delete files elsewhere on the server through a link
		if(!Folder::$deleteInDatabaseOnly) {
			$this->fsFolder->checkFileStoragePath();
		}

		FileSystemObject::checkDeleteAllowed(new \go\core\fs\Folder($this->fsFolder->path()));

		return parent::beforeDelete();
	}

	protected function beforeSave() {

		// Never create, rename or move through a link to a folder elsewhere on the server
		$this->fsFolder->checkFileStoragePath();
		if(!$this->isNew && ($this->isModified('name') || $this->isModified('parent_id')) && $this->_getOldFsFolder()) {
			$this->_getOldFsFolder()->checkFileStoragePath();
		}
		
		//Normalize UTF-8. ONly form D works on MacOS webdav!
		$this->checkNormalization();
		//$this->name = \Normalizer::normalize($this->name, \Normalizer::FORM_D);		

		//check permissions on the filesystem
		if($this->isNew){
			
			if(!$this->fsFolder->firstExistingParent()->isWritable()){
				throw new Exception("Folder ".$this->fsFolder->firstExistingParent()->stripFileStoragePath()." (Creating ".$this->name.") is read only on the filesystem. Please check the file system permissions (hint: chown -R www-data:www-data /home/groupoffice)");
			}
		}else
		{
			if($this->isModified('name') || $this->isModified('parent_id')){			
				if($this->_getOldFsFolder() && $this->_getOldFsFolder()->exists() && !$this->_getOldFsFolder()->isWritable())
					throw new Exception("Folder ".$this->path." is read only on the filesystem. Please check the file system permissions (hint: chown -R www-data:www-data /home/groupoffice)");
			}
		}

		if(!$this->systemSave && !$this->isNew && $this->readonly){
			if($this->isModified('name') || $this->isModified('parent_id'))
				return false;
		}

		if($this->parent){
			$existingFolder = $this->parent->hasFolder($this->name);
			if($existingFolder && $existingFolder->id!=$this->id)
				throw new Exception(\GO::t("The folder already exists", "files").': '.$this->path);
		}
		
		if($this->isNew && empty($this->quota_user_id)){
			$shared_folder = $this;
			while(!$shared_folder->isSomeonesHomeFolder() && $shared_folder->parent_id!=0) {
				$shared_folder = $shared_folder->parent;
			}
			$this->quota_user_id = $shared_folder->user_id;
		}

		return parent::beforeSave();
	}

	public function setAttribute($name, $value, $format = false) {

		//so that path gets resolved again
		if($name=='parent_id')
			$this->_path=null;

		return parent::setAttribute($name, $value, $format);
	}

	protected function afterSave($wasNew) {

		if ($wasNew) {

			$this->fsFolder->create();


			//sync parent timestamp
			if($this->parent){
				$this->parent->mtime=$this->parent->fsFolder->mtime();
				$this->parent->save(true);

				$this->notifyUsers(
					$this->parent->id,
					FolderNotificationMessage::ADD_FOLDER,
					$this->name,
					$this->parent->getPath()
				);
				
				$this->deriveCustomfieldSettings($this->parent);
			}
			
		} else {

			$this->_path=null;

			if(!$this->fsFolder->exists()){

				//if the filesystem folder is missing check if we need to move it when the name or parent folder changes.
				// When the parent changes too, the move below renames it. Renaming here would rename another folder that
				// has the old name in the new parent, like in the trash.
				if($this->isModified('name') && !$this->isModified('parent_id')){

					Folder::model()->clearFolderCache();

					\GO::debug("Renaming from ".$this->getOldAttributeValue('name')." to ".$this->name);

					$oldFsFolder = new \GO\Base\Fs\Folder(dirname($this->fsFolder->path()).'/'.$this->getOldAttributeValue('name'));

					$oldFsFolder->rename($this->name);

					$this->notifyUsers(
						array(
							$this->id,
							$this->parent->id
						),
						FolderNotificationMessage::RENAME_FOLDER,
						$this->parent->path . '/' . $this->getOldAttributeValue('name'),
						$this->parent->path . '/' . $this->name
					);
				}
			}


			if($this->isModified('parent_id')){
				Folder::model()->clearFolderCache();
				//file will be moved so we need the old folder path.
				$oldFolderId = $this->getOldAttributeValue('parent_id');
				$oldFolder = Folder::model()->findByPk($oldFolderId, false, true);
				$oldRelPath = $oldFolder->path;

				$oldName = $this->isModified('name') ? $this->getOldAttributeValue('name') : $this->name;

				$oldPath = \GO::config()->file_storage_path . $oldRelPath . '/' . $oldName;

				$fsFolder = new \GO\Base\Fs\Folder($oldPath);

				$newRelPath = $this->getPath(true);

				$newFsFolder = new \GO\Base\Fs\Folder(\GO::config()->file_storage_path . dirname($newRelPath));

				if (!$fsFolder->move($newFsFolder, $this->name))
					throw new Exception("Could not rename folder on the filesystem");

				$this->notifyUsers(
					array(
							$this->id,
							$oldFolder->id,
							$this->parent->id
					),
					FolderNotificationMessage::MOVE_FOLDER,
					$oldRelPath . '/' . $oldName,
					$newRelPath
				);
			}


			
			if($this->recursiveApplyCustomFieldCategories == 'true') {
				$this->recursivlyApplyCustomfieldSettings();
			}
		}

		//sync parent timestamp

		if($this->isModified('parent_id')){
			if($this->parent){

				$oldFolderId = $this->getOldAttributeValue('parent_id');
				$oldFolder = \GO\Files\Model\Folder::model()->findByPk($oldFolderId, false, true);

					//so it won't sync the filesystem
				if($oldFolder){

					GO::debug('touching old parent');
					$oldFolder->touch();
				}

				GO::debug('touching parent');
				$this->parent->touch();
			}
		}

		return parent::afterSave($wasNew);
	}
	
	protected function internalGetPermissionLevel() {
		
		$level = parent::getPermissionLevel();
		if($level == \GO\Base\Model\Acl::WRITE_PERMISSION && $this->acl->usedIn != 'fs_folders.acl_id') {
			$level = \GO\Base\Model\Acl::DELETE_PERMISSION;
		}
		
		return $level;		
	}


	public function delete($ignoreAcl = false) {

		if(!$ignoreAcl && $this->readonly){
			throw new Exception(\GO::t("You can't delete this system folder", "files"));
		}

		return parent::delete($ignoreAcl);
	}

	protected function afterDelete() {

		\GO::debug("after delete ".$this->path." ".$this->fsFolder->path());

		if(!Folder::$deleteInDatabaseOnly)
			$this->fsFolder->delete();

		if($this->parent){
			$this->notifyUsers(
				array($this->id, $this->parent->id),
				FolderNotificationMessage::DELETE_FOLDER,
				$this->getPath()
			);
		}
		return parent::afterDelete();
	}


	private $_folderCache=array();

	public function save($ignoreAcl = false) {
		
		if(!$this->isModified() && !$this->isCustomFieldsModified() ){ // this will make it possible to set the "notify" in a folder see afterSubmit
			return true;
		}

		if(!$ignoreAcl && ($this->isNew || $this->isModified('parent_id'))) {
			$this->checkParentPermission();
		}

		return parent::save($ignoreAcl);
	}

	/**
	 * Check if the user may put this folder in its parent folder, and take it out of the old one when it's moved.
	 *
	 * The permission check of save() isn't enough for this: the level is kept from before the parent was changed, and
	 * a folder with its own ACL never looks at its parent.
	 *
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	private function checkParentPermission(): void
	{
		if(\GO::$ignoreAclPermissions || (\GO::user() && \GO::user()->isAdmin())) {
			return;
		}

		// Only administrators can make folders at the top
		$parent = empty($this->parent_id) ? null : Folder::model()->findByPk($this->parent_id, false, true);
		if(!$parent || !$parent->checkPermissionLevel(\GO\Base\Model\Acl::CREATE_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		if($this->isNew) {
			return;
		}

		// Moving a folder away is like deleting it from the old folder
		$aclId = $this->isModified('acl_id') ? $this->getOldAttributeValue('acl_id') : $this->acl_id;
		if(!($aclId > 0)) {
			$oldParent = Folder::model()->findByPk($this->getOldAttributeValue('parent_id'), false, true);
			$aclId = $oldParent ? $oldParent->findAclId() : false;
		}

		if(!$aclId || \GO\Base\Model\Acl::getUserPermissionLevel($aclId) < \GO\Base\Model\Acl::DELETE_PERMISSION) {
			throw new \GO\Base\Exception\AccessDenied();
		}
	}
	
	public function clearFolderCache(){
		$this->_folderCache=array();
	}
	/**
	 * Find a folder by path relative to \GO::config()->file_storage_path
	 *
	 * @param String $relpath
	 * @param boolean $autoCreate True to auto create the folders. ACL's will be ignored.
	 * @return Folder
	 */
	public function findByPath($relpath, $autoCreate=false, $autoCreateAttributes=array(), $returnLastFound = false) {


		$oldIgnoreAcl = \GO::setIgnoreAclPermissions(true);
		try {
			return $this->internalFindByPath($relpath, $autoCreate, $autoCreateAttributes, $returnLastFound);
		} finally {
			// always restore it, also when creating a folder fails. Otherwise permissions are ignored for the rest of the request.
			\GO::setIgnoreAclPermissions($oldIgnoreAcl);
		}
	}

	private function internalFindByPath($relpath, $autoCreate, $autoCreateAttributes, $returnLastFound) {
		$folder=false;
		if (substr($relpath, -1) == '/') {
			$relpath = substr($relpath, 0, -1);
		}

		$parts = explode('/', $relpath);
		$parent_id = 0;

		foreach($parts as $index=>$folderName){
			$lastFolder = $folder;
		
			$cacheKey = $parent_id.'/'.$folderName;

			if(!isset($this->_folderCache[$cacheKey])){

				$col = 't.name';

				$findParams = \GO\Base\Db\FindParams::newInstance();
				$findParams->getCriteria()
								->addCondition('parent_id', $parent_id)
								->addBindParameter(':name', $folderName)
								->addRawCondition($col, ':name'); //use utf8_bin for case sensivitiy and special characters.

				$folder = $this->findSingle($findParams);
				if (!$folder) {
					if (!$autoCreate) {
						if($returnLastFound) {
							return $lastFolder;
						} else{
							return false;
						}
					}

					$folder = new Folder();
					$folder->setAttributes($autoCreateAttributes);
					$folder->name = $folderName;
					$folder->parent_id = $parent_id;
					if(!$folder->save(true)){
						throw new Exception('Could not create folder: '.var_export($folder->getValidationErrors(), true));
					}
				}elseif(!empty($autoCreateAttributes))
				{
					//should not apply it to existing folders. this leads to unexpected results.
	//				$folder->setAttributes($autoCreateAttributes);
	//				$folder->save();
				}
				if(!GO::$disableModelCache){
					$this->_folderCache[$cacheKey]=$folder;
				}
			}else
			{
				$folder = $this->_folderCache[$cacheKey];
			}

			$parent_id = $folder->id;
		}

		return $folder;
	}

	/**
	 * Find a folder by a path that comes from the client and create it if it doesn't exist.
	 *
	 * The current user needs the given permission level on an existing folder. A missing folder is only created when the
	 * user may create folders in the nearest existing parent folder.
	 *
	 * @param string $relpath Relative path from \GO::config()->file_storage_path
	 * @param int $level Permission level required on the folder if it exists
	 * @return Folder
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	public function findOrCreateByPathWithPermission(string $relpath, int $level = \GO\Base\Model\Acl::READ_PERMISSION): Folder
	{
		$folder = $this->findByPath($relpath);
		if($folder) {
			if(!$folder->checkPermissionLevel($level)) {
				throw new \GO\Base\Exception\AccessDenied();
			}
			return $folder;
		}

		$parent = $this->findByPath($relpath, false, [], true);
		if(!$parent || !$parent->checkPermissionLevel(\GO\Base\Model\Acl::CREATE_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		return $this->findByPath($relpath, true);
	}
	/**
	 * Return the home folder of a user.
	 *
	 * @param \GO\Base\Model\User $user
	 */
	public function findHomeFolder($user){

		$folder = Folder::model()->findByPath($user->homeDir, true);

		if(empty($folder->acl_id)){
				$folder->setNewAcl($user->id);
		}

		$folder->user_id=$user->id;
		$folder->visible=1;
		$folder->readonly=1;
		//\GO::$ignoreAclPermissions=true;
		$folder->save(true);
		//\GO::$ignoreAclPermissions=false;

		return $folder;
	}

	/**
	 * Check if this folder is the home folder of a user.
	 *
	 * @return boolean
	 */
	public function isSomeonesHomeFolder(){
		if($this->isNew)
			return false;

		return $this->parent && $this->parent->name=='users' && $this->parent->parent_id==0;
	}
	
	
	private static $sharedRootFolders;
	private static function getSharedRootPaths() {
		
		if(!isset(static::$sharedRootFolders)) {
			static::$sharedRootFolders = [];
			$folders = Folder::model()->getTopLevelShares();
			foreach($folders as $folder) {
				static::$sharedRootFolders[]= $folder->getPath();
			}
			sort(static::$sharedRootFolders);
		}
				
		return static::$sharedRootFolders;		
	}

	
	public function getVirtualPath() {
		$path = $this->getPath();
		$parts = explode('/', $path);		
		
		if($parts[0] == 'users' && $parts[1] == GO::user()->username) {
			//$path = mb_substr($path, 6);
			array_shift($parts);
			return implode('/', $parts);
		} else
		{
			//Figure out shared path
			foreach(static::getSharedRootPaths() as $root) {
				if(strpos($path, $root) === 0) {
					return str_replace(dirname($root) .'/' , 'Shared/', $path);
				}
			}
		}
		
		return $path;
	}

	/**
	 * Add a file to this folder. The file must already be present on the filesystem.
	 *
	 * @param String $name
	 * @return File
	 */
	public function addFile($name, $ignoreAcl = false) {
		$file = new File();

		$file->folder_id = $this->id;
		$file->name = $name;


		if($file->save($ignoreAcl))
			return $file;
		else
			throw new \Exception("Could not add file: ".$file->path." Validation errors: ". implode( ", ", $file->getValidationErrors()));
	}

	/**
	 * Get a read only temporary folder
	 *
	 * @param null $userId
	 * @return false|Folder
	 * @throws Exception
	 */
	public function tmpFolder($userId = null) {
		if(!isset($userId)) {
			$userId = go()->getAuthState()->getUserId();
		}

		// see also File::isTempFile(). It relies on "tmp/"

		$folder = $this->findByPath('tmp/' . $userId, true);
		if(!$folder->acl_id || Acl::getUserPermissionLevel($folder->acl_id, $userId) != Acl::LEVEL_MANAGE) {
			$folder->setNewAcl($userId);
			if(!$folder->save(true)) {
				throw new Exception("Could not create temporary folder");
			}
		}

		return $folder;
	}

	/**
	 * Add a filesystem file to this folder. The file will be moved to this folder
	 * and added to the database.
	 *
	 * @param \GO\Base\Fs\File $file
	 * @param boolean $appendNumberToNameIfExists Set if a number needs to be added to the name if the file already exists.
	 * @return File
	 * @throws \Exception When the file can't be moved. Then no record is added and the file stays where it was.
	 */
	public function addFilesystemFile(\GO\Base\Fs\File $file, $appendNumberToNameIfExists=false, $newFilename = false){

		if(!File::checkQuota($file->size()))
			throw new \GO\Base\Exception\InsufficientDiskspace();

		// Without this check a record would be added for a file that isn't in the folder
		if(!$file->move($this->fsFolder, $newFilename, false, $appendNumberToNameIfExists)) {
			throw new \Exception("Could not move file " . $file->name() . " to folder " . $this->path);
		}
		$file->setDefaultPermissions();
		return $this->addFile($file->name());
	}

	/**
	 * Add a filesystem file to this folder. The file will be moved to this folder
	 * and added to the database.
	 *
	 * @param \GO\Base\Fs\File $file
	 * @return File
	 * @throws \Exception When the folder can't be moved. Then no record is added.
	 */
	public function addFilesystemFolder(\GO\Base\Fs\Folder $folder){
		if(!$folder->move($this->fsFolder)) {
			throw new \Exception("Could not move folder " . $folder->name() . " to folder " . $this->path);
		}
		return $this->addFolder($folder->name(), true);
	}

	/**
	 * Add an uploaded file
	 *
	 * @param array $filesArrayItem Item from the $_FILES array
	 * @return boolean
	 * @throws \Exception When the file can't be moved, for example because it wasn't uploaded. Then no record is added.
	 */
	public function addUploadedFile($filesArrayItem){

		$fsFile = new \GO\Base\Fs\File($filesArrayItem['tmp_name']);
		if(!$fsFile->move($this->fsFolder, $filesArrayItem['name'], true, true)) {
			throw new \Exception("Could not move uploaded file " . $filesArrayItem['name'] . " to folder " . $this->path);
		}

		return $this->addFile($fsFile->name());
	}

	/**
	 * Add a subfolder.
	 *
	 * @param String $name
	 * @return Folder
	 */
	public function addFolder($name, $syncFileSystem=false, $syncOnNextAccess=false){
		$folder = new Folder();
		$folder->parent_id = $this->id;
		$folder->name = $name;

		//file manager will compare database timestamp with filesystem when it's accessed.
		if($syncOnNextAccess)
			$folder->mtime=1;

		$folder->save();

		if($syncFileSystem)
			$folder->syncFilesystem();

		return $folder;
	}

	/**
	 * Adds missing files and folders from the filesystem to the database and
	 * removes files and folders from the database that are not on the filesystem.
	 *
	 * @param bool $recurseAll
	 * @param bool $recurseOneLevel
	 */
	public function syncFilesystem(bool $recurseAll=false, bool $recurseOneLevel=true) {

		if(\GO::config()->debug) {
			\GO::debug("syncFilesystem " . $this->path);
		}

		$oldIgnoreAcl = \GO::setIgnoreAclPermissions(true);

		$oldCache = \GO::$disableModelCache;
		$oldFileDeleteInDatabaseOnly = File::$deleteInDatabaseOnly;
		$oldFolderDeleteInDatabaseOnly = Folder::$deleteInDatabaseOnly;

		GO::$disableModelCache=$recurseAll;

		try {
			$this->internalSyncFilesystem($recurseAll, $recurseOneLevel);
		} finally {
			// always restore these, also when the sync fails. Otherwise permissions are ignored for the rest of the request.
			\GO::$disableModelCache=$oldCache;

			\GO::setIgnoreAclPermissions($oldIgnoreAcl);

			File::$deleteInDatabaseOnly=$oldFileDeleteInDatabaseOnly;
			Folder::$deleteInDatabaseOnly=$oldFolderDeleteInDatabaseOnly;
		}
	}

	private function internalSyncFilesystem(bool $recurseAll, bool $recurseOneLevel): void {

		if ($this->fsFolder->exists()) {
			$items = $this->fsFolder->ls();

			foreach ($items as $item) {
				// Links can point anywhere on the server, so they are never added to the file storage
				if ($item->isLink()) {
					\GO::debug("syncFilesystem skips symbolic link " . $item->path());
					continue;
				}
				if ($item->isFile()) {
					$file = $this->hasFile($item->name());
					if (!$file) {
						$this->addFile($item->name());
					} else {
						//this will update timestamp and size of file

						//todo: how can it be that $file->fsFile->exists() is needed here?
						// it happens when the file on disk has a trailing space and the db name doesn't.
						if ($file->fsFile->exists() && $file->mtime != $file->fsFile->mtime()) {
							$file->save();
						}
					}

				} else {

					$willSync = $recurseOneLevel || $recurseAll;

					$folder = $this->hasFolder($item->name());
					if (!$folder) {
						$folder = $this->addFolder($item->name(), false, !$willSync);
					}

					if ($willSync) {
						$folder->syncFilesystem($recurseAll, false);
					}
				}
			}
		} else {
			$this->fsFolder->create();
		}


		//make sure no filesystem items are deleted. Sometimes folders are stored as files somehow.
		File::$deleteInDatabaseOnly=true;
		Folder::$deleteInDatabaseOnly=true;

		$stmt= $this->folders();
		while($folder = $stmt->fetch()){
				if(!$folder->fsFolder->exists() || $folder->fsFolder->isFile() || $folder->fsFolder->isLink()) {
					$folder->delete(true);
				}
		}

		$stmt= $this->files();
		while($file = $stmt->fetch()){
				if(!$file->fsFile->exists() || $file->fsFile->isFolder() || $file->fsFile->isLink()) {
					$file->delete(true);
				}
		}

		$this->mtime=$this->fsFolder->mtime();
		$this->save(true);
	}

	/**
	 * Compares the database timestamp with the filesystem timestamp and syncs the
	 * folder if necessary.
	 */
	public function checkFsSync(){

		if(!$this->fsFolder->exists()) {
			throw new Exception("Folder " . $this->path . " doesn't exist on the filesystem! Please run a database check.");
		}

		\GO::debug('checkFsSync '.$this->path.' : '.$this->mtime.' < '.$this->fsFolder->mtime());

		if($this->mtime < $this->fsFolder->mtime()){
			\GO::debug("Filesystem folder ".$this->path." is not in sync with database. Will sync now.");
			$this->syncFilesystem ();
			$this->mtime=$this->fsFolder->mtime();
			$this->save(true);
		}
	}

	/**
	 * Add a user that will be notified by e-mail when something changes in the
	 * folder.
	 *
	 * @param int $user_id
	 * @param boolean $recursively If true, apply this to all subfolders.
	 */
	public function addNotifyUser($user_id,$recursively=false){
		if(!$this->hasNotifyUser($user_id)){
			$m = new FolderNotification();
			$m->folder_id = $this->id;
			$m->user_id = $user_id;
			$m->save();
		}
		if ($recursively) {
			$childFolderStmt = Folder::model()->findByAttribute('parent_id',$this->id);
			while ($childFolder = $childFolderStmt->fetch())
				$childFolder->addNotifyUser($user_id,true);
		}
  }

	/**
	 * Remove a user that will be notified by e-mail when something changes in the
	 * folder.
	 *
	 * @param int $user_id
	 * @param boolean $recursively If true, apply this to all subfolders.
	 */
	public function removeNotifyUser($user_id, $recursively=false){
		$model = FolderNotification::model()->findByPk(array('user_id'=>$user_id, 'folder_id'=>$this->pk));
		if($model)
			$model->delete();

		if ($recursively) {
			$childFolderStmt = Folder::model()->findByAttribute('parent_id',$this->id);
			while ($childFolder = $childFolderStmt->fetch())
				$childFolder->removeNotifyUser($user_id,true);
		}
	}

    /**
    * Check if a user receives notifications about changes in the folder.
    *
    * @param $user_id
    * @return bool
    */
    public function hasNotifyUser($user_id): bool
    {
        return FolderNotification::model()->findByPk(
            array('user_id'=>$user_id, 'folder_id'=>$this->pk)
        ) !== false;
    }

    /**
    *
    * @param int|array $folder_id
    * @param type $type
    * @param type $arg1
    * @param type $arg2
    */
	public function notifyUsers($folder_id, $type, $arg1, $arg2 = '')
	{
		if (GO::user()) {
			FolderNotification::model()->storeNotification($folder_id, $type, $arg1, $arg2);
		}
	}


	/**
	 * Check if this folder has a file by filename and return the model.
	 *
	 * @param String $filename
	 * @return File
	 */
	public function hasFile($filename){
		$col = 't.name';
		$findParams = \GO\Base\Db\FindParams::newInstance()
						->single();
		$findParams->getCriteria()
							->addBindParameter(':name', $filename)
							->addRawCondition($col, ':name'); //use utf8_bin for case sensivitiy and special characters.

		return $this->files($findParams);
	}

	/**
	 * Check if this folder has a file by filename and return the model.
	 *
	 * @param String $filename
	 * @return Folder
	 */
	public function hasFolder($filename){

		$findParams = \GO\Base\Db\FindParams::newInstance()
						->single();
		$findParams->getCriteria()
							->addBindParameter(':name', $filename)
							->addRawCondition('t.name', ':name');

		return $this->folders($findParams);
	}


	/**
	 * Checks if a filename exists and renames it.
	 *
	 * @access public
	 * @return string  New filename
	 */
	public function appendNumberToNameIfExists()
	{
		$origName= $this->name;
		$x=1;
		while($this->parent->hasFolder($this->name))
		{
			$this->name=$origName.' ('.$x.')';
			$x++;
		}
		return $this->name;
	}
	
	/**
	 * When this folder is copied or moved to a different home folder, the quota
	 * of all the folder inside this folder and the subfolder need to be
	 * substracted from the old homedir user when moved and added to the new 
	 */
	private function _recalculateQuota() {
		
		$oldUser = $this->quotaUser;
		
		//set quota user
		$shared_folder = $this;
		while(!$shared_folder->isSomeonesHomeFolder() && $shared_folder->parent_id!=0) {
			$shared_folder = $shared_folder->parent;
		}
		$this->quota_user_id = $shared_folder->user_id;
		
		//check if changed
		if($this->quota_user_id == $this->getOldAttributeValue('quota_user_id'))
			return;
		
		$newUser = $this->quotaUser;
		
		$folderIds = array($this->id);
		$recur = function($folders, $quota_user_id) use (&$folderIds, &$recur) {
			while($folder = $folders->fetch()){
				$folder->quota_user_id = $quota_user_id;
				$folderIds[] = $folder->id;
				$folder->save(true);
				$recur($folder->folders(), $quota_user_id); // <- recursion implied
			}
		};
		$recur($this->folders(), $this->quota_user_id);
		
		//sum size of the files in this folder
		$criteria = \GO\Base\Db\FindCriteria::newInstance()->addInCondition('folder_id', $folderIds);
		$fp = \GO\Base\Db\FindParams::newInstance()->select('SUM(size) as total')->criteria($criteria);
		$totalQuotaMoved = File::model()->findSingle($fp)->total;
		
		// add and substract quota
		if($oldUser) {
			$oldUser->calculatedDiskUsage(0 - $totalQuotaMoved)->save(true);
		}

		$newUser->calculatedDiskUsage($totalQuotaMoved)->save(true);
	}

	/**
	 * Move a folder to another folder
	 *
	 * @param Folder $destinationFolder
	 * @return boolean
	 */
	public function move(Folder $destinationFolder, bool $appendNumberToNameIfExists = false, bool $ignoreAcl = false): bool
	{
		$this->parent_id=$destinationFolder->id;
		if($appendNumberToNameIfExists) {
			$this->appendNumberToNameIfExists();
		}
		$this->_recalculateQuota();
		return $this->save($ignoreAcl);
	}
	
	protected function beforeDuplicate(&$duplicate) {
		
		if(!empty($duplicate->acl_id)) {
			$oldAcl = \GO\Base\Model\Acl::model()->findByPk($duplicate->acl_id);
			$duplicate->setNewAcl();
			$newAcl = \GO\Base\Model\Acl::model()->findByPk($duplicate->acl_id);
			$oldAcl->copyPermissions($newAcl);			
		}
		
		return parent::beforeDuplicate($duplicate);
	}

	/**
	 * Copy a folder to another folder
	 *
	 * @param Folder $destinationFolder
	 * @return boolean
	 */
	public function copy($destinationFolder, $newName=false){

		$this->fsFolder->checkFileStoragePath();

		if(\GO::config()->debug)
			\GO::debug("Copy folder ".$this->path." to ".$destinationFolder->path);

		if(!$newName)
			$newName=$this->name;

		$existing = $destinationFolder->hasFolder($newName);
		if(!$existing){
			$copy = $this->duplicate(array("parent_id"=>$destinationFolder->id,'name'=>$newName, 'quota_user_id'=>null),true, true);
			//$copy->parent_id=$destinationFolder->id;
			if(!$copy)
				return false;
			
			$copy->deriveCustomfieldSettings($this);

			$destinationFsFolder = $copy->fsFolder->parent();
//			$copy->fsFolder->delete();
			try{ // $copy directory already made but copy() might throw an exception when coping in the source folder
				// Only the folder itself is made here. What is in it is copied below, so subfolders that the user may not
				// read are not copied.
				if(!$this->fsFolder->copy($destinationFsFolder, $newName, false)) {
					return false;
				}
			} catch(Exception $e) {
				$copy->delete();
				throw $e;
			}
		}else
		{
			$copy = $existing;
			//if folder exist then merge the folder.
		}

		foreach($this->getReadableSubFolders() as $folder){
			if(!$folder->copy($copy))
				return false;
		}

		$stmt = $this->files();
		while($file = $stmt->fetch()){
			if(!$file->copy($copy))
				return false;
		}

		return true;
	}

	/**
	 * Get the subfolders that the current user may read, after adding what is new on disk to the database.
	 *
	 * A subfolder can have permissions of its own, so being allowed to read this folder doesn't mean the user may read
	 * everything in it. Use this instead of the "folders" relation or the folder on disk when copying or archiving for a
	 * user.
	 *
	 * @return Folder[]
	 */
	public function getReadableSubFolders(): array
	{
		if($this->fsFolder->exists()) {
			$this->checkFsSync();
		}

		// System code that ignores permissions, like copying a template, gets all folders.
		$stmt = \GO::$ignoreAclPermissions ? $this->folders() : $this->getSubFolders();

		return $stmt->fetchAll();
	}

	/**
	 * Get the files in this folder and its subfolders that the current user may read, to put in an archive.
	 *
	 * The folder on disk is not used, because it also holds subfolders that the user may not read.
	 *
	 * @param string $name The name of this folder in the archive
	 * @return array<string, string|null> The name in the archive with the path on disk, or null for an empty folder
	 */
	public function getArchiveEntries(string $name): array
	{
		$entries = [];

		foreach($this->getReadableSubFolders() as $folder) {
			$entries += $folder->getArchiveEntries($name . '/' . $folder->name);
		}

		$stmt = $this->files();
		while($file = $stmt->fetch()){
			$entries[$name . '/' . $file->name] = $file->fsFile->path();
		}

		if(empty($entries)) {
			$entries[$name] = null;
		}

		return $entries;
	}

	protected function getThumbURL() {

		$params = array(
				'src'=>$this->path,
				'foldericon'=> $this->acl_id ? 'folder_shared' : 'folder',
				'lw'=>100,
				'ph'=>100,
				'zc'=>1,
				'filemtime'=>$this->mtime
				);

		return \GO::url('core/thumb', $params);
	}

	/**
	 * Get all the subfolders of this folder. This function checks permissions in a
	 * special way. When folder have acl_id=0 they inherit permissions of the parent folder.
	 *
	 * @return \GO\Base\Db\ActiveStatement
	 */
	public function getSubFolders($findParams=false, $noGrouping=false){

		if (!$findParams)
			$findParams = \GO\Base\Db\FindParams::newInstance();

		$findParams->criteria(\GO\Base\Db\FindCriteria::newInstance()
			->addModel(Folder::model())
			->addCondition('parent_id', $this->id));

		if(!go()->getAuthState()->isAdmin()) {

			$findParams->ignoreAcl(); //We'll build a special acl check for folders that inherit permissions here.

			//$findParams->debugSql();

			$aclJoinCriteria = \GO\Base\Db\FindCriteria::newInstance()
				->addRawCondition('a.aclId', 't.acl_id', '=', false);

			$aclWhereCriteria = \GO\Base\Db\FindCriteria::newInstance()
				//->addRawCondition('a.acl_id', 'NULL','IS', false)
				->addCondition('acl_id', 0, '=', 't', false)
				->addInCondition("groupId", \GO\Base\Model\User::getGroupIds(\GO::user()->id), "a", false);

			$findParams->join(\GO\Base\Model\AclUsersGroups::model()->tableName(), $aclJoinCriteria, 'a', 'LEFT');

			$findParams->getCriteria()->mergeWith($aclWhereCriteria);

			if (!$noGrouping)
				$findParams->group(array('t.id'));
		}

		return Folder::model()->find($findParams);
	}
	
	/**
	 * Get an array of ids of all the folder inside this one
	 * @return array
	 */
	public function getSubFolderIds() {
		$ids = array();
		$ids[] = $this->id;
		$walkSubfolders = function($folder) use(&$ids, &$walkSubfolders) {
			foreach($folder->folders() as $sfolder) {

				if(empty($folder->acl_id) || $folder->getPermissionLevel()) {
					$walkSubfolders($sfolder);
					$ids[] = $sfolder->id;
				}
			}
			
		};
		$walkSubfolders($this);
		return $ids;
	}

	/**
	 * Checks if this folder has child folders and checks permissions too.
	 * @return boolean
	 */
	public function hasChildren(){
		return $this->getSubFolders(\GO\Base\Db\FindParams::newInstance()->single(), true);
	}

	/**
	 * Check if this folder has subfolders without checking permissions.
	 *
	 * @return boolean
	 */
	public function hasFolderChildren(){
		$folder = Folder::model()->findSingleByAttribute('parent_id', $this->id);

		return $folder!=false;
	}

	/**
	 * Check if this folder has files.
	 *
	 * @return boolean
	 */
	public function hasFileChildren(){
		$file = File::model()->findSingleByAttribute('folder_id', $this->id);

		return $file!=false;
	}

	/**
	 * Move all the files and folders from a given source folder into this folder.
	 *
	 * @param Folder $sourceFolder
	 * @param bool $mergeFolders
	 * @throws Exception
	 */
	public function moveContentsFrom(Folder $sourceFolder, $mergeFolders=false){

		//make sure database is in sync with filesystem.
		$sourceFolder->syncFilesystem(true);

		$stmt = $sourceFolder->folders();
		while($subfolder = $stmt->fetch()){
			\GO::debug("MOVE ".$subfolder->name);
			$subfolder->systemSave=true;
			if(!$mergeFolders){
				$subfolder->parent_id=$this->id;
				$subfolder->appendNumberToNameIfExists();
				if(!$subfolder->save(true)){
					throw new Exception("Could not save folder ".$subfolder->name." ".implode("\n", $subfolder->getValidationErrors()));
				}
			}else
			{
				if(($existingFolder = $this->hasFolder($subfolder->name))){
					$existingFolder->moveContentsFrom($subfolder, true);
					if(!$subfolder->delete(true)){
						throw new Exception("Could not delete folder ".$subfolder->name);
					}
				}else
				{
					$subfolder->parent_id=$this->id;
					if(!$subfolder->save(true)){
						throw new Exception("Could not save folder ".$subfolder->name." ".implode("\n", $subfolder->getValidationErrors()));
					}
				}
			}
		}

		$stmt = $sourceFolder->files();
		while($file = $stmt->fetch()){
			\GO::debug("MOVE ".$file->name);
			$file->folder_id=$this->id;
			$file->appendNumberToNameIfExists();
			if(!$file->save(true)){
				throw new Exception("Could not save file ".$file->name." ".implode("\n", $file->getValidationErrors()));
			}
		}
	}

	public function copyContentsFrom(Folder $sourceFolder, $mergeFolders=false){
		// only the subfolders that the user may read
		foreach($sourceFolder->getReadableSubFolders() as $subfolder){

			$subfolder->systemSave=true;
			if(!$mergeFolders){
				$subfolder->copy($this);
			}else
			{
				if(($existingFolder = $this->hasFolder($subfolder->name))){
					$existingFolder->copyContentsFrom($subfolder, true);
				}else
				{
					$subfolder->copy($this);
				}
			}
		}

		$stmt = $sourceFolder->files();
		while($file = $stmt->fetch()){
			$file->copy($this, false, true);
		}
	}

	/**
	 *
	 * @param string $name
	 * @return Folder
	 */
	public function getTopLevelShare($folderName){

		\GO::debug("getTopLevelShare($folderName)");

		// hidden file request by macos .DS_Store and ._template-icons
		if(substr($folderName, 0, 1) == ".") {
			return false;
		}

		if(!isset($this->_folderCache['Shared/'.$folderName])){
			$findParams = \GO\Base\Db\FindParams::newInstance();

			$findParams->joinRelation('sharedRootFolders')							
				->order('name','ASC')
				->single();

			$findParams->getCriteria()
						->addCondition('user_id', \GO::user()->id,'=','sharedRootFolders')
						->addBindParameter(':name', $folderName)
						->addRawCondition('t.name', ':name');

			$folder=$this->find($findParams);
			
			if(!$folder) {
				error_log("Could not find TopLevelShare ".$folderName);
				$folder = false;
			} elseif(!$folder->checkPermissionLevel(\GO\Base\Model\Acl::READ_PERMISSION)) {
				$folder = false;
			}

			$this->_folderCache['Shared/'.$folderName]=$folder;

			//for findByPath
			if($folder){
				if(!GO::$disableModelCache){
					$this->_folderCache[$folder->parent_id.'/'.$folderName]=$folder;
				}
			}

		}

		return $this->_folderCache['Shared/'.$folderName];
	}

	/**
	 *
	 * @param \GO\Base\Db\FindParams $findParams
	 * @return \GO\Base\Db\ActiveStatement
	 */
	public function getTopLevelShares($findParams=false){
		if(!$findParams)
			$findParams = new \GO\Base\Db\FindParams();

		$findParams->joinRelation('sharedRootFolders')
			//->ignoreAcl()
			->order('name','ASC')
			->limit(500);

		$findParams->getCriteria()
					->addCondition('user_id', \GO::user()->id,'=','sharedRootFolders');

		return $this->find($findParams);
	}

	/**
	 * Empty the folder
	 */
	public function removeChildren(){
		$stmt = $this->folders();
		while($subfolder = $stmt->fetch()){
			$subfolder->delete();
		}

		$stmt = $this->files();
		while($file = $stmt->fetch()){
			$file->delete();
		}
	}


	private function mergeEntityFolders($folder, $existingPath, $newPath) {

		$existingFS = new GoFolder($existingPath);
		$newFS = new GoFolder($newPath);

		//rename it if we need to move it into it's own children.
		if($newFS->isDescendantOf($existingFS)) {
			$folder->name=uniqid();
			$folder->systemSave=true;
			$folder->save(true);
		}

		$newFolder = Folder::model()->findByPath($newPath, true);
		$newFolder->moveContentsFrom($folder, true);
		$newFolder->visible = 1;
		$newFolder->readonly = 1;

		$folder->systemSave = true;
		//delete empty folder.
		$folder->readonly = 1; //makes sure acl is not deleted
		$folder->delete(true);
		return $newFolder;
	}

	/**
	 * The files folder of an entity, for a user who may read the entity
	 *
	 * Creating a missing folder saves the entity, so that needs write permission on the entity.
	 *
	 * @param \go\core\orm\Entity $entity
	 * @param bool $mayCreate False to return null instead of creating a missing folder, like for a client that may only
	 *   read
	 * @return Folder|null Null when the folder doesn't exist and $mayCreate is false
	 * @throws \go\core\exception\Forbidden When the user may not read the entity, or may not create its folder
	 */
	public function findForEntityWithPermission(\go\core\orm\Entity $entity, bool $mayCreate = true): ?Folder
	{
		if(!$entity->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ)) {
			throw new \go\core\exception\Forbidden();
		}

		$folderExists = !empty($entity->filesFolderId) && $this->findByPk($entity->filesFolderId, false, true);
		if(!$folderExists) {
			if(!$mayCreate) {
				return null;
			}
			if(!$entity->hasPermissionLevel(\go\core\model\Acl::LEVEL_WRITE)) {
				throw new \go\core\exception\Forbidden();
			}
		}

		return $this->findForEntity($entity);
	}

	/**
	 *
	 * @param \go\core\orm\Entity $entity
	 * @param bool $saveToEntity
	 * @return self
	 * @throws GO\Base\Exception\AccessDenied
	 */
	public function findForEntity(\go\core\orm\Entity $entity, $saveToEntity = true) {

		$filesPath = $entity->buildFilesPath();	

		$folder = empty($entity->filesFolderId) ? null : $this->findByPk($entity->filesFolderId, false, true);
		if($folder) {

			$existingPath = \go\core\util\StringUtil::normalize($folder->getPath());
			if($existingPath != $filesPath) {
				$newFolder = $this->mergeEntityFolders($folder, $existingPath, $filesPath);
				$newFolder->visible = 0;
				$newFolder->readonly = 1;
				$newFolder->acl_id = $entity->filesFolderAclId();
				$newFolder->save(true);

				$entity->filesFolderId = $newFolder->id;

				if($saveToEntity) {
					$entity->save();
				}

				return $newFolder;
			}

			return $folder;
		}

		
		$aclId = $entity->filesFolderAclId();
		$folder = \GO\Files\Model\Folder::model()->findByPath($filesPath,true, array('readonly'=>1));

		if(!$folder){
			throw new Exception("Failed to create folder ".$filesPath);
		}

		$folder->acl_id=$aclId;

		$folder->visible = 0;
		$folder->readonly = 1;
		$folder->systemSave = true;
		$folder->save(true);

		$entity->filesFolderId = $folder->id;
		if($saveToEntity && !$entity->save()) {
			throw new Exception("Could not save entity!");
		}
		
		return $folder;
		
	}

	/**
	 * Soft delete a folder by moving it to Trash
	 *
	 * @return void
	 * @throws Exception
	 */
	public function moveToTrash(): void
	{
		if($this->readonly) {
			throw new Exception(\GO::t("You can't delete this system folder", "files"));
		}

		// Moving to the trash is deleting, so it requires delete permission
		if(!$this->checkPermissionLevel(\GO\Base\Model\Acl::DELETE_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		$this->fsFolder->checkFileStoragePath();

		$trashFolder = Folder::model()->findByPath('trash');
		$originalParent = $this->parent;
		$originalPath = $this->fsFolder->path();

		// Only create the trash record when the folder was moved
		go()->getDbConnection()->beginTransaction();
		try {
			if (!$this->move($trashFolder, true, true) || !$this->fsFolder->move($trashFolder->fsFolder, false, false)) {
				throw new Exception("Unable to move current folder to trash");
			}

			\GO\Files\Model\TrashedItem::model()->saveForFolder($this, $originalParent);

			go()->getDbConnection()->commit();
		} catch (\Throwable $e) {
			go()->getDbConnection()->rollBack();
			// The folder may already have been moved, or renamed when its name exists in the trash
			\GO\Files\Model\TrashedItem::moveBackOnDisk($originalPath, [
				$trashFolder->fsFolder->path() . '/' . $this->name,
				dirname($originalPath) . '/' . $this->name
			]);
			throw $e;
		}
	}
}
