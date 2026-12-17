<?php
/**
 * Finds the classes of the documentserver module like an installation where the MCP server module isn't available, for
 * {@see \go\core\util\ClassFinderTest}. Prints the classes, one per line.
 *
 * Loading a class of the MCP module, other than its Module class, ends PHP, so the test sees it.
 */

require __DIR__ . '/../../../../../www/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'go\\modules\\community\\mcp\\') && $class !== 'go\\modules\\community\\mcp\\Module') {
		echo "Loaded class $class of the unavailable MCP module";
		exit(1);
	}
}, true, true);

(new ReflectionProperty(\go\core\Module::class, 'allowedModules'))->setValue(null, ['core/*', 'community/documentserver', 'legacy/*']);

ob_start();
require __DIR__ . '/../../../../bootstrap-none.php';
ob_end_clean();

go()->setCache(new \go\core\cache\None());
$finder = new \go\core\util\ClassFinder(false);
$finder->addNamespace('go\\modules\\community\\documentserver');
echo implode("\n", $finder->find());
