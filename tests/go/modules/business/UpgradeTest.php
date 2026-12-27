<?php

namespace go\modules\business;

use go\core\db\Query;
use PHPUnit\Framework\TestCase;

/**
 * Checks that the professional modules in the upgrade data are upgraded. The upgrade disables a module that isn't
 * available and skips its updates, so without this test nobody would notice when that happens to all of them.
 *
 * Run with tools/phpunit -m upgrade. The data is in the private business repository, see tests/bootstrap.php.
 */
class UpgradeTest extends TestCase
{
	/** Modules of 26.0 that don't exist anymore */
	private const REMOVED = ['business/studio'];

	/** Modules of 26.0 with a new name, see Installer::RENAMED_MODULES */
	private const RENAMED = ['business/onlyoffice' => 'community/documentserver', 'business/mcp' => 'community/mcp'];

	/**
	 * The modules in the upgrade data
	 *
	 * @return string[] For example "business/finance", or "legacy/tickets"
	 */
	private static function modulesInDump(): array
	{
		if (TEST_INSTALL_DB !== INSTALL_UPGRADE) {
			self::markTestSkipped("Only after the upgrade of the test database");
		}
		if (!preg_match('/^INSERT INTO `core_module` VALUES(.*?);$/ms', file_get_contents(TEST_UPGRADE_DUMP), $insert)) {
			self::fail("No modules in " . TEST_UPGRADE_DUMP);
		}
		preg_match_all("/^\(\d+,'(\w+)',(?:'(\w+)'|NULL),/m", $insert[1], $rows, PREG_SET_ORDER);

		$modules = array_map(fn($row) => ($row[2] ?? 'legacy') . '/' . $row[1], $rows);
		if (!in_array('business/finance', $modules)) {
			self::markTestSkipped("The upgrade data has no professional modules");
		}
		return $modules;
	}

	/**
	 * @return array{enabled: mixed, version: mixed}|null
	 */
	private static function findModule(string $module): ?array
	{
		[$package, $name] = explode('/', $module);
		return (new Query())->select('enabled, version')->from('core_module')
			->where(['package' => $package === 'legacy' ? null : $package, 'name' => $name])->single() ?: null;
	}

	private static function countUpdates(string $module): int
	{
		[$package, $name] = explode('/', $module);
		$folder = go()->getEnvironment()->getInstallPath() . ($package === 'legacy' ? '/modules/' : '/go/modules/' . $package . '/') . $name;
		foreach (['updates.php', 'updates.inc.php'] as $file) {
			if (is_file($folder . '/install/' . $file)) {
				$updates = [];
				require($folder . '/install/' . $file);
				return array_sum(array_map('count', $updates));
			}
		}
		return 0;
	}

	public function testModulesAreStillEnabledAndAllUpdatesRan(): void
	{
		$problems = [];
		foreach (self::modulesInDump() as $module) {
			// The core has another folder, and the bootstrap disables the pwned module
			if (in_array($module, self::REMOVED) || in_array($module, ['core/core', 'community/pwned'])) {
				continue;
			}
			$module = self::RENAMED[$module] ?? $module;

			$row = self::findModule($module);
			if (!$row || !$row['enabled']) {
				$problems[] = $module . ' is ' . ($row ? 'disabled' : 'gone');
			} elseif ((int) $row['version'] !== self::countUpdates($module)) {
				$problems[] = $module . ' ran ' . $row['version'] . ' of ' . self::countUpdates($module) . ' updates';
			}
		}
		$this->assertSame([], $problems);
	}

	public function testRemovedModulesAreDisabled(): void
	{
		foreach (array_intersect(self::REMOVED, self::modulesInDump()) as $module) {
			$this->assertEmpty(self::findModule($module)['enabled'] ?? null, $module . ' is still enabled');
		}
	}
}
