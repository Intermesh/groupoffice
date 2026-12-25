<?php

/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 * @version $Id: File.php 7607 2011-09-01 15:40:20Z <<USERNAME>> $
 * @copyright Copyright Intermesh
 * @author <<FIRST_NAME>> <<LAST_NAME>> <<EMAIL>>@intermesh.nl
 */

namespace GO\Files\Model;

use Exception;
use GO;
use GO\Base\Exception\AccessDenied;
use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\mail\Attachment;
use go\core\model\Module;
use GO\Files\Model\TrashedItem;
use go\modules\community\history\model\LogEntry;
use go\core\exception\NotFound;
use setasign\Fpdi\PdfParser\Type\PdfBoolean;

/**
 * The File model
 *
 * @property int $id
 * @property int $folder_id
 * @property String $name

 * @property int $locked_user_id
 * @property string $lock_id;
 * @property int $status_id
 * @property int $ctime
 * @property int $mtime
 * @property int $muser_id
 * @property int $size
 * @property int $user_id
 * @property String $comments
 * @property String $extension
 * @property int $expire_time
 * @property String $random_code
 * @property String $content_expire_date
 *
 * @property String $thumbURL
 *
 * @property String $downloadUrl
 *
 * @property String $path
 * @property \GO\Base\Fs\File $fsFile
 * @property Folder $folder
 * @property \GO\Base\Model\User $lockedByUser
 *
 * @property boolean $delete_when_expired
 * @property int $lock_expires_at
 */
class File extends \GO\Base\Db\ActiveRecord implements \GO\Base\Mail\AttachableInterface {

	use \go\core\orm\CustomFieldsTrait;

	public static $deleteInDatabaseOnly=false;

	private $_permissionLevel;

	public static $trimOnSave = false;

	/**
	 * Returns a static model of itself
	 *
	 * @param String $className
	 * @return File
	 */
	public static function model($className=__CLASS__) {
		return parent::model($className);
	}
	
	/**
	 * Enable this function if you want this model to check the acl's automatically.
	 */
	public function aclField() {
		return 'folder.acl_id';
	}

	public function title()
	{
		return $this->getPath();
	}

	/**
	 * Properties of a file that the system sets. Only administrators may send them.
	 *
	 * The download link is made with getEmailDownloadURL(), which requires delete permission for a link that deletes
	 * the file when it expires. A lock is set with lock() or by files/file/submit in the name of the user.
	 * "extension" isn't listed: the properties dialog sends it with the name, and it's taken from the name on save.
	 *
	 * @return string[]
	 */
	public function systemAttributes(): array {
		return ['user_id', 'muser_id', 'ctime', 'mtime', 'size', 'status_id', 'version',
			'expire_time', 'random_code', 'delete_when_expired', 'locked_user_id', 'lock_id', 'lock_expires_at'];
	}

	/**
	 * Returns the table name
	 */
	public function tableName() {
		return 'fs_files';
	}

	protected function getLocalizedName() {
		return \GO::t("File", "files");
	}

	public function customfieldsModel() {
		return "GO\Files\Customfields\Model\File";
	}

	public function hasLinks() {
		return true;
	}

