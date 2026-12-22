<?php

namespace go\modules\community\email\cron;

use go\core\App;
use go\core\model\CronJob;
use go\core\model\CronJobSchedule;
use go\modules\community\email\sync\AccountSync;

/**
 * Syncs the index of the e-mail accounts every minute
 *
 * The cron jobs run one after another, so the sync runs in a process of its own: it may take most of a minute, which
 * would delay the other jobs. Only as many as {@see AccountSync::processCount()} run at a time, one by default, see
 * {@see AccountSync::syncDue()}.
 */
class Sync extends CronJob
{
	/**
	 * How long the sync may take when it can't run in its own process
	 */
	const IN_PROCESS_TIME_LIMIT = 15;

	public function enableUserAndGroupSupport()
	{
		return false;
	}

	public function getLabel()
	{
		return go()->t("Sync e-mail accounts", "community", "email");
	}

	public function getDescription()
	{
		return go()->t("Keeps the index of the mailboxes and messages up to date", "community", "email");
	}

	public function run(CronJobSchedule $schedule)
	{
		$php = go()->getEnvironment()->getPhpCliBinary();
		if (!isset($php)) {
			go()->warn("The PHP command line binary wasn't found, so the e-mail accounts are synced in the cron process");
			AccountSync::syncDue(self::IN_PROCESS_TIME_LIMIT);
			return;
		}

		$cmd = escapeshellarg($php) . ' ' . escapeshellarg(go()->getEnvironment()->getInstallPath() . '/cli.php')
			. ' community/email/Sync/due -c=' . escapeshellarg(App::findConfigFile()) . ' > /dev/null 2>&1 &';
		for ($i = 0; $i < AccountSync::processCount(); $i++) {
			exec($cmd);
		}
	}
}
