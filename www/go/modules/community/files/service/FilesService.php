<?php

namespace go\modules\community\files\service;

use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use GO\Base\Db\ActiveRecord;
use go\core\jmap\Entity;
use go\core\util\DateTime;

/**
 * Files and folders for other modules
 *
 * Other modules use this service instead of the models of the old files module (GO\Files), so the new files module can
 * replace the old one without changing them again. It works with IDs, blobs and value objects, never with paths on
 * disk: code that needs a file on disk, like for an external tool, writes the blob to a temporary file.
 *
 * {@see get()} acts as the current user and checks the permissions on folders and files. {@see system()} checks
 * nothing, for code of the server itself, like creating the folder of an entity that is being saved. Never use it for
 * an ID that the client sent without checking the permission first.
 *
 * Methods throw {@see NotFound} for a missing folder or file and {@see Forbidden} when the user lacks the permission.
 */
abstract class FilesService
{
	/**
	 * @param bool $checkPermissions False for {@see system()}
	 */
	protected function __construct(protected readonly bool $checkPermissions)
	{
	}

	/**
	 * The implementation that get() and system() return: the new files module. The old module's implementation is left
	 * for the migration and its tests.
	 *
	 * @var class-string<FilesService>
	 */
	private static string $implementation = FileNodeFilesService::class;

	/**
	 * Use another implementation, for tests only. Never switch on an installation with data: a filesFolderId of one
	 * implementation means nothing to the other.
	 *
	 * @internal
	 * @param class-string<FilesService>|null $class Null for the default
	 */
	public static function useImplementation(?string $class): void
	{
		if ($class !== null && !is_a($class, self::class, true)) {
			throw new \InvalidArgumentException($class . " is no files service");
		}
		self::$implementation = $class ?? FileNodeFilesService::class;
	}

	/**
	 * The service as the current user
	 */
	public static function get(): FilesService
	{
		return new (self::$implementation)(true);
	}

	/**
	 * The service without permission checks, for code of the server itself
	 */
	public static function system(): FilesService
	{
		return new (self::$implementation)(false);
	}

	/**
	 * Run a function on the models without their permission checks
	 *
	 * @template T
	 * @param callable(): T $fn
	 * @return T
	 */
	protected static function withoutAcl(callable $fn): mixed
	{
		$old = \GO::setIgnoreAclPermissions();
		try {
			return $fn();
		} finally {
			\GO::setIgnoreAclPermissions($old);
		}
	}

	/**
	 * Throw Forbidden when the current user has a lower level on a model of the old framework
	 */
	protected function checkModelLevel(ActiveRecord $model, int $level): void
	{
		if (!$this->checkPermissions) {
			return;
		}

		$aclId = self::withoutAcl(fn() => $model->findAclId());
		if (!$aclId || Acl::getUserPermissionLevel((int) $aclId, go()->getUserId()) < $level) {
			throw new Forbidden();
		}
	}

	/**
	 * Store a new folder ID of an entity in its row, without saving the entity. The entity logs a change, so clients
	 * get the new filesFolderId.
	 */
	protected static function storeFolderId(Entity $entity, ?int $oldFolderId): void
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
	 * Check if the files module is installed, so the service can be used
	 */
	public static function isAvailable(): bool
	{
		return \go\core\model\Module::isInstalled('legacy', 'files');
	}

	/**
	 * Get the folder of an entity, and create it when it doesn't exist
	 *
	 * The folder ID is stored in the entity's filesFolderId, also in the database, without saving the entity. A model
	 * of the old framework is saved with its new files_folder_id. As the current user, reading the folder needs read
	 * permission on the entity and creating it write permission.
	 *
	 * @param Entity|ActiveRecord $entity An entity with filesFolderId, or a model with files
	 * @param bool $create False to return null instead of creating a missing folder
	 * @return FolderInfo|null Null when the folder doesn't exist and $create is false
	 */
	abstract public function entityFolder(Entity|ActiveRecord $entity, bool $create = true): ?FolderInfo;

	/**
	 * Move the folder of an entity when the properties that make up its path changed, see
	 * {@see \go\core\jmap\Entity::filesPathProperties()}
	 *
	 * In a database check ($repair), an entity without a folder also gets the folder that exists at its path.
	 *
	 * A model of the old framework is checked while it's saved: its files_folder_id is set, also when it gets a new
	 * folder, and saved with the model. Models that should always have a folder get one.
	 *
	 * @param Entity|ActiveRecord $entity
	 * @param bool $repair True in a database check
	 */
	abstract public function checkEntityFolder(Entity|ActiveRecord $entity, bool $repair = false): void;

	/**
	 * Delete folders with everything in them, like the folders of deleted entities. No permission checks.
	 *
	 * @param int[] $folderIds
	 */
	abstract public function deleteFolders(array $folderIds): void;

	/**
	 * Get a file
	 *
	 * @param int $fileId
	 * @return FileInfo
	 */
	abstract public function getFile(int $fileId): FileInfo;

	/**
	 * Get a folder
	 *
	 * @param int $folderId
	 * @return FolderInfo
	 */
	abstract public function getFolder(int $folderId): FolderInfo;

