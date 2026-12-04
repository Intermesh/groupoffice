<?php

namespace go\modules\community\documentserver\mcp;

use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\Folder;
use go\core\orm\EntityType;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\mcp\ToolProvider;

/**
 * Tools for AI assistants to read and change text documents like the editor does
 *
 * The tools use the "All files" item of the files tools, see {@see FilesToolProvider}: an assistant that may read
 * files may read documents, and one that may change files may change documents. This provider has no items of its
 * own, so the picker shows "All files" once, and it checks picks like the files tools.
 *
 * Only used when the MCP module is available, see {@see \go\modules\community\documentserver\Module::onMcpToolProviders()}.
 */
class DocumentToolProvider implements ToolProvider
{
	public function getEntityType(): EntityType
	{
		return Folder::entityType();
	}

	public function getPickableItems(): array
	{
		// The files tools list "All files"
		return [];
	}

	public function mayPick(string $entityId, bool $mayWrite): bool
	{
		return (new FilesToolProvider())->mayPick($entityId, $mayWrite);
	}

	public function getTools(McpKey $key, array $items): array
	{
		$tools = [];
		foreach ($items as $item) {
			if ($item->entityId !== FilesToolProvider::ALL) {
				continue;
			}
			$tools[] = new ReadDocument($key);
			if ($item->mayWrite) {
				$tools[] = new EditDocument($key);
			}
			break;
		}
		return $tools;
	}
}