	protected function getCacheAttributes()
	{
		$path = $this->path;

		//Don't cache tickets files because there are permissions issues. Everyone has read access to the types but may not see other peoples files.
		if (str_starts_with($path, 'tickets/')) {
			return false;
		}

		// Trashed items should not be cached either. You should NOT be able to use global search for Trash items.
		if (str_starts_with($path, 'trash/')) {
			return false;
		}

		if (!$this->folder) {
			return false;
		}

		return array('name' => $this->name, 'description' => $path, 'filter' => $this->folder->getIdPath() . "/");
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
				'lockedByUser' => array('type' => self::BELONGS_TO, 'model' => 'GO\Base\Model\User', 'field' => 'locked_user_id'),
				'folder' => array('type' => self::BELONGS_TO, 'model' => 'GO\Files\Model\Folder', 'field' => 'folder_id'),
				'versions' => array('type'=>self::HAS_MANY, 'model'=>'GO\Files\Model\Version', 'field'=>'file_id', 'delete'=>true),
		);
	}

	public function getPermissionLevel(){

		if(\GO::$ignoreAclPermissions)
			return \GO\Base\Model\Acl::MANAGE_PERMISSION;

		if(!$this->aclField())
			return -1;

		if(!\GO::user())
			return false;

		if(GO::user()->isAdmin()) {
			return \GO\Base\Model\Acl::MANAGE_PERMISSION;
		}

		//if($this->isNew && !$this->joinAclField){
		if(empty($this->{$this->aclField()}) && !$this->getIsJoinedAclField()){
			//the new model has it's own ACL but it's not created yet.
			//In this case we will check the module permissions.
			$module = $this->getModule();
			if($module=='base'){
				return \GO::user()->isAdmin() ? \GO\Base\Model\Acl::MANAGE_PERMISSION : false;
			}else
				return \GO::modules()->$module->permissionLevel;

		}else
		{
			if(!isset($this->_permissionLevel)){

				$acl_id = $this->findAclId();
				if(!$acl_id){
					throw new \Exception("Could not find ACL for ".$this->className()." with pk: ".$this->pk);
				}

				$this->_permissionLevel=\GO\Base\Model\Acl::getUserPermissionLevel($acl_id);// model()->findByPk($acl_id)->getUserPermissionLevel();
			}
			return $this->_permissionLevel;
		}

	}

	protected function init() {
		$this->columns['expire_time']['gotype'] = 'unixdate';
		$this->columns['content_expire_date']['gotype'] = 'unixdate';
		$this->columns['name']['required']=true;
		parent::init();
	}


	public function lock(string $id, int|null $userId = null) {
		$this->lock_id = $id;
		$this->locked_user_id = $userId ?? \GO::user()->id;

		// locks expire in 30 minutes. WOPI requires it: https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/rest/concepts#lock-length
		$this->lock_expires_at = time() + 1800;

	}
	/**
	 * Check if a file is locked by another user.
	 *
	 * A lock without an expiry time was set by the user and stays until it is unlocked.
	 *
	 * @return boolean
	 */
	public function isLocked($forYouToo = false){
		return !empty($this->locked_user_id) && ($forYouToo || !\GO::user() || $this->locked_user_id!=\GO::user()->id) && (empty($this->lock_expires_at) || time() < $this->lock_expires_at);
	}

	/**
	 * Check if the file has a lock that a user set with "Lock" in the menu. It has no expiry time, unlike the locks of
	 * WOPI, DAV and OnlyOffice, and stays until it is unlocked.
	 *
	 * @return bool
	 */
	public function hasUserLock(): bool {
		return !empty($this->locked_user_id) && empty($this->lock_expires_at);
	}

	public function unlockAllowed(){
		return ($this->locked_user_id==\GO::user()->id || \GO::user()->isAdmin()) && $this->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION);
	}

	public function getJsonData() {
			$data =  array(
					'id' => $this->id,
					'name' => $this->path,
					'ctime' => \GO\Base\Util\Date::get_timestamp($this->ctime),
					'mtime' => \GO\Base\Util\Date::get_timestamp($this->mtime),
					'extension' => $this->extension,
					'size' => $this->size,
					'user_id' => $this->user_id,
//					'type' => $this->type,
					'folder_id' => $this->folder_id,
					'type_id' => 'f:'.$this->id,
					'path' => $this->path,
					'locked' => $this->isLocked(),
					'locked_user_id' => $this->locked_user_id,
					'unlock_allowed' => $this->unlockAllowed(),
					'expire_time' => $this->expire_time > 0 ? \GO\Base\Util\Date::get_timestamp($this->expire_time,false) : '',
					'thumbs' => 0,
					'thumb_url' => $this->getThumbURL()
				);

			if(method_exists($this, "getCustomFields")) {
				$data['customFields'] = $this->getCustomFields()->toArray();
			}
			return $data;
	}

	/**
	 *
	 * @return \GO\Base\Fs\File
	 */
	private function _getOldFsFile(){

		if($this->isNew)
			return $this->fsFile;

		$filename = $this->isModified('name') ? $this->getOldAttributeValue('name') : $this->name;
		if($this->isModified('folder_id')){
			//file will be moved so we need the old folder path.
			$oldFolderId = $this->getOldAttributeValue('folder_id');
			// Ignore ACL when in trash - A user should not have direct access to the trash folder
			//, but should be able to move a file to its original location.
			$oldFolder = Folder::model()->findByPk($oldFolderId, false, $this->isTrashed());
			$oldRelPath = $oldFolder->path;
			$oldPath = \GO::config()->file_storage_path . $oldRelPath . '/' . $filename;

		}else{
			$oldPath = \GO::config()->file_storage_path . $this->folder->path.'/'.$filename;
		}
		return new \GO\Base\Fs\File($oldPath);
	}

	protected function beforeDelete() {

		// Never delete a file elsewhere on the server through a link
		if(!File::$deleteInDatabaseOnly) {
			$this->fsFile->checkFileStoragePath();
		}

		//blocked database check. We check this in the controller now.
		if($this->isLocked() && !\GO::user()->isAdmin())
			throw new \Exception(\GO::t("File is locked", "files").': '.$this->path);

		return parent::beforeDelete();
	}

	/**
	 * Check the disk and user quota
	 * @param integer $newBytes amount of bytes that are added when check succeeds
	 * @return boolean true if the check passed and the file may be added
	 */
	public static function checkQuota($newBytes) {
		$enoughQuota = true;
		$userQuota = \GO::user()->getDiskQuota();
		
		if ($userQuota) {
			$enoughQuota = \GO::user()->disk_usage + $newBytes <= $userQuota;
		}
		if ($enoughQuota && \GO::config()->quota > 0) {
			$currentQuota = (int) \GO::config()->get_setting('file_storage_usage', 0 ,0);
			$enoughQuota = $currentQuota + $newBytes <= (\GO::config()->quota * 1024);
		}
		
		return $enoughQuota;
	}

	public function checkNormalization() {
		if(!\go\core\util\StringUtil::isNormalized($this->name)) {
			\GO::debug("Normalizing file $this->id to Unicode Form C");
			
			$name = \go\core\util\StringUtil::normalize($this->name);		
			
			if($this->getFsFile()->exists()) {
				$this->getFsFile()->rename($name);
			}
			
			if(!$this->getIsNew()) {
				 go()->getDbConnection()->update('fs_files',['name' => $name], ['id' => $this->id])->execute();
			}
			$this->name = $name;
		}
	}

	public function validate() {
		// The name is appended to the folder path on disk, so it must not contain a path separator or be "..".
		if(($this->getIsNew() || $this->isModified('name')) && !\go\core\fs\FileSystemObject::isValidName((string) $this->name)) {
			$this->setValidationError('name', \GO::t("Invalid file or folder name", "files"));
		}
		return parent::validate();
	}

	protected function beforeSave() {

		// Never write, rename or move through a link to a file elsewhere on the server
		$this->fsFile->checkFileStoragePath();
		if(!$this->isNew && ($this->isModified('name') || $this->isModified('folder_id'))) {
			$this->_getOldFsFile()->checkFileStoragePath();
		}
		
		//Normalize UTF-8. ONly form D works on MacOS webdav!
		$this->checkNormalization();

		//check permissions on the filesystem
		if($this->isNew){
			
			if(is_null($this->folder->fsFolder)){
				throw new \Exception("Folder ".$this->folder->path." cannot be found on disk, please check this path manually.");
			}
			
			if(!$this->folder->fsFolder->isWritable()){
				throw new \Exception("Folder ".$this->folder->path." is read only on the filesystem. Please check the file system permissions (hint: chown -R www-data:www-data /home/groupoffice)");
			}
		}else
		{
			if($this->isModified('name') || $this->isModified('folder_id')){
				if($this->_getOldFsFile()->exists() && !$this->_getOldFsFile()->isWritable())
					throw new \Exception("File ".$this->_getOldFsFile()->path ()." is read only on the filesystem. Please check the file system permissions (hint: chown -R www-data:www-data /home/groupoffice)");
			}
		}
		
		if($this->isNew || $this->isModified('name')){
			$existingFile = $this->folder->hasFile($this->name);
			if($existingFile && $existingFile->id!=$this->id)
				throw new \Exception(sprintf(\GO::t("Filename %s already exists", "files"), $this->path));
		}

		if($this->isModified("locked_user_id")) {

			// for backwards compatibility. lock_id was added later for wopi and dav.
			// GO does not set lock_id but wopi needs it.
			if ($this->locked_user_id && !$this->lock_id) {
				$this->lock_id = uniqid($this->locked_user_id . "-");
			}

			if(!$this->locked_user_id) {
				$this->lock_id = "";
				$this->lock_expires_at = null;
			}
		}

		if(!$this->isNew){

			if($this->isModified('name')){
				//rename filesystem file.
				//throw new \Exception($this->getOldAttributeValue('name'));
				$oldFsFile = $this->_getOldFsFile();
				if($oldFsFile->exists())
					$oldFsFile->rename($this->name);

				$this->notifyUsers(
					$this->folder_id,
					FolderNotificationMessage::RENAME_FILE,
					$this->folder->path . '/' . $this->getOldAttributeValue('name'),
					$this->folder->path . '/' . $this->name
				);
			}

			if($this->isModified('folder_id')){
				if(!isset($oldFsFile))
					$oldFsFile = $this->_getOldFsFile();

				if (!$oldFsFile->move(new \GO\Base\Fs\Folder(\GO::config()->file_storage_path . dirname($this->path))))
					throw new \Exception("Could not rename folder on the filesystem");

				//get old folder objekt
                $oldFolderId = $this->getOldAttributeValue('folder_id');
				$oldFolder = Folder::model()->findByPk($oldFolderId, false, $this->isTrashed());

				$this->notifyUsers(
					array(
					    $this->getOldAttributeValue('folder_id'),
					    $this->folder_id
					),
					FolderNotificationMessage::MOVE_FILE,
					$oldFolder->path . '/' . $this->name,
					$this->path
				);
			}
		}

		if(!$this->ignoreLockChange && $this->isModified('locked_user_id')){
			$old_locked_user_id = $this->getOldAttributeValue('locked_user_id');
			// An expired lock doesn't protect the file anymore, so another user may lock it
			$oldExpiresAt = $this->isModified('lock_expires_at') ? $this->getOldAttributeValue('lock_expires_at') : $this->lock_expires_at;
			$oldLockActive = empty($oldExpiresAt) || $oldExpiresAt > time();
			if(!empty($old_locked_user_id) && $oldLockActive && $old_locked_user_id != \GO::user()->id && !\GO::user()->isAdmin())
				throw new \GO\Files\Exception\FileLocked();
		}
		
		
		$this->extension = $this->fsFile->extension();
		//make sure extension is not too long
		$this->cutAttributeLength("extension");

		if($this->fsFile->exists()) {
			// The file can be removed or become unreadable right after the check, like a temporary file during a file
			// system sync. Then the size and time are false: keep the old values.
			$size = $this->fsFile->size();
			if($size !== false) {
				$this->size = $size;
			}
			//$this->ctime = $this->fsFile->ctime();
			$mtime = $this->fsFile->mtime();
			if($mtime !== false) {
				$this->mtime = $mtime;
			}
		}

		

		return parent::beforeSave();
	}

	public bool $ignoreLockChange = false;

	protected function getPath() {
		return $this->folder ? $this->folder->path . '/' . $this->name : $this->name;
	}
	
	public function getVirtualPath() {
		return $this->folder->getVirtualPath() . '/' . $this->name;
	}

	protected function getFsFile() {
		return new \GO\Base\Fs\File(\GO::config()->file_storage_path . $this->path);
	}

	private function _addQuota(){

		if($this->isModified('size') || $this->isNew) {
			$sizeDiff = (int) $this->fsFile->size() - (int) $this->getOldAttributeValue('size');

//			GO::debug("Adding quota: $sizeDiff for ".$this->folder->quotaUser->getName());
			if($this->folder->quotaUser){
				$this->folder->quotaUser->calculatedDiskUsage($sizeDiff)->save(true); //user quota
			}
			if(GO::config()->quota>0) {
				GO::config()->save_setting("file_storage_usage", (int) GO::config()->get_setting('file_storage_usage', 0 ,0) + $sizeDiff); //system quota
			}
		}

	}
	
	private function _removeQuota(){
		if(\GO::config()->quota>0){
			\GO::debug("Removing quota: $this->size");
			\GO::config()->save_setting("file_storage_usage", (int) GO::config()->get_setting('file_storage_usage', 0 ,0) - $this->size);
		}

		if($this->folder->quotaUser){
			$this->folder->quotaUser->calculatedDiskUsage (0-$this->size)->save(true);
		}

	}
	
	public function checkPermissionLevel($level): bool
	{
		//If this folder belongs to a contact or project etc. then we only need write permission to delete it.
		if($level == \GO\Base\Model\Acl::DELETE_PERMISSION && $this->folder->acl->usedIn != 'fs_folders.acl_id') {
			$level = \GO\Base\Model\Acl::WRITE_PERMISSION;
		}
		
		return parent::checkPermissionLevel($level);
	}
	
	private function getOldFolder() {
		return Folder::model()->findByPk($this->getOldAttributeValue('folder_id'));
	}
	
	
	public function checkOldPermissionLevel($level) {
		// Moving out of trash is allowed, even if the end user has no permissions to the trash folder
		$trashFolder = Folder::model()->findByPath("trash");
		if($this->getOldAttributeValue('folder_id') === $trashFolder->id){
			return true;
		}

		//If this folder belongs to a contact or project etc. then we only need write permission to delete it.
		if($level == \GO\Base\Model\Acl::DELETE_PERMISSION && $this->getOldFolder()->acl->usedIn != 'fs_folders.acl_id') {
			$level = \GO\Base\Model\Acl::WRITE_PERMISSION;
		}
		return parent::checkOldPermissionLevel($level);
	}

	protected function afterSave($wasNew) {
		$this->_addQuota();

		if ($wasNew) {
			$this->notifyUsers(
				$this->folder_id,
				FolderNotificationMessage::ADD_FILE,
                $this->name,
				$this->folder->path
			);
		} else {
			if ($this->isModified() && !$this->isModified('name') && !$this->isModified('folder_id')) {
				$this->notifyUsers(
					$this->folder_id,
					FolderNotificationMessage::UPDATE_FILE,
					$this->path
				);
			}
		}


		//touch the timestamp so it won't sync with the filesystem
		if($this->isModified('folder_id')){

			GO::debug("touching parent");
			$this->folder->touch();

			$oldParent = \GO\Files\Model\Folder::model()->findByPk($this->getOldAttributeValue('folder_id'), false, $this->isTrashed());

			if($oldParent){
				GO::debug("touching old parent");
				$oldParent->touch();
			}
		}


		return parent::afterSave($wasNew);
	}
	
	public $customVersionPath = null;
	public function getVersionStoragePath() {
		if($this->customVersionPath!==null) {
			return $this->customVersionPath;
		}
		return 'versioning/'.$this->id;
	}

	protected function afterDelete() {

		$this->_removeQuota();

		if(!File::$deleteInDatabaseOnly)
			$this->fsFile->delete();

		$versioningFolder = new \GO\Base\Fs\Folder(\GO::config()->file_storage_path.$this->getVersionStoragePath());
		$versioningFolder->delete();

		$this->notifyUsers(
            $this->folder_id,
			FolderNotificationMessage::DELETE_FILE,
			$this->path
		);

		return parent::afterDelete();
	}

	/**
	 * The link that can be send in an e-mail as download link.
	 *
	 * Anyone who may read the file may create or extend the link. Deleting the file when the link expires requires
	 * delete permission.
	 *
	 * @return string
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	public function getEmailDownloadURL($html=true, $newExpireTime=false, $deleteWhenExpired=false) {

		if(!$this->checkPermissionLevel($deleteWhenExpired ? \GO\Base\Model\Acl::DELETE_PERMISSION : \GO\Base\Model\Acl::READ_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		if($newExpireTime && $this->expire_time < $newExpireTime){
			if($this->expire_time <= time() || empty($this->random_code)) {
				$this->random_code=\GO\Base\Util\StringHelper::randomPassword(11,'a-z,A-Z,0-9');
			}
			$this->expire_time = $newExpireTime;
			$this->delete_when_expired = $deleteWhenExpired;
			// The link fields may be changed with read permission, which is checked above
			$this->save(true);
		}

		if (!empty($this->expire_time) && !empty($this->random_code)) {
			return \GO::url('files/file/download', array('id'=>$this->id,'inline'=>'false','random_code'=>$this->random_code), false, $html, false);
		}
	}


	/**
	 * The link to download the file.
	 * This function does not check the file download expire time and the random code
	 *
	 * @return string
	 */
	public function getDownloadURL($downloadAttachment=true, $relative=false) {
		return \GO::url('files/file/download', array('id'=>$this->id, 'inline'=>$downloadAttachment?'false':'true'), $relative);
	}

	public function getBlob():Blob {
		$blob =  Blob::fromFile(new \go\core\fs\File($this->fsFile->path()), true);
		$blob->save();
		return $blob;
	}


	public function getThumbURL($urlParams=array("lw"=>480, "ph"=>270, "zc"=>0)) {

		$urlParams['filemtime']=$this->mtime;
		$urlParams['src']=$this->path;

		if($this->extension=='svg'){
			return $this->getDownloadURL(false, true);
		}else
		{
			return \GO::url('core/thumb', $urlParams);
		}
	}

	/**
	 * Move a file to another folder
	 *
	 * @param Folder $destinationFolder
	 * @param bool $appendNumberToNameIfExists
	 * @param bool $ignoreAcl
	 * @return boolean
	 * @throws AccessDenied
	 */
	/**
	 * Save the file
	 *
	 * Moving it to another folder requires create permission on that folder. The permission check of save() doesn't
	 * see this, because the level is kept from before the folder was changed.
	 *
	 * @param bool $ignoreAcl
	 * @return bool
	 * @throws AccessDenied
	 */
	public function save($ignoreAcl = false) {
		if(!$ignoreAcl && !$this->isNew && $this->isModified('folder_id')) {
			$destination = empty($this->folder_id) ? null : Folder::model()->findByPk($this->folder_id, false, true);
			if(!$destination || !$destination->checkPermissionLevel(\GO\Base\Model\Acl::CREATE_PERMISSION)) {
				throw new AccessDenied();
			}
		}

		return parent::save($ignoreAcl);
	}

	public function move(Folder $destinationFolder,bool $appendNumberToNameIfExists=false, bool $ignoreAcl = false)
	{

		$this->folder_id=$destinationFolder->id;
		if($appendNumberToNameIfExists) {
			$this->appendNumberToNameIfExists();
		}
		return $this->save($ignoreAcl);
	}

	/**
	 * Just the let someone kow the file was opened
	 */
	public function open() {
//		$this->log('open');
	}

	/**
	 * Copy a file to another folder.
	 *
	 * @param Folder $destinationFolder
	 * @param string $newFileName. Leave blank to use the same name.
	 * @return File
	 */
	public function copy($destinationFolder, $newFileName=false, $appendNumberToNameIfExists=false){

		$copy = $this->duplicate(array('folder_id'=>$destinationFolder->id), false, true);

		if($newFileName)
			$copy->name=$newFileName;

		if($appendNumberToNameIfExists)
			$copy->appendNumberToNameIfExists();

		$this->fsFile->checkFileStoragePath();
		$copy->fsFile->checkFileStoragePath();
		$this->fsFile->copy($copy->fsFile->parent(), $copy->name);

		$copy->save(true);

		return $copy;
	}

	/**
	 * Import a filesystem file into the database.
	 *
	 * @param \GO\Base\Fs\File $fsFile
	 * @return File
	 */
	public static function importFromFilesystem(\GO\Base\Fs\File $fsFile){

		$folderPath = str_replace(\GO::config()->file_storage_path,"",$fsFile->parent()->path());

		$folder = Folder::model()->findByPath($folderPath, true);
		if(($file = $folder->hasFile($fsFile->name()))) {
			return $file;
		}
		return $folder->addFile($fsFile->name());
	}

	/**
	 * Replace filesystem file with given file.
	 *
	 * @param \GO\Base\Fs\File $fsFile
	 */
	public function replace(\GO\Base\Fs\File $fsFile, $isUploadedFile=false){

		if($this->isLocked())
			throw new \GO\Files\Exception\FileLocked();

		if(!$this->hasPermissionLevel(GO\Base\Model\Acl::WRITE_PERMISSION)) {
			throw new AccessDenied();
		}
//		for safety allow replace action
		if(!$this->isNew)
			$this->log("update");

		$this->fsFile->checkFileStoragePath();

		$oldPath = $this->saveVersion();

		if(!$this->folder->fsFolder->exists()) {
			// weird thing happened with pdf editor occasionally that it failed to save and the file seems to be gone !?
			ErrorHandler::log("ERROR: " . $this->folder->fsFolder->path(). " does not exist.");
			$this->folder->fsFolder->create();
		}

		if(!$fsFile->move($this->folder->fsFolder,$this->name, $isUploadedFile) || !file_exists($this->fsFile->path())){

			ErrorHandler::log("Move of file: ".$fsFile->path()." to ".$this->folder->fsFolder->path()." failed.");

			// restore old file
			if($oldPath != $this->fsFile->path()) {
				$restore = new GO\Base\Fs\File($oldPath);
				$restore->move($this->folder->fsFolder, $this->name);
			}
			return false;
		}
		$fsFile->setDefaultPermissions();

		$this->mtime = $this->fsFile->mtime();

		// permissions already checked above
		$this->save(true);
		
		$this->fireEvent('replace', array($this, $isUploadedFile));
		
		return true;
	}

	public function putContents($data){
//		for safety allow replace actions
//		if(!File::checkQuota(strlen($data)))
//			throw new \GO\Base\Exception\InsufficientDiskSpace();

		// Check before writing. save() below checks it too but then the file on disk was already replaced.
		if(!$this->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION)) {
			throw new AccessDenied();
		}

		$this->fsFile->checkFileStoragePath();
		$this->fsFile->putContents($data);
		$old = $this->mtime;
		$this->mtime = $this->fsFile->mtime();
		$this->save();
	}

	/**
	 * Copy current file to the versioning system.
	 */
	public function saveVersion(){

		$this->version++;
		
		$this->fireEvent('saveversion', array($this));
		
		if(\GO::config()->max_file_versions > -1){
			try {
				$version = new Version();
				$version->file_id = $this->id;
				$version->size_bytes = $this->size;
				$version->save();
			} catch(\Throwable $e) {
				$this->version--;
				ErrorHandler::logException($e, "Failed to save version for file ID: ". $this->id);
				return $this->fsFile->path();
			}

			return $version->path;
		} else {
			return $this->fsFile->path();
		}
	}

	/**
	 * Find the file model by relative path.
	 *
	 * @param string $relpath Relative path from \GO::config()->file_storage_path
	 * @return File
	 */
	public function findByPath($relpath){
		$folder = Folder::model()->findByPath(dirname($relpath),false,array());
		if (!$folder) {
			return false;
		}
		return $folder->hasFile(\GO\Base\Fs\File::utf8Basename($relpath));
	}

	/**
	 * Find a file by a path that comes from the client and check that the current user may read it.
	 *
	 * A file that doesn't exist and a file the user may not read give the same exception, so it can't be used to find out
	 * which files exist.
	 *
	 * @param mixed $relpath Relative path from \GO::config()->file_storage_path
	 * @return File
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	public function findReadableByPath($relpath): File
	{
		$file = is_string($relpath) && $relpath !== '' ? $this->findByPath($relpath) : false;

		if (!$file || !$file->checkPermissionLevel(\GO\Base\Model\Acl::READ_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		return $file;
	}

	/**
	 * Check if the file is an image.
	 *
	 * @return boolean
	 */
	public function isImage(){
		return $this->fsFile->isImage();
	}



	/**
	 * Checks if a filename exists and renames it.
	 *
	 * @param	StringHelper $filepath The complete path to the file
	 * @access public
	 * @return string  New filename
	 */
	public function appendNumberToNameIfExists()
	{
		$origName = $this->fsFile->nameWithoutExtension();
		$extension = $this->fsFile->extension();
		$x=1;
		$newName=$this->name;
		while($this->folder->hasFile($newName) || $this->folder->fsFolder->createChild($newName)->exists())
		{
			$newName=$origName.' ('.$x.').'.$extension;
			$x++;
		}
		$this->name=$newName;
		return $this->name;
	}

	/**
	 *
	 * @param type $folder_id
	 * @param type $type
	 * @param type $arg1
	 * @param type $arg2
	 */
	public function notifyUsers($folder_id, $type, $arg1, $arg2 = '') {
		FolderNotification::model()->storeNotification($folder_id, $type, $arg1, $arg2);
	}



	public function findRecent($start=false,$limit=false){
		$storeParams = \GO\Base\Db\FindParams::newInstance()->ignoreAcl();

		$joinSearchCacheCriteria = \GO\Base\Db\FindCriteria::newInstance()
					->addRawCondition('`t`.`id`', '`sc`.`entityId`')
					->addCondition('entityTypeId', $this->modelTypeId(),'=','sc');

		$storeParams->join(\GO\Base\Model\SearchCacheRecord::model()->tableName(), $joinSearchCacheCriteria, 'sc', 'INNER');


		if(!go()->getAuthState()->isAdmin()) {
			$aclJoinCriteria = \GO\Base\Db\FindCriteria::newInstance()
				->addRawCondition('a.aclId', 'sc.aclId', '=', false);

			$aclWhereCriteria = \GO\Base\Db\FindCriteria::newInstance()
				->addInCondition("groupId", \GO\Base\Model\User::getGroupIds(\GO::user()->id), "a", false);

			$storeParams->join(\GO\Base\Model\AclUsersGroups::model()->tableName(), $aclJoinCriteria, 'a', 'INNER');

			$storeParams->criteria(\GO\Base\Db\FindCriteria::newInstance()
				->addModel(Folder::model())
				->mergeWith($aclWhereCriteria));
		}

		$storeParams->group(array('t.id'))->order('mtime','DESC');

		$storeParams->getCriteria()->addCondition('mtime', \GO\Base\Util\Date::date_add(\GO\Base\Util\Date::clear_time(time()),-7),'>');

		if ($start!==false)
			$storeParams->start($start);
		if ($limit!==false)
			$storeParams->limit($limit);

		return $this->find($storeParams);
	}

	public function getHandlers(){
		$handlers=array();
		$classes = \GO\Files\FilesModule::getAllFileHandlers();
		foreach($classes as $class){

			$fileHandler = new $class;
			if($fileHandler->fileIsSupported($this)){
				$handlers[]= $fileHandler;
			}
		}

		return $handlers;
	}


	public static $defaultHandlers;
	/**
	 *
	 * @return \GO\Files\Filehandler\FilehandlerInterface
	 */
	public function getDefaultHandler(){

		$ex = strtolower($this->extension);

		if(!isset(self::$defaultHandlers[$ex])){

			$classes = \GO\Files\FilesModule::getAllFileHandlers();

			$fh = FileHandler::model()->findByPk(
						array('extension'=>$ex, 'user_id'=>\GO::user()->id));

			if($fh && in_array($fh->cls, $classes)){
				self::$defaultHandlers[$ex]=new $fh->cls;
			}else{

				foreach($classes as $class){

//					$fileHandler = new $class->name;
					$fileHandler = new $class();
					if($fileHandler->isDefault($this)){
						self::$defaultHandlers[$ex]= $fileHandler;
						break;
					}
				}

				if(!isset(self::$defaultHandlers[$ex]))
					self::$defaultHandlers[$ex]=new \GO\Files\Filehandler\Download();
			}
		}

		return self::$defaultHandlers[$ex];


	}

	public function isTempFile() {
		return substr($this->path, 0, 4) == 'tmp/';
	}

	/**
	 * Returns this file as attachment
	 * 
	 * @param string $altName
	 * @return Attachment
	 */
	public function getAttachment($altName = null) {
	
		$fullPath = $this->getFsFile()->path();
		
		$attachment = Attachment::fromPath($fullPath);
		
		if($altName !== null){
			$attachment->setFilename($altName);
		}
		
		return $attachment;
	}

	/**
	 * @param GO\Base\Fs\File $outputFile
	 * @param string $format
	 * @throws NotFound
	 */
	public function convertTo(\GO\Base\Fs\File $outputFile, $format = 'pdf')
	{
		$converterModule = go()->getModule('business', 'fileconverter');
		if (!$converterModule) {
			throw new NotFound('Converter module is not available');
		}

		$service = \go\modules\business\fileconverter\Module::getAvailableService();
		$service->convert($this->fsFile, $outputFile, $format);
	}

	/**
	 * Soft delete a file by moving it to Trash
	 *
	 * @return void
	 * @throws Exception
	 */
	public function moveToTrash(): void
	{
		// Moving to the trash is deleting, so it requires delete permission
		if(!$this->checkPermissionLevel(\GO\Base\Model\Acl::DELETE_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		$trashFolder = Folder::model()->findByPath('trash');
		if ($this->folder_id == $trashFolder->id) {
			throw new Exception("File is already in trash");
		}
		$originalFolder = $this->folder;
		$originalPath = $this->fsFile->path();

		// Only create the trash record when the file was moved
		go()->getDbConnection()->beginTransaction();
		try {
			// The delete permission is checked above. Users have no permission on the trash folder itself.
			if (!$this->move($trashFolder, true, true)) {
				throw new Exception("Unable to move file to trash");
			}

			TrashedItem::model()->saveForFile($this, $originalFolder);

			go()->getDbConnection()->commit();
		} catch (\Throwable $e) {
			go()->getDbConnection()->rollBack();
			// The file may already have been moved, or renamed when its name exists in the trash
			TrashedItem::moveBackOnDisk($originalPath, [
				$trashFolder->fsFolder->path() . '/' . $this->name,
				dirname($originalPath) . '/' . $this->name
			]);
			throw $e;
		}
	}

	/**
	 * Simple check whether the file was originally in trash
	 *
	 * @return bool
	 * @throws Exception
	 */
	private function isTrashed(): bool
	{
		$trashFolder = Folder::model()->findByPath('trash');
		return $this->getOldAttributeValue("folder_id") === $trashFolder->id;
	}
}
