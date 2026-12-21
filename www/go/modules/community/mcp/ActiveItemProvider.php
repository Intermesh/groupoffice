<?php

namespace go\modules\community\mcp;

use go\modules\community\mcp\model\McpKey;

/**
 * Lets a {@see ToolProvider} resolve the active item of the web client when it isn't a JMAP entity that the key can
 * use, like an e-mail of a picked account
 *
 * Used by the get_active_item tool. See {@see \go\core\util\ActiveItem}.
 */
interface ActiveItemProvider
{
	/**
	 * The reference to give the AI assistant for an active item of this provider
	 *
	 * @param McpKey $key The key of the AI assistant
	 * @param string $entity The entity name of the active item, like "Email"
	 * @param string|array $id The id of the active item
	 * @return array|null The id to use with the tools of this provider. Null when the item isn't of this provider, when
	 *   it isn't picked for the key, or when the user may not read it.
	 */
	public function resolveActiveItem(McpKey $key, string $entity, string|array $id): ?array;
}
