<?php

namespace go\modules\community\documentserver\mcp;

use GO\Files\Mcp\FilesTool;
use go\modules\community\documentserver\agent\AgentService;

/**
 * Base of the document tools: the key and file checks of the files tools, and the assistant of the key
 */
abstract class DocumentTool extends FilesTool
{
	/**
	 * The assistant of the key, working for the user of the key
	 */
	protected function agent(): AgentService
	{
		return new AgentService((int) $this->key->userId, isset($this->key->id) ? (int) $this->key->id : null, $this->key->name);
	}
}
