<?php

namespace go\modules\community\files\service;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\jmap\Entity;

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
	 * The service as the current user
	 */
	public static function get(): FilesService
	{
		return new LegacyFilesService(true);
	}

	/**
	 * The service without permission checks, for code of the server itself
	 */
	public static function system(): FilesService
	{
		return new LegacyFilesService(false);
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
	 * The folder ID is stored in the entity's filesFolderId, also in the database, without saving the entity. As the
	 * current user, reading the folder needs read permission on the entity and creating it write permission.
	 *
	 * @param Entity $entity An entity with filesFolderId
	 * @param bool $create False to return null instead of creating a missing folder
	 * @return FolderInfo|null Null when the folder doesn't exist and $create is false
	 */
	abstract public function entityFolder(Entity $entity, bool $create = true): ?FolderInfo;

	/**
	 * Move the folder of an entity when the properties that make up its path changed, see
	 * {@see \go\core\jmap\Entity::filesPathProperties()}
	 *
	 * In a database check ($repair), an entity without a folder also gets the folder that exists at its path.
	 *
	 * @param Entity $entity
	 * @param bool $repair True in a database check
	 */
	abstract public function checkEntityFolder(Entity $entity, bool $repair = false): void;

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
}
