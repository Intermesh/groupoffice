<?php

namespace go\modules\community\files\mcp;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use go\modules\community\mcp\tool\ToolError;

/**
 * Create a folder in a folder the user may add items to
 */
class CreateFolder extends FilesTool
{
	public function getName(): string
	{
		return 'files_create_folder';
	}

	public function getTitle(): string
	{
		return 'Create a folder';
	}

	public function getDescription(): string
	{
		return 'Create a folder in a folder from files_list.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'folderId' => ['type' => 'string', 'description' => 'ID of the folder to create it in'],
				'name' => ['type' => 'string', 'description' => 'Name of the new folder']
			],
			'required' => ['folderId', 'name'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * It only adds a folder
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$this->checkKey(true);
		$parent = self::folder($arguments['folderId'] ?? null, Acl::LEVEL_WRITE);
		$name = self::name($arguments['name'] ?? null);

		if (self::childId($parent, $name) !== null) {
			throw new ToolError('Folder ' . $parent->id . ' already has an item named "' . $name . '"');
		}

		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parent->id]);
		try {
			$saved = $folder->save();
		} catch (\Exception $e) {
			throw new ToolError('Could not create folder "' . $name . '": ' . $e->getMessage());
		}
		if (!$saved) {
			throw new ToolError('Could not create folder "' . $name . '": ' . $folder->getValidationErrorsAsString());
		}

		return ['folder' => self::folderToArray($folder)];
	}
}
