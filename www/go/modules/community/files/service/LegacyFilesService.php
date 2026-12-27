<?php

namespace go\modules\community\files\service;

use Exception;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\model\Acl;
use GO\Base\Db\ActiveRecord;
use go\core\jmap\Entity;
use go\core\util\DateTime;
use GO\Files\Model\File as LegacyFile;
use GO\Files\Controller\FolderController;
use GO\Files\Model\Folder as LegacyFolder;

/**
 * The files service on the models of the old files module (GO\Files)
 *
 * The models check permissions with the user of the old session (\GO::user()), which isn't set in every request, like
 * in MCP tools. This class checks the permissions itself with the user of {@see go()->getAuthState()} and runs the
 * models without their checks.
 */
class LegacyFilesService extends FilesService
{
	/**
	 * Run a function on the models without their permission checks
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	private static function withoutAcl(callable $fn): mixed
	{
		$old = \GO::setIgnoreAclPermissions();
		try {
			return $fn();
		} finally {
			\GO::setIgnoreAclPermissions($old);
		}
	}

	/**
	 * Throw Forbidden when the current user has a lower level on the folder
	 */
	private function checkLevel(LegacyFolder $folder, int $level): void
	{
		if (!$this->checkPermissions) {
			return;
		}

		$aclId = self::withoutAcl(fn() => $folder->findAclId());
		if (!$aclId || Acl::getUserPermissionLevel((int) $aclId, go()->getUserId()) < $level) {
			throw new Forbidden();
		}
	}

	private function findFolder(int $folderId, int $level): LegacyFolder
	{
		$folder = self::withoutAcl(fn() => LegacyFolder::model()->findByPk($folderId, false, true));
		if (!$folder) {
			throw new NotFound("Folder not found");
		}
		$this->checkLevel($folder, $level);

		return $folder;
	}

	private function findFile(int $fileId, int $level): LegacyFile
	{
		$file = self::withoutAcl(fn() => LegacyFile::model()->findByPk($fileId, false, true));
		if (!$file) {
			throw new NotFound("File not found");
		}
		$this->checkLevel(self::withoutAcl(fn() => $file->folder), $level);

		return $file;
	}

	private static function folderInfo(LegacyFolder $folder): FolderInfo
	{
		return new FolderInfo(
			(int) $folder->id,
			empty($folder->parent_id) ? null : (int) $folder->parent_id,
			$folder->name,
			(int) self::withoutAcl(fn() => $folder->findAclId())
		);
	}

	private static function fileInfo(LegacyFile $file): FileInfo
	{
		return new FileInfo(
			(int) $file->id,
			(int) $file->folder_id,
			$file->name,
			(int) $file->size,
			File::contentTypeOfExtension((string) $file->extension) ?? 'application/octet-stream',
			new DateTime('@' . (int) $file->mtime),
			self::activeLock($file),
			(int) $file->getAttribute('version'),
			empty($file->user_id) ? null : (int) $file->user_id,
			(bool) self::withoutAcl(fn() => $file->isTempFile())
		);
	}

	/**
	 * The lock of a file, or null when it isn't locked or the lock expired
	 */
	private static function activeLock(LegacyFile $file): ?FileLock
	{
		if (empty($file->locked_user_id) || (!empty($file->lock_expires_at) && time() >= $file->lock_expires_at)) {
			return null;
		}

		return new FileLock(
			(string) $file->lock_id,
			(int) $file->locked_user_id,
			empty($file->lock_expires_at) ? null : new DateTime('@' . (int) $file->lock_expires_at)
		);
	}

	/**
	 * Throw FileLocked when another user locked the file and the lock ID isn't the ID of that lock
	 */
	private static function checkLock(LegacyFile $file, ?string $lockId): void
	{
		$lock = self::activeLock($file);
		if ($lock && $lock->userId !== (int) go()->getUserId() && ($lockId === null || $lockId === '' || $lock->id !== $lockId)) {
			throw new FileLocked($file->name);
		}
	}

	/**
	 * Save a file after changing its lock. The service checked the lock: the model would check it with the user of the
	 * old session, and editors share their lock between users.
	 */
	private static function saveLock(LegacyFile $file): void
	{
		$file->ignoreLockChange = true;
		try {
			if (!self::withoutAcl(fn() => $file->save(true))) {
				throw new Exception("Could not save the lock of file " . $file->id);
			}
		} finally {
			$file->ignoreLockChange = false;
		}
	}

