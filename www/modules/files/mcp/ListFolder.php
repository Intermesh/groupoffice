<?php

namespace GO\Files\Mcp;

use GO;
use GO\Base\Db\FindParams;
use GO\Files\Model\Folder;
use GO\Files\Model\SharedRootFolder;
use go\modules\community\mcp\tool\ToolError;

/**
 * List the folders the user starts from, or the folders and files in a folder
 */
class ListFolder extends FilesTool
{
	const MAX_LIMIT = 200;

	public function getName(): string
	{
		return 'files_list';
	}

	public function getTitle(): string
	{
		return 'List files';
	}

	public function getDescription(): string
	{
		return 'List folders and files. Without folderId it returns your personal folder and the folders shared with you. '
			. 'With folderId it returns the subfolders and files of that folder. Download a file with files_download. Get '
			. 'the folder of an item, like a project or contact, with files_entity_folder. Find folders and files by name with '
			. 'files_search.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'folderId' => ['type' => 'string', 'description' => 'ID of the folder. Default: the folders to start from.'],
				'position' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Skip this many files'],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Files to return. Default 50.']
			],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$this->checkKey();

		if (!isset($arguments['folderId']) || $arguments['folderId'] === '') {
			return ['folders' => $this->roots()];
		}

		$folder = self::folder($arguments['folderId']);
		$position = max(0, (int) ($arguments['position'] ?? 0));
		$limit = min(self::MAX_LIMIT, max(1, (int) ($arguments['limit'] ?? 50)));

		try {
			// Like the file browser: files added on disk, like with WebDAV, are added to the database
			if (empty(GO::config()->files_disable_filesystem_sync)) {
				$folder->checkFsSync();
			}

			$folders = [];
			foreach ($folder->getSubFolders(FindParams::newInstance()->order('name')->limit(self::MAX_LIMIT)) as $subFolder) {
				$folders[] = self::folderToArray($subFolder);
			}

			$findParams = FindParams::newInstance()->order('name')->start($position)->limit($limit)->calcFoundRows();
			$stmt = $folder->files($findParams);
			$files = [];
			foreach ($stmt as $file) {
				$files[] = self::fileToArray($file);
			}
		} catch (\Exception $e) {
			throw new ToolError('Could not list folder ' . $folder->id . ': ' . $e->getMessage());
		}

		return [
			'folder' => self::folderToArray($folder),
			'folders' => $folders,
			'files' => $files,
			'totalFiles' => (int) $stmt->foundRows,
			'position' => $position
		];
	}

	/**
	 * The personal folder and the folders shared with the user
	 */
	private function roots(): array
	{
		try {
			$home = Folder::model()->findHomeFolder(GO::user());
			$roots = [self::folderToArray($home) + ['role' => 'personal']];

			SharedRootFolder::model()->rebuildCache(GO::user()->id);
			foreach (Folder::model()->getTopLevelShares() as $share) {
				$roots[] = self::folderToArray($share) + ['role' => 'shared'];
			}
		} catch (\Exception $e) {
			throw new ToolError('Could not list your folders: ' . $e->getMessage());
		}
		return $roots;
	}
}
