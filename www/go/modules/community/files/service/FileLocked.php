<?php

namespace go\modules\community\files\service;

use go\core\exception\UserMessage;

/**
 * Another user has locked the file, for example while editing it
 */
class FileLocked extends UserMessage
{
	public function __construct(string $name)
	{
		parent::__construct(str_replace('{name}', $name, go()->t("The file {name} is locked by another user", "community", "files")));
	}
}
