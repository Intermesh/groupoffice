<?php

namespace go\modules\community\files\mcp;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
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

		$folders = [];
		foreach (self::children($folder, FileNode::TYPE_DIRECTORY)->limit(self::MAX_LIMIT) as $subFolder) {
			$folders[] = self::folderToArray($subFolder);
		}

		$files = [];
		foreach (self::children($folder, FileNode::TYPE_FILE)->offset($position)->limit($limit) as $file) {
			$files[] = self::fileToArray($file);
		}
		$total = self::children($folder, FileNode::TYPE_FILE)->selectSingleValue('COUNT(*)')->orderBy([], false)->single();

		return [
			'folder' => self::folderToArray($folder),
			'folders' => $folders,
			'files' => $files,
			'totalFiles' => (int) $total,
			'position' => $position
		];
	}

	/**
	 * The folders or files in a folder that the user may read, by name
	 */
	private static function children(FileNode $folder, string $type): \go\core\orm\Query
	{
		$query = FileNode::find()->filter(['parentId' => $folder->id, 'nodeType' => $type])->orderBy(['node.name' => 'ASC']);
		return FileNode::applyAclToQuery($query, Acl::LEVEL_READ);
	}

	/**
	 * The personal folder and the folders shared with the user
	 */
	private function roots(): array
	{
		try {
			$homeId = (string) FilesService::get()->homeFolder((int) go()->getUserId())->id;
			$roots = [self::folderToArray(FileNode::findById($homeId)) + ['role' => 'personal']];

			$query = FileNode::find()->filter(['isTopLevel' => true, 'nodeType' => FileNode::TYPE_DIRECTORY])
				->andWhere('node.id', '!=', $homeId)
				->andWhere((new \go\core\db\Criteria())->where('node.role', 'IS', null)->orWhere('node.role', '!=', FileNode::ROLE_TRASH))
				->orderBy(['node.name' => 'ASC']);
			foreach (FileNode::applyAclToQuery($query, Acl::LEVEL_READ) as $share) {
				$roots[] = self::folderToArray($share) + ['role' => 'shared'];
			}
		} catch (\Exception $e) {
			throw new ToolError('Could not list your folders: ' . $e->getMessage());
		}
		return $roots;
	}
}
