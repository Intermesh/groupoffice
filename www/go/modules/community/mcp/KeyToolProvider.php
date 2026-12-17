<?php

namespace go\modules\community\mcp;

use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\tool\Tool;

/**
 * Lets a {@see ToolProvider} add tools that don't need picked items, like reading e-mail that is linked to an item
 *
 * {@see ToolProvider::getTools()} is only called when items of the provider are picked for the key. These tools are
 * added for every key, so they must check the entity types of the key and the permissions of the user themselves.
 */
interface KeyToolProvider
{
	/**
	 * The tools for a key, whether items of the provider are picked or not
	 *
	 * @param McpKey $key
	 * @return Tool[]
	 */
	public function getKeyTools(McpKey $key): array;
}
