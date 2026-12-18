<?php

namespace GO\Files\Mcp;

use GO\Base\Model\Acl;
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

		$destination = self::folder($arguments['toFolderId'] ?? null, Acl::WRITE_PERMISSION, 'toFolderId');

		// Check everything before anything is moved
		$names = [];
		$files = [];
		foreach (array_unique($fileIds, SORT_REGULAR) as $fileId) {
			$file = self::file($fileId, Acl::DELETE_PERMISSION);
			if ($file->folder_id == $destination->id) {
				continue;
			}
			$files[] = $file;
			$names[] = $file->name;
		}
		$folders = [];
		foreach (array_unique($folderIds, SORT_REGULAR) as $folderId) {
			$folder = self::folder($folderId, Acl::DELETE_PERMISSION);
			if ($folder->readonly) {
				throw new ToolError('Folder ' . $folder->id . ' "' . $folder->name . '" is a system folder and can\'t be moved');
			}
			if ($folder->id == $destination->id || in_array($folder->id, $destination->getFolderIdsInPath($destination->id))) {
				throw new ToolError('Folder ' . $folder->id . ' "' . $folder->name . '" can\'t be moved into itself');
			}
			if ($folder->parent_id == $destination->id) {
				continue;
			}
			$folders[] = $folder;
			$names[] = $folder->name;
		}

		if (count($names) !== count(array_unique($names))) {
			throw new ToolError('The items to move have the same name');
		}
		foreach ($names as $name) {
			if ($destination->hasFile($name) || $destination->hasFolder($name)) {
				throw new ToolError('Folder ' . $destination->id . ' already has an item named "' . $name . '"');
			}
		}

		$moved = ['files' => [], 'folders' => []];
		foreach (['files' => $files, 'folders' => $folders] as $type => $items) {
			foreach ($items as $item) {
				try {
					$success = $item->move($destination);
					$error = implode(', ', $item->getValidationErrors());
				} catch (\Exception $e) {
					$success = false;
					$error = $e->getMessage();
				}
				if (!$success) {
					throw new ToolError('Could not move "' . $item->name . '"' . ($error !== '' ? ': ' . $error : '') . '. Moved before this error: ' . json_encode($moved));
				}
				$moved[$type][] = (string) $item->id;
			}
		}

		return ['toFolderId' => (string) $destination->id] + $moved;
	}
}