	/**
	 * The path of a file on disk, for reading. Throws Forbidden when it's outside the file storage, like through a
	 * symbolic link in one of its folders.
	 */
	private static function readablePath(LegacyFile $file): string
	{
		return self::withoutAcl(function() use ($file) {
			try {
				$file->fsFile->checkFileStoragePath();
			} catch (\GO\Base\Exception\AccessDenied) {
				throw new Forbidden("The file is outside the file storage");
			}
			return $file->fsFile->path();
		});
	}

	/**
	 * Store a new folder ID of an entity in its row, without saving the entity. The entity logs a change, so clients
	 * get the new filesFolderId.
	 */
	private static function storeFolderId(Entity $entity, ?int $oldFolderId): void
	{
		$folderId = $entity->filesFolderId ?? null;
		// A new entity that isn't inserted yet stores the ID when it's saved. While it's saved, isNew() is still true.
		if ($oldFolderId == $folderId || in_array(null, $entity->primaryKeyValues(), true)) {
			return;
		}

		$column = $entity->getMapping()->getColumn('filesFolderId');
		go()->getDbConnection()
			->update($column->table->getName(), ['filesFolderId' => $folderId], $entity->primaryKeyValues())
			->execute();

		$entity->change(true);
	}

	/**
	 * Throw Forbidden when the current user has a lower level on a model of the old framework
	 */
	private function checkModelLevel(ActiveRecord $model, int $level): void
	{
		if (!$this->checkPermissions) {
			return;
		}

		$aclId = self::withoutAcl(fn() => $model->findAclId());
		if (!$aclId || Acl::getUserPermissionLevel((int) $aclId, go()->getUserId()) < $level) {
			throw new Forbidden();
		}
	}

	private function modelFolder(ActiveRecord $model, bool $create): ?FolderInfo
	{
		if (!$model->hasFiles()) {
			throw new \InvalidArgumentException(get_class($model) . " has no files");
		}

		$this->checkModelLevel($model, Acl::LEVEL_READ);

		$folderId = (int) $model->getAttribute('files_folder_id');
		$exists = $folderId > 0 && self::withoutAcl(fn() => LegacyFolder::model()->findByPk($folderId, false, true));
		if (!$exists) {
			if (!$create) {
				return null;
			}
			$this->checkModelLevel($model, Acl::LEVEL_WRITE);
		}

		$folderId = self::withoutAcl(fn() => (new FolderController())->checkModelFolder($model, true, true));

		return self::folderInfo(self::withoutAcl(fn() => LegacyFolder::model()->findByPk($folderId, false, true)));
	}

	public function entityFolder(Entity|ActiveRecord $entity, bool $create = true): ?FolderInfo
	{
		if ($entity instanceof ActiveRecord) {
			return $this->modelFolder($entity, $create);
		}

		if ($this->checkPermissions && !$entity->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new Forbidden();
		}

		$oldFolderId = $entity->filesFolderId ?? null;
		$exists = !empty($oldFolderId) && self::withoutAcl(fn() => LegacyFolder::model()->findByPk($oldFolderId, false, true));
		if (!$exists) {
			if (!$create) {
				return null;
			}
			if ($this->checkPermissions && !$entity->hasPermissionLevel(Acl::LEVEL_WRITE)) {
				throw new Forbidden();
			}
		}

		$folder = self::withoutAcl(fn() => LegacyFolder::model()->findForEntity($entity, false));
		self::storeFolderId($entity, $oldFolderId);

		return self::folderInfo($folder);
	}

	public function checkEntityFolder(Entity|ActiveRecord $entity, bool $repair = false): void
	{
		if ($entity instanceof ActiveRecord) {
			// Sets files_folder_id, which is saved with the model
			self::withoutAcl(fn() => (new FolderController())->checkModelFolder($entity));
			return;
		}

		if (empty($entity->filesFolderId)) {
			// Pick up a folder at the entity's path, like after a restore of the database without the folder IDs
			if ($repair && go()->getDataFolder()->getFolder($entity->buildFilesPath())->exists()) {
				$folder = self::withoutAcl(fn() => LegacyFolder::model()->findForEntity($entity, false));
				self::storeFolderId($entity, null);
				self::withoutAcl(fn() => $folder->syncFilesystem());
			}
			return;
		}

		$oldFolderId = $entity->filesFolderId;
		$folder = self::withoutAcl(fn() => LegacyFolder::model()->findForEntity($entity, false));
		self::storeFolderId($entity, $oldFolderId);
		self::withoutAcl(fn() => $folder->syncFilesystem());
	}

