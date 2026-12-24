<?php

namespace go\modules\business\filesearch;

use go\core\model\Module as ModuleModel;
use go\modules\business\filesearch\model\Settings;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/FileSearchFixtureTrait.php';

/**
 * The upgrade replaces the old filesearch module where it's enabled
 */
class UpgradeTest extends TestCase
{
	use FileSearchFixtureTrait;

	protected function setUp(): void
	{
		self::installFileSearch();
		if (self::legacyEnabled() !== null) {
			$this->markTestSkipped('The old module is installed');
		}
		Module::get()->uninstall();
		self::setLicense();
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('core_module', ['name' => 'filesearch', 'package' => null])->execute();
		if (!self::$moduleAdded && !self::module()) {
			Module::get()->install();
		}
		self::$moduleAdded = self::$moduleAdded && self::module() !== null;
		self::uninstallFileSearch();
	}

	private static function module(): ?ModuleModel
	{
		return ModuleModel::findByName('business', 'filesearch', null);
	}

	private static function addLegacy(bool $enabled): void
	{
		$db = go()->getDbConnection();
		$db->insert('core_module', ['name' => 'filesearch', 'package' => null, 'version' => 0, 'enabled' => $enabled])->execute();
		$db->insert('core_permission', ['moduleId' => $db->getPDO()->lastInsertId(), 'groupId' => \go\core\model\Group::ID_ADMINS, 'rights' => 2])->execute();
	}

	private static function legacyEnabled(): ?bool
	{
		$enabled = go()->getDbConnection()->selectSingleValue('enabled')->from('core_module')->where(['name' => 'filesearch', 'package' => null])->single();
		return $enabled === false || $enabled === null ? null : (bool) $enabled;
	}

	public function testReplacesTheOldModule(): void
	{
		self::addLegacy(true);
		$this->assertTrue(Module::replaceLegacy());
		$this->assertTrue(self::module()->enabled);
		$this->assertSame([\go\core\model\Group::ID_ADMINS], array_keys(self::module()->permissions), 'The same groups');
		$this->assertFalse(self::legacyEnabled());
		$this->assertFalse(Module::replaceLegacy(), 'Once');
	}

	public function testADisabledModuleIsNotReplaced(): void
	{
		self::addLegacy(false);
		$this->assertFalse(Module::replaceLegacy());
		$this->assertNull(self::module());
	}

	public function testWithoutLicenseNothingChanges(): void
	{
		self::addLegacy(true);
		go()->getSettings()->license = null;
		$this->assertFalse(Module::replaceLegacy());
		$this->assertTrue(self::legacyEnabled());
	}

	public function testConfigOfTheOldModule(): void
	{
		Module::get()->install();
		$settings = (clone Settings::get())->setLegacyConfig([
			'filesearch_ocr_extensions' => ['png', 'jpg'], 'filesearch_tesseract_lang' => 'nld+eng', 'fileindex_maxsize' => 20 * 1024 * 1024
		]);
		$this->assertFalse($settings->ocrScans);
		$this->assertTrue($settings->ocrImages);
		$this->assertSame('nld+eng', $settings->ocrLanguages);
		$this->assertSame(20, $settings->maxFileSize);
	}
}
