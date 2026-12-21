<?php

namespace go\modules\community\documentserver\mcp;

use go\core\model\Acl;
use go\modules\community\files\mcp\FilesTool;
use go\modules\community\documentserver\agent\AgentService;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;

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

	/**
	 * The file to work on, after the checks of the files tools: the key may use it and the user has the permission level
	 */
	protected static function document(mixed $fileId, int $level = Acl::LEVEL_READ): FileInfo
	{
		return FilesService::system()->getFile((int) self::file($fileId, $level)->id);
	}
}
