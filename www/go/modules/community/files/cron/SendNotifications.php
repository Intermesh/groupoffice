<?php

namespace go\modules\community\files\cron;

use go\core\model\CronJob;
use go\core\model\CronJobSchedule;
use go\modules\community\files\model\FileNotification;

/**
 * Sends users an e-mail with what changed in the folders they get notified of
 */
class SendNotifications extends CronJob
{
	public function run(CronJobSchedule $schedule): void
	{
		FileNotification::sendAll();
	}
}
