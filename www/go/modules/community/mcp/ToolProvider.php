<?php

namespace go\modules\community\mcp;

use go\core\orm\EntityType;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\tool\Tool;

/**
 * Adds tools to the MCP server for a module that has no JMAP API yet, like e-mail
 *
 * The user picks single items of the provider, like one e-mail account, for a key. They're stored as
 * {@see McpKeyEntity} with an entityId. The same provider lists the items in the picker, validates them when a key is
 * saved and creates the tools, so these can't drift apart.
 *
 * Register it with {@see Server::EVENT_TOOL_PROVIDERS}:
 *
 * ```
 * Server::on(Server::EVENT_TOOL_PROVIDERS, static::class, 'onMcpToolProviders');
 *
 * public static function onMcpToolProviders(\go\core\util\ArrayObject $providers): void
 * {
 *   $providers[] = new MyToolProvider();
 * }
 * ```
 */
interface ToolProvider
{
	/**
	 * The entity type of the items, like the e-mail account
	 */
	public function getEntityType(): EntityType;

	/**
	 * The items the current user can pick
	 *
	 * @return array{entityId: string, name: string}[]
	 */
	public function getPickableItems(): array;

	/**
	 * Whether the current user may pick an item
	 *
	 * Only checked when the item is added to a key, or when write access is added. Access that is revoked later must be
	 * checked by the tools on every call.
	 *
	 * @param string $entityId
	 * @param bool $mayWrite Whether the item is picked with write access
	 */
	public function mayPick(string $entityId, bool $mayWrite): bool;

	/**
	 * The tools for a key
	 *
	 * @param McpKey $key
	 * @param McpKeyEntity[] $items The items of this provider that are picked for the key. Never empty.
	 * @return Tool[]
	 */
	public function getTools(McpKey $key, array $items): array;
}
