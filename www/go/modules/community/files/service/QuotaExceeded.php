<?php

namespace go\modules\community\files\service;

use go\core\exception\UserMessage;

/**
 * The user or the installation doesn't have enough disk space for the content
 */
class QuotaExceeded extends UserMessage
{
	public function __construct()
	{
		parent::__construct(go()->t("Not enough disk space", "community", "files"));
	}
}
