<?php

namespace go\modules\community\files\mcp;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use go\modules\community\mcp\tool\ToolError;

/**
 * Move files and folders to another folder
 *
 * Needs the same permissions as cut and paste in the web client: delete permission on the items and write permission
 * on the destination. System folders, like the folder of a project or a personal folder, can't be moved. An item with
 * the same name in the destination is never overwritten.
 */
class Move extends FilesTool
{
	/**
	 * Items that one call may move
	 */
	const MAX_ITEMS = 50;

	public function getName(): string
	{
		return 'files_move';
	}

	public function getTitle(): string
	{
		return 'Move files';
	}

	public function getDescription(): string
	{
		return 'Move files and folders from files_list to another folder. Fails when the destination has an item with '
			. 'the same name. Folders of items, like projects, and personal folders can\'t be moved.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_ITEMS, 'description' => 'IDs of the files to move'],
				'folderIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_ITEMS, 'description' => 'IDs of the folders to move'],
				'toFolderId' => ['type' => 'string', 'description' => 'ID of the folder to move them to']
			],
			'required' => ['toFolderId'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$this->checkKey(true);

		$fileIds = $arguments['fileIds'] ?? [];
		$folderIds = $arguments['folderIds'] ?? [];
		if (!is_array($fileIds) || !is_array($folderIds) || empty($fileIds) && empty($folderIds) || count($fileIds) + count($folderIds) > self::MAX_ITEMS) {
			throw new ToolError('Give 1 to ' . self::MAX_ITEMS . ' items in "fileIds" and "folderIds"');
		}

		$destination = self::folder($arguments['toFolderId'] ?? null, Acl::LEVEL_WRITE, 'toFolderId');

		// Check everything before anything is moved
		$names = [];
		$items = ['files' => [], 'folders' => []];
		foreach (array_unique($fileIds, SORT_REGULAR) as $fileId) {
			$file = self::file($fileId, Acl::LEVEL_DELETE);
			if ($file->parentId === $destination->id) {
				continue;
			}
			$items['files'][] = $file;
			$names[] = $file->name;
		}
		foreach (array_unique($folderIds, SORT_REGULAR) as $folderId) {
			$folder = self::folder($folderId, Acl::LEVEL_DELETE);
			if ($folder->isProtected()) {
				throw new ToolError('Folder ' . $folder->id . ' "' . $folder->name . '" is a system folder and can\'t be moved');
			}
			if ($folder->id === $destination->id || self::isInside($destination, $folder)) {
				throw new ToolError('Folder ' . $folder->id . ' "' . $folder->name . '" can\'t be moved into itself');
			}
			if ($folder->parentId === $destination->id) {
				continue;
			}
			$items['folders'][] = $folder;
			$names[] = $folder->name;
		}

		if (count($names) !== count(array_unique($names))) {
			throw new ToolError('The items to move have the same name');
		}
		foreach ($names as $name) {
			if (self::childId($destination, $name) !== null) {
				throw new ToolError('Folder ' . $destination->id . ' already has an item named "' . $name . '"');
			}
		}

		$moved = ['files' => [], 'folders' => []];
		foreach ($items as $type => $nodes) {
			foreach ($nodes as $node) {
				/** @var FileNode $node */
				$node->parentId = $destination->id;
				try {
					$success = $node->save();
					$error = $node->getValidationErrorsAsString();
				} catch (\Exception $e) {
					$success = false;
					$error = $e->getMessage();
				}
				if (!$success) {
					throw new ToolError('Could not move "' . $node->name . '"' . ($error !== '' ? ': ' . $error : '') . '. Moved before this error: ' . json_encode($moved));
				}
				$moved[$type][] = (string) $node->id;
			}
		}

		return ['toFolderId' => (string) $destination->id] + $moved;
	}

	/**
	 * Whether a node is somewhere inside a folder
	 */
	private static function isInside(FileNode $node, FileNode $folder): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('nodeId')->from('files_node_tree')
			->where(['nodeId' => $node->id, 'ancestorId' => $folder->id])->andWhere('depth', '>', 0)->single();
	}
}
