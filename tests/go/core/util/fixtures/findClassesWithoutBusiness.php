<?php
/**
 * Finds the classes of the documentserver module like an installation where the business modules can't be loaded, for
 * {@see \go\core\util\ClassFinderTest}. Prints the classes, one per line.
 *
 * Simulated like in ../../event/fixtures/rebuildCacheWithoutBusiness.php, except that loading a business class ends
 * PHP, like an encoded file without a SourceGuardian loader does. ClassFinder catches exceptions of classes that can't
 * be loaded.
 */

require __DIR__ . '/../../../../../www/vendor/autoload.php';

spl_autoload_register(static function (string $class): void {
	if (str_starts_with($class, 'go\\modules\\business\\') && !str_ends_with($class, '\\Module')
		&& !str_starts_with($class, 'go\\modules\\business\\license\\')) {
		echo "Loaded encoded class $class of an unavailable business module";
		exit(1);
	}
}, true, true);

(new ReflectionProperty(\go\core\Module::class, 'allowedModules'))->setValue(null, ['core/*', 'community/*', 'legacy/*']);

ob_start();
require __DIR__ . '/../../../../bootstrap-none.php';
ob_end_clean();

go()->setCache(new \go\core\cache\None());
$finder = new \go\core\util\ClassFinder(false);
$finder->addNamespace('go\\modules\\community\\documentserver');
echo implode("\n", $finder->find());
