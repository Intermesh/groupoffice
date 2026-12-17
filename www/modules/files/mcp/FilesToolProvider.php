<?php

namespace GO\Files\Mcp;

use GO\Files\Model\Folder;
use go\core\model\Module;
use go\core\orm\EntityType;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\ToolProvider;

/**
 * Files tools for AI assistants, until files have a JMAP API
 *
 * The user picks one item, "All files", for a key. The tools then reach every folder and file the user may use, so the
 * permissions of the folders are the only limit. With write access assistants can create folders, upload files and
 * move files and folders. They can't delete.
 *
 * Only used when the MCP module is installed, see {@see \GO\Files\FilesModule::onMcpToolProviders()}.
 */
class FilesToolProvider implements ToolProvider
{
	/**
	 * The entity ID of the only item: all files of the user
	 */
	const ALL = 'all';

	public function getEntityType(): EntityType
	{
		return Folder::entityType();
	}

	public function getPickableItems(): array
	{
		if (!Module::isAvailableFor('legacy', 'files')) {
			return [];
		}
		return [['entityId' => self::ALL, 'name' => go()->t("All files", "legacy", "files")]];
	}

	public function mayPick(string $entityId, bool $mayWrite): bool
	{
		// Write access is checked per folder by the tools
		return $entityId === self::ALL && Module::isAvailableFor('legacy', 'files');
	}

	public function getTools(McpKey $key, array $items): array
	{
		$tools = [
			new ListFolder($key),
			new EntityFolder($key),
			new SearchFiles($key),
			new Download($key)
		];
		if (self::hasContentIndex()) {
			$tools[] = new FileContent($key);
		}
		foreach ($items as $item) {
			if ($item->mayWrite) {
				$tools[] = new CreateFolder($key);
				$tools[] = new Upload($key);
				$tools[] = new Move($key);
				break;
			}
		}
		return $tools;
	}

	/**
	 * Whether the user may use the content index of the filesearch module, for {@see FileContent}
	 *
	 * Module::isAvailable() checks the license with FilesearchModule.php, the only file of the module that isn't
	 * encoded in releases.
	 */
	public static function hasContentIndex(): bool
	{
		$module = Module::findByName('legacy', 'filesearch');
		return $module !== null && $module->isAvailable() && Module::isAvailableFor('legacy', 'filesearch');
	}
}
