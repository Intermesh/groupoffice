<?php

namespace go\modules\community\email\cli\controller;

use go\core\Controller;
use go\core\exception\NotFound;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\sync\AccountSync;

/**
 * Sync the index of e-mail accounts on the command line
 */
final class Sync extends Controller
{
	/**
	 * Sync one account and enable it for the cron job
	 *
	 * ./cli.php community/email/Sync/account --id=<accountId> [--timeLimit=<seconds>]
	 *
	 * A failing account is tried again at once: the command resets its sync state first.
	 *
	 * @param array{id: string|int, timeLimit?: string|int} $params
	 * @throws NotFound
	 */
	public function account(array $params): void
	{
		$account = EmailAccount::findById((string) ($params['id'] ?? ''));
		if (!$account) {
			throw new NotFound("E-mail account not found");
		}

		AccountSync::enable((int) $account->id);
		AccountSync::reset((int) $account->id);

		$start = microtime(true);
		$complete = (new AccountSync($account))->run((float) ($params['timeLimit'] ?? 600));
		$state = AccountSync::findState((int) $account->id);

		echo ($complete ? "Complete" : "Not complete") . " in " . round(microtime(true) - $start, 1) . "s. Status: "
			. $state['status'] . (isset($state['lastError']) ? ", error: " . $state['lastError'] : '') . "\n";
	}

	/**
	 * Sync the accounts that are due, for about a minute. The cron job starts this in the background every minute.
	 *
	 * ./cli.php community/email/Sync/due [--timeLimit=<seconds>]
	 *
	 * @param array{timeLimit?: string|int} $params
	 */
	public function due(array $params): void
	{
		$count = AccountSync::syncDue((float) ($params['timeLimit'] ?? AccountSync::DUE_TIME_LIMIT));
		go()->debug("Synced " . $count . " e-mail accounts");
	}
}
