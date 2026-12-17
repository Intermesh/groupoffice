<?php

namespace go\modules\community\files;

use go\core\model\Module as ModuleModel;
use PHPUnit\Framework\TestCase;

/**
 * community/files is installed next to the old files module, which depends on it. The modules have the same name, so
 * lookups by name only must still find the old module.
 */
class ModuleTest extends TestCase
{
	public function testBothModulesAreInstalled(): void
	{
		$this->assertNotNull(ModuleModel::findByName('community', 'files'));
		$this->assertNotNull(ModuleModel::findByName('legacy', 'files'));
		$this->assertContains('community/files', \GO\Files\FilesModule::get()->depends());
	}

	public function testOldModuleIsFoundByName(): void
	{
		// A new collection, because GO::modules() caches the modules it found
		$modules = new \GO\Base\ModuleCollection();
		$this->assertNotFalse($modules->files);
		$this->assertNull($modules->files->package, 'GO::modules() returns the old module');
		$this->assertSame('GO\\Files\\FilesModule', get_class($modules->files->moduleManager));

		$this->assertNotFalse($modules->isInstalled('files'));
		$this->assertNull($modules->isInstalled('files')->package);
	}

	public function testOldModuleFoundByNameWhenNewModuleHasLowerId(): void
	{
		$db = go()->getDbConnection();
		$legacyId = (int) $db->selectSingleValue('id')->from('core_module')->where(['name' => 'files', 'package' => null])->single();
		$newId = (int) $db->selectSingleValue('id')->from('core_module')->where(['name' => 'files', 'package' => 'community'])->single();

		// The lookup must not depend on which of the two rows the database returns first
		$this->assertNotSame($legacyId, $newId);
		$modules = new \GO\Base\ModuleCollection();
		$this->assertSame($legacyId, (int) $modules->files->id);
	}

	public function testNewModuleIsAllowedWithTheOldOne(): void
	{
		$this->assertTrue(\go\core\Module::isAllowed('files', 'community', ['files']));
		$this->assertTrue(\go\core\Module::isAllowed('files', 'community', ['legacy/files']));
		$this->assertFalse(\go\core\Module::isAllowed('files', 'community', ['notes']));
	}
}
