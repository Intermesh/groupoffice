<?php

namespace go\core\event;

use Composer\Autoload\ClassLoader;
use go\core\Installer;
use PHPUnit\Framework\TestCase;

class ListenersTest extends TestCase
{
	/**
	 * The cache rebuild at the end of an upgrade failed on installations without a SourceGuardian loader, because the
	 * e-mail module loaded an encoded class of the MCP module in defineListeners().
	 *
	 * Runs in another process, because the bootstrap of this one already loaded every class that the listeners use.
	 */
	public function testRebuildCacheDoesNotLoadClassesOfUnavailableBusinessModules(): void
	{
		$script = __DIR__ . '/fixtures/rebuildCacheWithoutBusiness.php';
		$output = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off ' . escapeshellarg($script) . ' 2>&1');

		$this->assertSame('OK', $output);
	}

	/**
	 * When the folder of an enabled module was removed, every request failed once the listeners were rebuilt, also the
	 * upgrade that would disable the module. A release has an optimized autoloader, whose class map still points to the
	 * removed Module.php, so loading the class failed on the include instead of returning false. #1658
	 */
	public function testRebuildWithRemovedModuleFolder(): void
	{
		$name = 'removedmodule1658';
		foreach (ClassLoader::getRegisteredLoaders() as $loader) {
			$loader->addClassMap(["go\\modules\\community\\$name\\Module" => "/nonexistent/$name/Module.php"]);
		}

		$db = go()->getDbConnection();
		$db->insert('core_module', ['name' => $name, 'package' => 'community', 'version' => 0, 'enabled' => true])->execute();
		$id = (int) $db->getPDO()->lastInsertId();

		try {
			Listeners::get()->init();

			$unavailable = (new Installer())->getUnavailableModules();
			$this->assertContains($id, array_map('intval', array_column($unavailable, 'id')));
		} finally {
			$db->delete('core_module', ['id' => $id])->execute();
			go()->getCache()->delete('listeners-2');
		}
	}
}