	public function deleteFolders(array $folderIds): void
	{
		// An ID of 0 or null must never get here: a root folder with ID 0 once wiped all data
		$folderIds = array_values(array_filter($folderIds, fn($id) => !empty($id)));
		if (empty($folderIds)) {
			return;
		}

		self::withoutAcl(function() use ($folderIds) {
			foreach (LegacyFolder::model()->findByAttribute('id', $folderIds) as $folder) {
				if (!$folder->delete(true)) {
					throw new Exception("Could not delete folder " . $folder->id);
				}
			}
		});
	}

	public function getFile(int $fileId): FileInfo
	{
		return self::fileInfo($this->findFile($fileId, Acl::LEVEL_READ));
	}

	public function getFolder(int $folderId): FolderInfo
	{
		return self::folderInfo($this->findFolder($folderId, Acl::LEVEL_READ));
	}

	public function findFileByPath(string $path): FileInfo
	{
		$file = $path === '' ? false : self::withoutAcl(fn() => LegacyFile::model()->findByPath($path));
		if (!$file) {
			throw new NotFound("File not found");
		}
		$this->checkLevel(self::withoutAcl(fn() => $file->folder), Acl::LEVEL_READ);

		return self::fileInfo($file);
	}

	public function path(int $fileId): string
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);

		return self::withoutAcl(fn() => $file->path);
	}

	public function listFiles(int $folderId): array
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);

		return self::withoutAcl(function() use ($folder) {
			$findParams = \GO\Base\Db\FindParams::newInstance()->order('name');
			return array_map(fn(LegacyFile $f) => self::fileInfo($f), LegacyFile::model()->findByAttribute('folder_id', $folder->id, $findParams)->fetchAll());
		});
	}

	public function blob(int $fileId): Blob
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$path = self::readablePath($file);

		$blob = self::findPrehashedBlob((int) $file->id, $path);
		if (!$blob) {
			// A copy in the blob store. A hard link would change with the file when a tool outside GroupOffice writes
			// into it.
			$blob = Blob::fromFile(new File($path));
			$blob->name = $file->name;
			if (!$blob->save()) {
				throw new Exception("Could not save the blob of file " . $file->id);
			}
		}

		// Saving grants the blob already, but not a pre-hashed one
		if ($this->checkPermissions) {
			$blob->grantCurrentUser();
		}

		return $blob;
	}

	/**
	 * The blob that the pre-hashing job made of a file, when the file didn't change since
	 *
	 * The file is the same when its inode and ctime still match, see {@see \GO\Files\Fs\Prehasher}.
	 */
	private static function findPrehashedBlob(int $fileId, string $path): ?Blob
	{
		$row = go()->getDbConnection()
			->select('blobId, inode, ctime')
			->from('fs_file_blob')
			->where(['fileId' => $fileId])
			->andWhere('blobId', '!=', null)
			->single();
		if (!$row) {
			return null;
		}

		clearstatcache(true, $path);
		$stat = @stat($path);
		if ($stat === false || (int) $stat['ino'] !== (int) $row['inode'] || (int) $stat['ctime'] !== (int) $row['ctime']) {
			return null;
		}

		return Blob::findById($row['blobId']);
	}

	public function add(int $folderId, Blob|string|File $content, string $name, OnExists $onExists = OnExists::Rename): FileInfo
	{
		if (!\go\core\fs\FileSystemObject::isValidName($name)) {
			throw new \InvalidArgumentException("Invalid file name");
		}

		$folder = $this->findFolder($folderId, Acl::LEVEL_CREATE);

		$existing = $onExists === OnExists::Rename ? false : self::withoutAcl(fn() => $folder->hasFile($name));
		if ($existing && $onExists === OnExists::Fail) {
			throw new FileExists($name);
		}

		if ($existing) {
			$this->checkLevel($folder, Acl::LEVEL_WRITE);
			return $this->replaceFile($existing, $content, null);
		}

		$tmp = self::tempCopy($content);
		$tmpPath = $tmp->path();
		try {
			if ($this->checkPermissions && !$this->checkQuota(filesize($tmpPath))) {
				throw new QuotaExceeded();
			}
			$file = self::withoutAcl(function() use ($folder, $tmp, $name) {
				if (!$tmp->move($folder->fsFolder, $name, false, true)) {
					throw new Exception("Could not move " . $name . " to folder " . $folder->id);
				}
				$tmp->setDefaultPermissions();
				return $folder->addFile($tmp->name(), true);
			});
		} finally {
			if (is_file($tmpPath)) {
				unlink($tmpPath);
			}
		}

		return self::fileInfo($file);
	}

	/**
	 * A temporary file with a copy of the content
	 */
	private static function tempCopy(Blob|string|File $content): \GO\Base\Fs\File
	{
		$tmp = \GO\Base\Fs\File::tempFile();
		if (is_string($content)) {
			$tmp->putContents($content);
		} else {
			$source = $content instanceof Blob ? $content->getFile() : $content;
			if (!copy($source->getPath(), $tmp->path())) {
				$tmp->delete();
				throw new Exception("Could not copy the content of " . $source->getName());
			}
		}

		return $tmp;
	}

	private function replaceFile(LegacyFile $file, Blob|string|File $content, ?string $lockId): FileInfo
	{
		self::checkLock($file, $lockId);

		$tmp = self::tempCopy($content);
		// replace() moves the file and changes the path of $tmp to its new place
		$tmpPath = $tmp->path();
		try {
			self::withoutAcl(function() use ($file, $tmp) {
				// The lock is checked above with the user of this service. The model checks it with the user of the old
				// session, which may be another user or none.
				$lock = [
					'locked_user_id' => $file->locked_user_id,
					'lock_id' => $file->lock_id,
					'lock_expires_at' => $file->lock_expires_at
				];
				$file->locked_user_id = 0;
				$file->ignoreLockChange = true;
				try {
					if (!$file->replace($tmp)) {
						throw new Exception("Could not replace file " . $file->id);
					}
				} finally {
					$file->ignoreLockChange = false;
					if ($lock['locked_user_id']) {
						// replace() saved the file without the lock
						go()->getDbConnection()->update('fs_files', $lock, ['id' => $file->id])->execute();
						foreach ($lock as $name => $value) {
							$file->setAttribute($name, $value);
						}
					}
				}
			});
		} finally {
			if (is_file($tmpPath)) {
				unlink($tmpPath);
			}
		}

		return self::fileInfo($file);
	}

	public function replace(int $fileId, Blob|string|File $content, ?string $lockId = null): FileInfo
	{
		return $this->replaceFile($this->findFile($fileId, Acl::LEVEL_WRITE), $content, $lockId);
	}

	public function permissionLevel(int $fileId): int
	{
		$file = self::withoutAcl(fn() => LegacyFile::model()->findByPk($fileId, false, true));
		if (!$file) {
			throw new NotFound("File not found");
		}

		return $this->folderPermissionLevel((int) $file->folder_id);
	}

	public function folderPermissionLevel(int $folderId): int
	{
		$folder = self::withoutAcl(fn() => LegacyFolder::model()->findByPk($folderId, false, true));
		if (!$folder) {
			throw new NotFound("Folder not found");
		}
		if (!$this->checkPermissions) {
			return Acl::LEVEL_MANAGE;
		}

		$aclId = self::withoutAcl(fn() => $folder->findAclId());

		return $aclId ? (int) Acl::getUserPermissionLevel((int) $aclId, go()->getUserId()) : 0;
	}

	public function findFileInFolder(int $folderId, string $name): ?FileInfo
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);
		$file = $name === '' ? false : self::withoutAcl(fn() => $folder->hasFile($name));

		return $file ? self::fileInfo($file) : null;
	}

	public function output(int $fileId): void
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$path = self::readablePath($file);

		$handle = fopen($path, 'rb');
		if ($handle === false) {
			throw new Exception("Could not read file " . $file->id);
		}
		try {
			fpassthru($handle);
		} finally {
			fclose($handle);
		}

		if (\go\core\model\Module::isInstalled('community', 'history')) {
			\go\modules\community\history\Module::logActiveRecord($file, 'download');
		}
	}

	public function lock(int $fileId, string $lockId, ?string $oldLockId = null, ?int $userId = null): FileInfo
	{
		if ($lockId === '' || strlen($lockId) > 192) {
			throw new \InvalidArgumentException("Invalid lock ID");
		}
		$userId ??= (int) go()->getUserId();
		if (!$userId) {
			throw new \LogicException("A lock needs a user");
		}

		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$lock = self::activeLock($file);
		$isOwnUserLock = $lock && $lock->isUserLock() && $lock->userId === (int) go()->getUserId();
		if ($lock && $lock->id !== $lockId && $lock->id !== $oldLockId && !$isOwnUserLock) {
			throw new FileLocked($file->name);
		}

		if ($lock && $lock->isUserLock()) {
			// The lock that a user set stays theirs and without expiry time
			$file->lock_id = $lockId;
		} else {
			$file->lock_id = $lockId;
			$file->locked_user_id = $userId;
			$file->lock_expires_at = time() + FileLock::LENGTH;
		}
		self::saveLock($file);

		return self::fileInfo($file);
	}

	public function unlock(int $fileId, string $lockId): FileInfo
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$lock = self::activeLock($file);
		if (!$lock) {
			return self::fileInfo($file);
		}
		if ($lock->id !== $lockId) {
			throw new FileLocked($file->name);
		}

		if ($lock->isUserLock()) {
			// Keep the lock that the user set, but not with the lock ID of the editor
			$file->lock_id = uniqid($lock->userId . '-');
		} else {
			// Saving clears the lock ID and expiry time too
			$file->locked_user_id = 0;
		}
		self::saveLock($file);

		return self::fileInfo($file);
	}

	public function rename(int $fileId, string $name, ?string $lockId = null): FileInfo
	{
		if (!\go\core\fs\FileSystemObject::isValidName($name)) {
			throw new \InvalidArgumentException("Invalid file name");
		}

		$file = $this->findFile($fileId, Acl::LEVEL_WRITE);
		self::checkLock($file, $lockId);
		if ($file->name === $name) {
			return self::fileInfo($file);
		}

		$existing = self::withoutAcl(fn() => $file->folder->hasFile($name));
		if ($existing && $existing->id != $file->id) {
			throw new FileExists($name);
		}

		$file->name = $name;
		$file->ignoreLockChange = true;
		try {
			if (!self::withoutAcl(fn() => $file->save(true))) {
				throw new Exception("Could not rename file " . $file->id);
			}
		} finally {
			$file->ignoreLockChange = false;
		}

		return self::fileInfo($file);
	}

	public function delete(int $fileId, ?string $lockId = null): void
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		// In the folder of a contact, project and such, write permission is enough, as in the old module
		$aclId = (int) self::withoutAcl(fn() => $file->folder->findAclId());
		$usedIn = $aclId ? go()->getDbConnection()->selectSingleValue('usedIn')->from('core_acl')->where('id', '=', $aclId)->single() : null;
		$isEntityFolder = $usedIn !== null && $usedIn !== 'fs_folders.acl_id';
		$this->checkLevel(self::withoutAcl(fn() => $file->folder), $isEntityFolder ? Acl::LEVEL_WRITE : Acl::LEVEL_DELETE);
		self::checkLock($file, $lockId);

		self::withoutAcl(fn() => $file->moveToTrash());
	}

	public function findFolderByPath(string $path): FolderInfo
	{
		$folder = $path === '' ? false : self::withoutAcl(fn() => LegacyFolder::model()->findByPath($path));
		if (!$folder) {
			throw new NotFound("Folder not found");
		}
		$this->checkLevel($folder, Acl::LEVEL_READ);

		return self::folderInfo($folder);
	}

	public function folderPath(int $folderId): string
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);

		return (string) self::withoutAcl(fn() => $folder->path);
	}

	public function ensureFolder(string $path, ?int $aclId = null): FolderInfo
	{
		$parts = explode('/', trim($path, '/'));
		foreach ($parts as $part) {
			if (!\go\core\fs\FileSystemObject::isValidName($part) || $part === '.' || $part === '..') {
				throw new \InvalidArgumentException("Invalid path");
			}
		}
		$path = implode('/', $parts);
		if ($aclId !== null && $this->checkPermissions) {
			throw new \LogicException("Only the system may give a folder an ACL");
		}

		$folder = self::withoutAcl(fn() => LegacyFolder::model()->findByPath($path));
		if (!$folder) {
			if ($this->checkPermissions) {
				$parent = self::withoutAcl(fn() => LegacyFolder::model()->findByPath($path, false, [], true));
				if (!$parent) {
					throw new Forbidden();
				}
				$this->checkLevel($parent, Acl::LEVEL_CREATE);
			}
			$folder = self::withoutAcl(fn() => LegacyFolder::model()->findByPath($path, true));
		} else {
			$this->checkLevel($folder, Acl::LEVEL_READ);
		}

		if ($aclId !== null && $folder->acl_id != $aclId) {
			$folder->acl_id = $aclId;
			self::withoutAcl(fn() => $folder->save(true));
		}

		return self::folderInfo($folder);
	}

	public function isEmpty(int $folderId): bool
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);
		return !self::withoutAcl(fn() => $folder->hasFileChildren() || $folder->hasFolderChildren());
	}

	public function syncFolder(int $folderId): void
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);
		self::withoutAcl(fn() => $folder->syncFilesystem());
	}

	public function contents(int $fileId): string
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$contents = file_get_contents(self::readablePath($file));
		if ($contents === false) {
			throw new Exception("Could not read file " . $file->id);
		}

		return $contents;
	}

	public function moveContents(int $fromFolderId, int $toFolderId): void
	{
		$from = $this->findFolder($fromFolderId, Acl::LEVEL_DELETE);
		$to = $this->findFolder($toFolderId, Acl::LEVEL_CREATE);

		if ($this->checkPermissions) {
			// The model moves subfolders without a check, and a subfolder can have permissions of its own
			foreach (self::withoutAcl(fn() => $from->folders()->fetchAll()) as $subfolder) {
				if (!$subfolder->checkPermissionLevel(\GO\Base\Model\Acl::DELETE_PERMISSION)) {
					throw new Forbidden("You don't have permission to move folder '" . $subfolder->name . "'");
				}
			}
		}

		self::withoutAcl(fn() => $to->moveContentsFrom($from));
	}

	public function copyContents(int $fromFolderId, int $toFolderId): void
	{
		$from = $this->findFolder($fromFolderId, Acl::LEVEL_READ);
		$to = $this->findFolder($toFolderId, Acl::LEVEL_CREATE);

		if ($this->checkPermissions) {
			// With the permissions of the user: a subfolder can have permissions of its own, and the model only takes
			// the subfolders that the user may read. Without them it would copy everything.
			$to->copyContentsFrom($from, true);
			return;
		}

		self::withoutAcl(fn() => $to->copyContentsFrom($from, true));
	}

	public function usage(int $userId): int
	{
		$files = (new \go\core\db\Query())
			->selectSingleValue('COALESCE(SUM(f.size), 0)')
			->from('fs_files', 'f')
			->join('fs_folders', 'd', 'd.id = f.folder_id')
			->where(['d.quota_user_id' => $userId])
			->single();

		$versions = (new \go\core\db\Query())
			->selectSingleValue('COALESCE(SUM(v.size_bytes), 0)')
			->from('fs_versions', 'v')
			->join('fs_files', 'f', 'f.id = v.file_id')
			->join('fs_folders', 'd', 'd.id = f.folder_id')
			->where(['d.quota_user_id' => $userId])
			->single();

		return (int) $files + (int) $versions;
	}

	public function checkQuota(int $bytes): bool
	{
		$user = go()->getAuthState()?->getUser(['disk_quota', 'disk_usage']);
		if ($user && !empty($user->disk_quota) && $user->disk_usage + $bytes > $user->disk_quota * 1024 * 1024) {
			return false;
		}

		$quota = (int) go()->getConfig()['quota'];
		if ($quota > 0) {
			$usage = (int) go()->getSettings()->fileStorageUsage;
			return $usage + $bytes <= $quota * 1024;
		}

		return true;
	}

	public function moveHomeFolder(string $oldHomeDir, string $newHomeDir): void
	{
		self::withoutAcl(function() use ($oldHomeDir, $newHomeDir) {
			$folder = LegacyFolder::model()->findByPath($oldHomeDir);
			if (!$folder) {
				return;
			}

			$parent = dirname($newHomeDir);
			if (empty($parent) || $parent === '.') {
				throw new \InvalidArgumentException("Invalid home directory. It must be in a parent directory like users/username");
			}

			$dest = LegacyFolder::model()->findByPath($parent, true);

			$folder->setAttribute('name', basename($newHomeDir));
			$folder->parent_id = $dest->id;
			$folder->systemSave = true;

			if (!$folder->save(true)) {
				throw new Exception("Failed to move home dir from " . $oldHomeDir . " to " . $newHomeDir);
			}
		});
	}
}
