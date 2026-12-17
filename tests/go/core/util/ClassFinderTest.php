<?php
namespace go\core\util;

use go\core\cache\None;
use PHPUnit\Framework\TestCase;

class ClassFinderTest extends TestCase
{
	/**
	 * The documentserver module has tools for the MCP server. They extend classes of the MCP module, so they're skipped
	 * when that module isn't available.
	 *
	 * Runs in another process, because this one already loaded the MCP classes.
	 */
	public function testSkipsNamespacesOfUnavailableModules(): void
	{
		$script = __DIR__ . '/fixtures/findClassesWithoutMcp.php';
		$output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off ' . escapeshellarg($script) . ' 2>&1');

		$this->assertStringNotContainsString('Loaded class', $output);
		$classes = explode("\n", $output);
		$this->assertContains('go\\modules\\community\\documentserver\\Module', $classes);
		$this->assertContains('go\\modules\\community\\documentserver\\agent\\AgentService', $classes);
		$this->assertSame([], array_values(array_filter($classes, fn($c) => str_contains($c, '\\mcp\\'))));
	}

	public function testFindsNamespacesOfAvailableModules(): void
	{
		if (!\go\modules\community\mcp\Module::get()->isAvailable()) {
			$this->markTestSkipped('The MCP server module isn\'t available');
		}

		$cache = go()->getCache();
		go()->setCache(new None());
		try {
			$finder = new ClassFinder(false);
			$finder->addNamespace('go\\modules\\community\\documentserver');
			$this->assertContains('go\\modules\\community\\documentserver\\mcp\\ReadDocument', $finder->find());
		} finally {
			go()->setCache($cache);
		}
	}
}
