<?php

namespace go\core\cron;

use go\core\db\DbException;
use go\core\ErrorHandler;
use go\core\exception\Forbidden;
use go\core\fs\Folder;
use go\core\model\CronJob;
use go\core\model\CronJobSchedule;
use Exception;
use go\core\model\Module;
use go\modules\community\serverclient\model\MailDomain;

final class CalculateDiskUsage extends CronJob
{

	/**
	 * @throws DbException
	 * @throws Forbidden
	 * @throws Exception
	 */
	public function run(CronJobSchedule $schedule): void
	{
		$conn = go()->getDbConnection();
		$stmt = $conn->query('SHOW TABLE STATUS FROM `' . go()->getConfig()['db_name'] . '`');
		$database_usage = 0;
		while ($r = $stmt->fetch()) {
			$database_usage += $r['Data_length'] + $r['Index_length'];
		}
		go()->getSettings()->databaseUsage = $database_usage;
		// Save each value when it's known, so a failure further on doesn't lose it
		go()->getSettings()->save();

		$conn->disconnect(); // calculating the file size can take long

		$fileStorageFolder = new Folder(go()->getConfig()['file_storage_path']);
		$fileStorageSize = $fileStorageFolder->calculateSize();
		go()->getSettings()->fileStorageUsage = $fileStorageSize;
		go()->getSettings()->save();

		try {
			go()->getSettings()->mailboxUsage = $this->mailboxUsage();
			go()->getSettings()->save();
		} catch (Exception $e) {
			// The mail server may be unreachable, keep the last known usage
			ErrorHandler::logException($e, "Calculating the mailbox usage failed");
		}
	}

	/**
	 * The disk usage of the mailboxes in bytes
	 *
	 * @throws Exception
	 */
	private function mailboxUsage(): int
	{
		if (Module::isInstalled("community", "serverclient", true)) {
			$domains = \go\modules\community\serverclient\Module::getDomains();
			if (empty($domains)) {
				return 0;
			}
			$d = new MailDomain("");
			return (int) $d->getUsage($domains);
		}

		if (Module::isInstalled("community", "maildomains", true)) {
			return (int) go()->getDbConnection()->query("SELECT SUM(`bytes`) FROM `community_maildomains_mailbox`")->fetchColumn();
		}

		if (Module::isInstalled("legacy", "postfixadmin", true)) {
			// The usage of postfixadmin is in kilobytes
			return (int) go()->getDbConnection()->query("SELECT SUM(`usage`) FROM `pa_mailboxes`")->fetchColumn() * 1024;
		}

		return 0;
	}
}
