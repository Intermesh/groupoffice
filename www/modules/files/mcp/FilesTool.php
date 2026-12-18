<?php

namespace GO\Files\Mcp;

use GO\Base\Model\Acl;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\modules\community\mcp\tool\Tool;
use go\modules\community\mcp\tool\ToolError;

/**
 * Base of the files tools: every call checks that files are picked for the key and the permission of the user on the
 * folder or file
 */
abstract class FilesTool extends Tool
{
	/**
	 * Check that the key may use files
	 *
	 * @param bool $write Whether the tool changes files: then files must be picked with write access
	 * @throws ToolError
	 */
	protected function checkKey(bool $write = false): void
	{
		$item = $this->key->findItem(Folder::entityType()->getId(), FilesToolProvider::ALL);
		if (!$item) {
			throw new ToolError('Files aren\'t allowed for this key');
		}
		if ($write && !$item->mayWrite) {
			throw new ToolError('This key may only read files, not change them');
		}
		// The user may have lost access after files were picked
		if (!\go\core\model\Module::isAvailableFor('legacy', 'files')) {
			throw new ToolError('You don\'t have access to files');
		}
	}

	/**
	 * Find a folder the user has a permission level on
	 *
	 * @param mixed $folderId From the arguments of the model
	 * @param int $level Acl::*_PERMISSION
	 * @param string $argument Name of the argument, for the error
	 * @throws ToolError
	 */
	protected static function folder(mixed $folderId, int $level = Acl::READ_PERMISSION, string $argument = 'folderId'): Folder
	{
		if (!is_scalar($folderId) || !ctype_digit((string) $folderId)) {
			throw new ToolError('"' . $argument . '" must be the ID of a folder from files_list');
		}
		$folder = Folder::model()->findByPk($folderId, false, true);
		if (!$folder || self::isTrash($folder) || !$folder->checkPermissionLevel(Acl::READ_PERMISSION)) {
			throw new ToolError('Folder ' . $folderId . ' wasn\'t found');
		}
		if (!$folder->checkPermissionLevel($level)) {
			throw new ToolError('You don\'t have permission to ' . self::levelText($level) . ' folder ' . $folderId . ' "' . $folder->name . '"');
		}
		return $folder;
	}

	/**
	 * Find a file the user has a permission level on
	 *
	 * @param mixed $fileId From the arguments of the model
	 * @param int $level Acl::*_PERMISSION
	 * @throws ToolError
	 */
	protected static function file(mixed $fileId, int $level = Acl::READ_PERMISSION): File
	{
		if (!is_scalar($fileId) || !ctype_digit((string) $fileId)) {
			throw new ToolError('"fileId" must be the ID of a file from files_list');
		}
		$file = File::model()->findByPk($fileId, false, true);
		if (!$file || !$file->folder || self::isTrash($file->folder) || !$file->checkPermissionLevel(Acl::READ_PERMISSION)) {
			throw new ToolError('File ' . $fileId . ' wasn\'t found');
		}
		if (!$file->checkPermissionLevel($level)) {
			throw new ToolError('You don\'t have permission to ' . self::levelText($level) . ' file ' . $fileId . ' "' . $file->name . '"');
		}
		return $file;
	}

	/**
	 * Whether a folder is the trash or in it. Deleted items aren't used by the tools.
	 */
	protected static function isTrash(Folder $folder): bool
	{
		$path = $folder->path;
		return $path === 'trash' || str_starts_with($path, 'trash/');
	}

	/**
	 * A file or folder name from the arguments of the model
	 *
	 * @throws ToolError
	 */
	protected static function name(mixed $name, string $argument = 'name'): string
	{
		if (!is_string($name) || mb_strlen($name) > 190 || preg_match('/[\x00-\x1F\x7F]/', $name) || !\go\core\fs\FileSystemObject::isValidName(trim($name))) {
			throw new ToolError('"' . $argument . '" must be a file or folder name without "/"');
		}
		return trim($name);
	}

	private static function levelText(int $level): string
	{
		return match (true) {
			$level >= Acl::DELETE_PERMISSION => 'move or delete',
			$level >= Acl::WRITE_PERMISSION => 'change',
			$level >= Acl::CREATE_PERMISSION => 'add items to',
			default => 'read'
		};
	}

	/**
	 * The folder as returned to the model
	 */
	protected static function folderToArray(Folder $folder): array
	{
		return [
			'folderId' => (string) $folder->id,
			'name' => $folder->name,
			'path' => $folder->getVirtualPath(),
			'mayAdd' => $folder->checkPermissionLevel(Acl::CREATE_PERMISSION),
			'mayChange' => $folder->checkPermissionLevel(Acl::WRITE_PERMISSION)
		];
	}

	/**
	 * The file as returned to the model
	 */
	protected static function fileToArray(File $file): array
	{
		return [
			'fileId' => (string) $file->id,
			'name' => $file->name,
			'size' => (int) $file->size,
			'modifiedAt' => $file->mtime ? date('c', (int) $file->mtime) : null
		];
	}
}
