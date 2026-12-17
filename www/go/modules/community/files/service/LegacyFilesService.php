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
		$locked = !empty($file->locked_user_id) && (empty($file->lock_expires_at) || time() < $file->lock_expires_at);

		return new FileInfo(
			(int) $file->id,
			(int) $file->folder_id,
			$file->name,
			(int) $file->size,
			File::contentTypeOfExtension((string) $file->extension) ?? 'application/octet-stream',
			new DateTime('@' . (int) $file->mtime),
			$locked ? (int) $file->locked_user_id : null
		);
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
		$path = self::withoutAcl(fn() => $file->fsFile->path());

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

		$tmp = \GO\Base\Fs\File::tempFile();
		$tmpPath = $tmp->path();
		try {
			if (is_string($content)) {
				$tmp->putContents($content);
			} else {
				$source = $content instanceof Blob ? $content->getFile() : $content;
				if (!copy($source->getPath(), $tmpPath)) {
					throw new Exception("Could not copy the content of " . $name);
				}
			}

			if ($existing) {
				$this->checkLevel($folder, Acl::LEVEL_WRITE);
				$file = self::withoutAcl(function() use ($existing, $tmp) {
					if (!$existing->replace($tmp)) {
						throw new Exception("Could not replace file " . $existing->id);
					}
					return $existing;
				});
			} else {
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
			}
		} finally {
			if (is_file($tmpPath)) {
				unlink($tmpPath);
			}
		}

		return self::fileInfo($file);
	}

	public function moveContents(int $fromFolderId, int $toFolderId): void
	{
		$from = $this->findFolder($fromFolderId, Acl::LEVEL_DELETE);
		$to = $this->findFolder($toFolderId, Acl::LEVEL_CREATE);

		self::withoutAcl(fn() => $to->moveContentsFrom($from));
	}

	public function copyContents(int $fromFolderId, int $toFolderId): void
	{
		$from = $this->findFolder($fromFolderId, Acl::LEVEL_READ);
		$to = $this->findFolder($toFolderId, Acl::LEVEL_CREATE);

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
