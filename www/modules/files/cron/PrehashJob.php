<?php

namespace GO\Files\Cron;

use go\core\model\CronJob;
use go\core\model\CronJobSchedule;
use go\core\util\Lock;
use GO\Files\Fs\Prehasher;

/**
 * Puts the files and versions in the blob store, a few minutes per run, before the new files module replaces this one
 *
 * See {@see Prehasher}. Run it at once with the CLI: groupofficecli.php -r=files/prehash/run
 */
final class PrehashJob extends CronJob
{
	/**
	 * Seconds per run, so other cron jobs aren't held up for long
	 */
	const SECONDS = 120;

	public function run(CronJobSchedule $schedule): void
	{
		// The scheduler doesn't stop a run that overlaps with the previous one
		$lock = new Lock('files-prehash', false);
		if (!$lock->lock()) {
			return;
		}

		(new Prehasher())->run(self::SECONDS);
	}
}
