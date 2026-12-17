<?php

namespace GO\Files\Controller;

use go\core\util\Lock;
use GO\Files\Fs\Prehasher;

/**
 * Pre-hashing from the command line, see {@see Prehasher}
 *
 * The PrehashJob cron job does the same in short runs. These actions are for large installations that want to finish
 * before the upgrade to the new files module, and to see how far it is.
 */
class PrehashController extends \GO\Base\Controller\AbstractController
{
	/**
	 * The CLI has no user. The actions are CLI-only, see requireCli().
	 */
	protected function allowGuests()
	{
		if ($this->isCli()) {
			return ['run', 'status'];
		}
		return parent::allowGuests();
	}

	/**
	 * Hash all files and versions that have no blob yet
	 *
	 * docker compose exec -u www-data groupoffice ./www/groupofficecli.php -r=files/prehash/run [--seconds=3600]
	 *
	 * @param array $params seconds: stop after this many seconds
	 * @return void
	 * @throws \Exception
	 */
	protected function actionRun($params)
	{
		$this->requireCli();

		$lock = new Lock('files-prehash', false);
		if (!$lock->lock()) {
			echo "Pre-hashing is already running\n";
			return;
		}

		$prehasher = new Prehasher();
		$done = $prehasher->run(isset($params['seconds']) ? (int) $params['seconds'] : null);

		echo "Hashed: " . $prehasher->hashed . " (" . round($prehasher->bytes / 1024 / 1024) . " MB)\n";
		echo "Missing on disk: " . $prehasher->missing . "\n";
		echo ($done ? "All files and versions are hashed." : "The time was up. Run it again to continue.") . "\n\n";

		$this->printStatus($prehasher);
	}

	/**
	 * Show how far pre-hashing is
	 *
	 * docker compose exec -u www-data groupoffice ./www/groupofficecli.php -r=files/prehash/status
	 *
	 * @return void
	 * @throws \Exception
	 */
	protected function actionStatus()
	{
		$this->requireCli();
		$this->printStatus(new Prehasher());
	}

	private function printStatus(Prehasher $prehasher): void
	{
		$status = $prehasher->status();
		echo "Files: " . $status['filesHashed'] . " of " . $status['files'] . " hashed, " . $status['filesMissing'] . " missing on disk\n";
		echo "Versions: " . $status['versionsHashed'] . " of " . $status['versions'] . " hashed, " . $status['versionsMissing'] . " missing on disk\n";
		if ($status['sameFileSystem']) {
			echo "The blob store is on the same file system as the files, so blobs are hard links.\n";
		} else {
			echo "The blob store is on another file system, so blobs are copies.\n";
		}
		echo "Extra disk space used by blobs that aren't hard links: " . round($status['notLinkedBytes'] / 1024 / 1024) . " MB\n";
	}
}
