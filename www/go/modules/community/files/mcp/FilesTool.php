<?php

namespace go\modules\community\files\mcp;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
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
		$item = $this->key->findItem(FileNode::entityType()->getId(), FilesToolProvider::ALL);
		if (!$item) {
			throw new ToolError('Files aren\'t allowed for this key');
		}
		if ($write && !$item->mayWrite) {
			throw new ToolError('This key may only read files, not change them');
		}
		// The user may have lost access after files were picked
		if (!\go\core\model\Module::isAvailableFor('community', 'files')) {
			throw new ToolError('You don\'t have access to files');
		}
	}

	/**
	 * Whether the key may change files
	 */
	protected function mayWrite(): bool
	{
		return (bool) $this->key->findItem(FileNode::entityType()->getId(), FilesToolProvider::ALL)?->mayWrite;
	}

	/**
	 * Find a folder the user has a permission level on
	 *
	 * @param mixed $folderId From the arguments of the model
	 * @param int $level Acl::LEVEL_*
	 * @param string $argument Name of the argument, for the error
	 * @throws ToolError
	 */
	protected static function folder(mixed $folderId, int $level = Acl::LEVEL_READ, string $argument = 'folderId'): FileNode
	{
		if (!is_scalar($folderId) || !ctype_digit((string) $folderId)) {
			throw new ToolError('"' . $argument . '" must be the ID of a folder from files_list');
		}
		$folder = FileNode::findById((string) $folderId);
		if (!$folder || !$folder->isDirectory() || self::isTrash($folder) || $folder->getPermissionLevel() < Acl::LEVEL_READ) {
			throw new ToolError('Folder ' . $folderId . ' wasn\'t found');
		}
		if ($folder->getPermissionLevel() < $level) {
			throw new ToolError('You don\'t have permission to ' . self::levelText($level) . ' folder ' . $folderId . ' "' . $folder->name . '"');
		}
		return $folder;
	}

	/**
	 * Find a file the user has a permission level on
	 *
	 * @param mixed $fileId From the arguments of the model
	 * @param int $level Acl::LEVEL_*
	 * @throws ToolError
	 */
	protected static function file(mixed $fileId, int $level = Acl::LEVEL_READ): FileNode
	{
		if (!is_scalar($fileId) || !ctype_digit((string) $fileId)) {
			throw new ToolError('"fileId" must be the ID of a file from files_list');
		}
		$file = FileNode::findById((string) $fileId);
		if (!$file || $file->isDirectory() || self::isTrash($file) || $file->getPermissionLevel() < Acl::LEVEL_READ) {
			throw new ToolError('File ' . $fileId . ' wasn\'t found');
		}
		if ($file->getPermissionLevel() < $level) {
			throw new ToolError('You don\'t have permission to ' . self::levelText($level) . ' file ' . $fileId . ' "' . $file->name . '"');
		}
		return $file;
	}

	/**
	 * The ID of the folder or file with this name in a folder, also one the user may not read
	 */
	protected static function childId(FileNode $folder, string $name): ?string
	{
		$id = go()->getDbConnection()->selectSingleValue('id')->from('files_node')
			->where(['parentId' => $folder->id, 'name' => $name])->single();
		return $id ? (string) $id : null;
	}

	/**
	 * Whether a node is the trash or in it. Deleted items aren't used by the tools.
	 */
	protected static function isTrash(FileNode $node): bool
	{
		return $node->getRole() === FileNode::ROLE_TRASH || $node->isInTrash();
	}

	/**
	 * A file or folder name from the arguments of the model
	 *
	 * @throws ToolError
	 */
	protected static function name(mixed $name, string $argument = 'name'): string
	{
		if (!is_string($name) || !FileNode::isValidName(\Normalizer::normalize(trim($name)) ?: '')) {
			throw new ToolError('"' . $argument . '" must be a file or folder name without "/"');
		}
		return \Normalizer::normalize(trim($name));
	}

	private static function levelText(int $level): string
	{
		return match (true) {
			$level >= Acl::LEVEL_DELETE => 'move or delete',
			$level >= Acl::LEVEL_WRITE => 'change',
			$level >= Acl::LEVEL_CREATE => 'add items to',
			default => 'read'
		};
	}

	/**
	 * The folder as returned to the model
	 */
	protected static function folderToArray(FileNode $folder): array
	{
		$rights = $folder->getMyRights();
		return [
			'folderId' => (string) $folder->id,
			'name' => $folder->name,
			'path' => FilesService::system()->folderPath((int) $folder->id),
			'mayAdd' => $rights['mayAddChildren'],
			'mayChange' => $rights['mayRename']
		];
	}

	/**
	 * The file as returned to the model
	 */
	protected static function fileToArray(FileNode $file): array
	{
		return [
			'fileId' => (string) $file->id,
			'name' => $file->name,
			'size' => $file->getSize(),
			'modifiedAt' => $file->modified?->format('c')
		];
	}
}
