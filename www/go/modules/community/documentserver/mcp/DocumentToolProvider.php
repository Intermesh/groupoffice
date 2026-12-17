<?php

namespace go\modules\community\documentserver\mcp;

use GO\Base\Model\Acl;
use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\core\orm\EntityType;
use go\modules\community\mcp\ActiveItemProvider;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\ToolProvider;
use go\modules\community\documentserver\agent\AgentService;

/**
 * Tools for AI assistants to read and change text documents like the editor does
 *
 * The tools use the "All files" item of the files tools, see {@see FilesToolProvider}: an assistant that may read
 * files may read documents, and one that may change files may change documents. This provider has no items of its
 * own, so the picker shows "All files" once, and it checks picks like the files tools.
 *
 * Only used when the MCP module is available, see {@see \go\modules\community\documentserver\Module::onMcpToolProviders()}.
 */
class DocumentToolProvider implements ToolProvider, ActiveItemProvider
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
			$tools[] = new ReadSpreadsheet($key);
			$tools[] = new ReadPresentation($key);
			if ($item->mayWrite) {
				$tools[] = new EditDocument($key);
				$tools[] = new CommentSpreadsheet($key);
				$tools[] = new CommentPresentation($key);
			}
			break;
		}
		return $tools;
	}

	/**
	 * The document the user has open in the editor, for get_active_item. Only for a key that may use the document
	 * tools, and a file the user may read that isn't in the trash, like the files tools.
	 */
	public function resolveActiveItem(McpKey $key, string $entity, string|array $id): ?array
	{
		if ($entity !== AgentService::ACTIVE_ITEM_ENTITY || !is_array($id)) {
			return null;
		}
		$fileId = $id['fileId'] ?? null;
		if (!is_scalar($fileId) || !ctype_digit((string) $fileId)) {
			return null;
		}

		if (!$key->findItem(Folder::entityType()->getId(), FilesToolProvider::ALL)) {
			return null;
		}
		$file = File::model()->findByPk($fileId, false, true);
		if (!$file || !$file->folder || $file->folder->path === 'trash' || str_starts_with($file->folder->path, 'trash/')
			|| !$file->checkPermissionLevel(Acl::READ_PERMISSION)) {
			return null;
		}

		return ['fileId' => (int) $file->id];
	}
}
