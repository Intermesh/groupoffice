<?php

namespace go\modules\community\mcp\model;

use go\core\orm\Mapping;
use go\core\orm\Property;

/**
 * An entity type, or a single item of a tool provider, that an AI client may use with an MCP key
 */
class McpKeyEntity extends Property
{
	public ?string $id;

	public string $keyId;

	/**
	 * ID of the entity type, see {@see \go\core\orm\EntityType}
	 */
	public string $entityTypeId;

	/**
	 * A single item, like an e-mail account of a {@see \go\modules\community\mcp\ToolProvider}. Null for all
	 * entities of the type, as for JMAP entities.
	 */
	public ?string $entityId = null;

	/**
	 * Whether the AI client may create, update and destroy entities of this type. Otherwise it may only read them.
	 */
	public bool $mayWrite = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("mcp_key_entity", "mke");
	}
}
