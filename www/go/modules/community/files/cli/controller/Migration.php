<?php

namespace go\modules\community\files\cli\controller;

use go\core\Controller;
use go\core\Environment;
use go\core\http\Exception;
use go\core\util\Lock;
use go\modules\community\files\migration\Migrator;

/**
 * The migration from the old files module on the command line, see {@see Migrator}
 */
class Migration extends Controller
{
	/**
	 * Only from the command line, by an administrator
	 */
	protected function checkModulePermissions(): bool
	{
		if (!Environment::get()->isCli()) {
			throw new Exception(403, "Only on the command line");
		}
		return go()->getAuthState()->isAdmin();
	}

	/**
	 * Migrate the folders and files of the old module. A run that stops goes on where it was when it runs again.
	 *
	 * docker compose exec -u www-data groupoffice php ./www/cli.php community/files/Migration/run [--seconds=3600]
	 *
	 * @param array{seconds?: int} $params Stop after this many seconds
	 */
	public function run(array $params = []): void
	{
		$lock = new Lock('files-migration', false);
		if (!$lock->lock()) {
			echo "The migration is already running\n";
			return;
		}

		$migrator = new Migrator();
		$done = $migrator->run(isset($params['seconds']) ? (int) $params['seconds'] : null);
		echo implode("\n", $migrator->log) . "\n";
		echo ($done ? "The migration is done." : "The time was up. Run it again to continue.") . "\n\n";
		$this->status();
	}

	/**
	 * How far the migration is
	 *
	 * docker compose exec -u www-data groupoffice php ./www/cli.php community/files/Migration/status
	 */
	public function status(): void
	{
		foreach (Migrator::status() as $name => $value) {
			echo $name . ": " . ($value ?? '-') . "\n";
		}
	}

	/**
	 * Undo the migration, to start again or to go back to the old module. Only before anyone used the new module: it
	 * deletes every node of the new module.
	 *
	 * docker compose exec -u www-data groupoffice php ./www/cli.php community/files/Migration/reset --confirm=1
	 *
	 * @param array{confirm?: bool} $params
	 */
	public function reset(array $params = []): void
	{
		if (empty($params['confirm'])) {
			echo "This deletes every node of the new files module. Run it with --confirm=1.\n";
			return;
		}
		Migrator::reset();
		echo "The migration is undone.\n";
	}

	/**
	 * The users with a disk quota that the files in the new module don't fit in, with the usage in MB in the new module
	 * and as the old module counted it
	 *
	 * docker compose exec -u www-data groupoffice php ./www/cli.php community/files/Migration/overQuota
	 */
	public function overQuota(): void
	{
		$mb = fn(int $bytes) => round($bytes / 1048576, 1);
		foreach (Migrator::overQuota() as $user) {
			echo $user['id'] . "\t" . $user['username'] . "\tquota " . $mb($user['quota']) . " MB\tusage " . $mb($user['usage'])
				. " MB\twas " . $mb($user['oldUsage']) . " MB\n";
		}
	}

	/**
	 * The files that weren't migrated, because they're missing on disk or their folder wasn't migrated
	 *
	 * docker compose exec -u www-data groupoffice php ./www/cli.php community/files/Migration/missing [--limit=100]
	 *
	 * @param array{limit?: int} $params
	 */
	public function missing(array $params = []): void
	{
		foreach (Migrator::missingFiles(isset($params['limit']) ? (int) $params['limit'] : 100) as $file) {
			echo $file['id'] . "\t" . ($file['path'] ?? 'folder ' . $file['folderId'] . ' was not migrated: ' . $file['name']) . "\n";
		}
	}
}
