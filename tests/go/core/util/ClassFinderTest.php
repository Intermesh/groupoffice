<?php
namespace go\core\util;

use go\core\cache\None;
use PHPUnit\Framework\TestCase;

class ClassFinderTest extends TestCase
{
	/**
	 * The documentserver module is a community module with tools for the MCP server, which is a business module. Its
	 * tools extend encoded classes, which end PHP when they're loaded without a SourceGuardian loader.
	 *
	 * Runs in another process, because this one already loaded the business classes.
	 */
	public function testSkipsNamespacesOfUnavailableModules(): void
	{
		$script = __DIR__ . '/fixtures/findClassesWithoutBusiness.php';
		$output = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' -d xdebug.mode=off ' . escapeshellarg($script) . ' 2>&1');

		$this->assertStringNotContainsString('Loaded encoded class', $output);
		$classes = explode("\n", $output);
		$this->assertContains('go\\modules\\community\\documentserver\\Module', $classes);
		$this->assertContains('go\\modules\\community\\documentserver\\agent\\AgentService', $classes);
		$this->assertSame([], array_values(array_filter($classes, fn($c) => str_contains($c, '\\mcp\\'))));
	}

	public function testFindsNamespacesOfAvailableModules(): void
	{
		if (!class_exists(\go\modules\business\mcp\Module::class) || !\go\modules\business\mcp\Module::get()->isAvailable()) {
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