	/**
	 * Find a file by its path in the files module, like "users/john/report.pdf"
	 *
	 * This is a path in the tree of folders, not on disk. As the current user, the user must be able to read the file.
	 *
	 * @param string $path
	 * @return FileInfo
	 */
	abstract public function findFileByPath(string $path): FileInfo;

	/**
	 * The path of a file in the files module, as findFileByPath() takes it
	 *
	 * @param int $fileId
	 * @return string
	 */
	abstract public function path(int $fileId): string;

	/**
	 * Find a folder by its path in the files module, like "addressbook/Customers"
	 *
	 * As the current user, the user must be able to read the folder.
	 *
	 * @param string $path
	 * @return FolderInfo
	 */
	abstract public function findFolderByPath(string $path): FolderInfo;

	/**
	 * The path of a folder in the files module, as findFolderByPath() takes it
	 *
	 * @param int $folderId
	 * @return string
	 */
	abstract public function folderPath(int $folderId): string;

	/**
	 * Get a folder by its path and create the missing folders of the path, like the root folder of a module
	 *
	 * As the current user, creating needs create permission on the deepest folder of the path that exists. Only
	 * system() may give the folder an ACL.
	 *
	 * @param string $path Like "billing/product_images"
	 * @param int|null $aclId The ACL that the folder must have
	 * @return FolderInfo
	 */
	abstract public function ensureFolder(string $path, ?int $aclId = null): FolderInfo;

	/**
	 * Whether a folder has no files and no subfolders, like a template folder that has nothing to copy
	 *
	 * As the current user, the user must be able to read the folder.
	 *
	 * @param int $folderId
	 * @return bool
	 */
	abstract public function isEmpty(int $folderId): bool;

	/**
	 * Pick up the files and folders that were put in a folder on disk, outside GroupOffice, like icons that a module
	 * installs. The new files module keeps no files on disk: there this does nothing.
	 *
	 * As the current user, the user must be able to read the folder.
	 *
	 * @param int $folderId
	 */
	abstract public function syncFolder(int $folderId): void;

	/**
	 * The content of a file, for small files that a module reads, like a vCard
	 *
	 * Use blob() for files that are sent or downloaded.
	 *
	 * @param int $fileId
	 * @return string
	 */
	abstract public function contents(int $fileId): string;

	/**
	 * A link that gives anyone who has it the file without logging in, for example for in an e-mail. It publishes the
	 * file, so it needs write permission.
	 *
	 * @param int $fileId
	 * @param DateTime $expiresAt When the link stops working
	 * @return string The URL
	 */
	abstract public function shareUrl(int $fileId, DateTime $expiresAt): string;

	/**
	 * The files in a folder, without the subfolders, sorted by name
	 *
	 * @param int $folderId
	 * @return FileInfo[]
	 */
	abstract public function listFiles(int $folderId): array;

	/**
	 * The content of a file as a blob. As the current user, the user may read the blob from then on.
	 *
	 * @param int $fileId
	 * @return Blob
	 */
	abstract public function blob(int $fileId): Blob;

	/**
	 * Add a file to a folder
	 *
	 * The content is copied: a blob, string or file given stays as it is. As the current user, this needs create
	 * permission on the folder (write permission to replace a file) and enough disk space.
	 *
	 * @param int $folderId
	 * @param Blob|string|File $content
	 * @param string $name The file name
	 * @param OnExists $onExists What to do when the folder has a file with this name
	 * @return FileInfo
	 * @throws QuotaExceeded
	 * @throws FileExists With {@see OnExists::Fail}
	 */
	abstract public function add(int $folderId, Blob|string|File $content, string $name, OnExists $onExists = OnExists::Rename): FileInfo;

	/**
	 * Replace the content of a file. The old content is kept as a version.
	 *
	 * As the current user, this needs write permission on the folder of the file.
	 *
	 * @param int $fileId
	 * @param Blob|string|File $content The new content, which is copied
	 * @param string|null $lockId The ID of the lock of an editor, which everyone who edits the document together holds
	 * @return FileInfo
	 * @throws FileLocked When another user has locked the file, with another lock ID
	 */
	abstract public function replace(int $fileId, Blob|string|File $content, ?string $lockId = null): FileInfo;

	/**
	 * The permission level of the current user on a file, see {@see \go\core\model\Acl}. 0 when the user has no access.
	 * system() has every permission.
	 *
	 * @param int $fileId
	 * @return int
	 */
	abstract public function permissionLevel(int $fileId): int;

	/**
	 * The permission level of the current user on a folder, see {@see permissionLevel()}
	 *
	 * @param int $folderId
	 * @return int
	 */
	abstract public function folderPermissionLevel(int $folderId): int;

	/**
	 * Find a file by its name in a folder
	 *
	 * As the current user, the user must be able to read the folder.
	 *
	 * @param int $folderId
	 * @param string $name
	 * @return FileInfo|null Null when the folder has no file with this name
	 */
	abstract public function findFileInFolder(int $folderId, string $name): ?FileInfo;

