<?php

namespace go\modules\community\files\mcp;

use go\core\event\EventEmitterTrait;
use go\core\model\Module;
use go\core\orm\EntityType;
use go\core\util\ArrayObject;
use go\modules\community\files\model\FileNode;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\ToolProvider;

/**
 * Files tools for AI assistants
 *
 * The user picks one item, "All files", for a key. The tools then reach every folder and file the user may use, so the
 * permissions of the folders are the only limit. With write access assistants can create folders, upload files and
 * move files and folders. They can't delete.
 *
 * Only used when the MCP module is installed, see {@see \go\modules\community\files\Module::onMcpToolProviders()}.
 */
class FilesToolProvider implements ToolProvider
{
	use EventEmitterTrait;

	/**
	 * Fired with an ArrayObject of the tools and the McpKey, so modules can add tools that read files
	 */
	const EVENT_TOOLS = 'tools';

	/**
	 * The entity ID of the only item: all files of the user
	 */
	const ALL = 'all';

	public function getEntityType(): EntityType
	{
		return FileNode::entityType();
	}

	public function getPickableItems(): array
	{
		if (!Module::isAvailableFor('community', 'files')) {
			return [];
		}
		return [['entityId' => self::ALL, 'name' => go()->t("All files", "community", "files")]];
	}

	public function mayPick(string $entityId, bool $mayWrite): bool
	{
		// Write access is checked per folder by the tools
		return $entityId === self::ALL && Module::isAvailableFor('community', 'files');
	}

	public function getTools(McpKey $key, array $items): array
	{
		$tools = new ArrayObject([
			new ListFolder($key),
			new EntityFolder($key),
			new SearchFiles($key),
			new Download($key)
		]);
		foreach ($items as $item) {
			if ($item->mayWrite) {
				$tools[] = new CreateFolder($key);
				$tools[] = new Upload($key);
				$tools[] = new Move($key);
				break;
			}
		}
		static::fireEvent(self::EVENT_TOOLS, $tools, $key);
		return $tools->getArray();
	}
}
