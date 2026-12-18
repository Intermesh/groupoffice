<?php

namespace GO\Files\Mcp;

use GO\Base\Model\Acl;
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
		$parent = self::folder($arguments['folderId'] ?? null, Acl::CREATE_PERMISSION);
		$name = self::name($arguments['name'] ?? null);

		if ($parent->hasFolder($name) || $parent->hasFile($name)) {
			throw new ToolError('Folder ' . $parent->id . ' already has an item named "' . $name . '"');
		}

		try {
			$folder = $parent->addFolder($name);
		} catch (\Exception $e) {
			throw new ToolError('Could not create folder "' . $name . '": ' . $e->getMessage());
		}
		if (!$folder || $folder->isNew) {
			throw new ToolError('Could not create folder "' . $name . '"');
		}

		return ['folder' => self::folderToArray($folder)];
	}
}