	/**
	 * Send the content of a file to the output, for a download. The download is logged in the history.
	 *
	 * Send the headers first. As the current user, the user must be able to read the file.
	 *
	 * @param int $fileId
	 * @throws Forbidden When the file isn't inside the file storage, like through a symbolic link
	 */
	abstract public function output(int $fileId): void;

	/**
	 * Lock a file for an editor, or refresh the lock of the editor, for {@see FileLock::LENGTH} seconds
	 *
	 * Everyone who edits the document together shares the lock: whoever presents its ID holds it. A lock that the current
	 * user set with "Lock" in the menu stays without expiry time and gets the lock ID. As the current user, the user must
	 * be able to read the file. The editor checks whether the user may edit.
	 *
	 * @param int $fileId
	 * @param string $lockId The ID of the lock of the editor
	 * @param string|null $oldLockId A lock with this ID is replaced, like the WOPI "UnlockAndRelock"
	 * @param int|null $userId The user who uses the lock, the current user by default
	 * @return FileInfo
	 * @throws FileLocked When the file has a lock with another ID
	 */
	abstract public function lock(int $fileId, string $lockId, ?string $oldLockId = null, ?int $userId = null): FileInfo;

	/**
	 * Remove the lock of an editor
	 *
	 * A lock that a user set with "Lock" in the menu stays, without the lock ID of the editor. Nothing happens when the
	 * file isn't locked.
	 *
	 * @param int $fileId
	 * @param string $lockId The ID of the lock of the editor
	 * @return FileInfo
	 * @throws FileLocked When the file has a lock with another ID
	 */
	abstract public function unlock(int $fileId, string $lockId): FileInfo;

	/**
	 * Rename a file
	 *
	 * As the current user, this needs write permission on the folder of the file.
	 *
	 * @param int $fileId
	 * @param string $name
	 * @param string|null $lockId The ID of the lock of an editor, see {@see replace()}
	 * @return FileInfo
	 * @throws FileExists When the folder has a file with this name
	 * @throws FileLocked When another user has locked the file, with another lock ID
	 */
	abstract public function rename(int $fileId, string $name, ?string $lockId = null): FileInfo;

	/**
	 * Delete a file: it's moved to the trash
	 *
	 * As the current user, this needs delete permission on the folder of the file.
	 *
	 * @param int $fileId
	 * @param string|null $lockId The ID of the lock of an editor, see {@see replace()}
	 * @throws FileLocked When another user has locked the file, with another lock ID
	 */
	abstract public function delete(int $fileId, ?string $lockId = null): void;

	/**
	 * Move the files and folders of one folder into another, like when entities are merged
	 *
	 * Folders and files with a name that exists in the destination get a number, like "name (1)". As the current user,
	 * this needs delete permission on the source and create permission on the destination.
	 *
	 * @param int $fromFolderId
	 * @param int $toFolderId
	 */
	abstract public function moveContents(int $fromFolderId, int $toFolderId): void;

	/**
	 * Copy the files and folders of one folder into another, like when an entity is duplicated or created from a
	 * template
	 *
	 * Folders with a name that exists in the destination are merged, files get a number. As the current user, this
	 * needs read permission on the source and create permission on the destination.
	 *
	 * @param int $fromFolderId
	 * @param int $toFolderId
	 */
	abstract public function copyContents(int $fromFolderId, int $toFolderId): void;

	/**
	 * The disk space that a user uses, in bytes: the files and versions in the folders that count for the user's quota
	 *
	 * @param int $userId
	 * @return int
	 */
	abstract public function usage(int $userId): int;

	/**
	 * Check if the current user has enough disk space for more bytes
	 *
	 * @param int $bytes
	 * @return bool
	 */
	abstract public function checkQuota(int $bytes): bool;

	/**
	 * Move a user's home folder when the home directory of the user changes. No permission checks.
	 *
	 * @param string $oldHomeDir Like "users/john"
	 * @param string $newHomeDir Like "users/john.doe"
	 */
	abstract public function moveHomeFolder(string $oldHomeDir, string $newHomeDir): void;

	/**
	 * Only the user or an admin may ask for the home folder of a user, except the system
	 *
	 * @throws Forbidden
	 */
	protected function checkHomeFolderAccess(int $userId): void
	{
		if ($this->checkPermissions && (int) go()->getUserId() !== $userId && !go()->getAuthState()?->isAdmin()) {
			throw new Forbidden();
		}
	}

	/**
	 * The home folder of a user, at the user's home directory, created when it's missing. As the current user, only that
	 * user or an admin may ask for it.
	 *
	 * @param int $userId
	 * @return FolderInfo
	 */
	abstract public function homeFolder(int $userId): FolderInfo;

	/**
	 * A user was created. The old module makes the home folder when it's first used, the new module makes it now.
	 *
	 * @param int $userId
	 */
	public function userCreated(int $userId): void
	{
	}

	/**
	 * A user is about to be deleted. The new module deletes the home folder with everything in it; the old module keeps
	 * it until the files cleanup.
	 *
	 * @param int $userId
	 */
	public function userDeleted(int $userId): void
	{
	}
}
