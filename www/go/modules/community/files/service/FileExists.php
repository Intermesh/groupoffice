<?php

namespace go\modules\community\files\service;

use go\core\exception\UserMessage;

/**
 * The folder already has a file with the name
 */
class FileExists extends UserMessage
{
	public function __construct(string $name)
	{
		parent::__construct(str_replace('{name}', $name, go()->t("A file named {name} already exists", "community", "files")));
	}
}
