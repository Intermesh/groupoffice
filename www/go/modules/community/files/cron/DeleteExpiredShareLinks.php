<?php

namespace go\modules\community\files\cron;

use go\core\ErrorHandler;
use go\core\model\CronJob;
use go\core\model\CronJobSchedule;
use go\core\util\DateTime;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileShareLink;
use go\modules\community\files\service\FileLocked;

/**
 * Deletes expired share links, and the nodes of those that were made to delete them when they expire
 */
class DeleteExpiredShareLinks extends CronJob
{
	public function run(CronJobSchedule $schedule): void
	{
		$expired = FileShareLink::find(['id', 'nodeId', 'deleteWhenExpired'])
			->where('expiresAt', '<=', new DateTime())
			->all();

		foreach ($expired as $link) {
			if ($link->deleteWhenExpired) {
				$node = FileNode::findById($link->nodeId);
				// the user who made the link had delete permission; the node may be protected or locked since
				if ($node && !$node->isProtected() && !$node->isLockedFor()) {
					try {
						FileNode::delete(['id' => $node->id]);
						continue;
					} catch (FileLocked $e) {
						// a file in the folder is locked: only the link goes
						ErrorHandler::logException($e);
					}
				}
			}
			FileShareLink::delete(['id' => $link->id]);
		}
	}
}
