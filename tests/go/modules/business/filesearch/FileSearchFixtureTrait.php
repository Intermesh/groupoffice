<?php

namespace go\modules\business\filesearch;

use go\core\model\Module as ModuleModel;
use go\core\orm\Entity;
use go\modules\business\license\model\License;
use go\modules\community\files\mcp\FilesToolProvider;
use go\modules\community\files\model\FileNode;

/**
 * Installs the module, with a license that isn't saved
 */
trait FileSearchFixtureTrait
{
	private static bool $moduleAdded = false;
	private static ?string $oldLicense = null;

	private static function installFileSearch(): void
	{
		self::$oldLicense = go()->getSettings()->license;
		self::setLicense();
		if (!ModuleModel::findByName('business', 'filesearch', null)) {
			Module::get()->install();
			self::$moduleAdded = true;
			// installing reads the settings again
			self::setLicense();
		}
		// the filters of an entity are made once
		self::forgetFilters();
		// without a license the listeners weren't loaded
		FileNode::on(FileNode::EVENT_FILTER, Module::class, 'onFilter');
		FileNode::on(FileNode::EVENT_TEXT_FILTER, Module::class, 'onTextFilter');
		FilesToolProvider::on(FilesToolProvider::EVENT_TOOLS, Module::class, 'onMcpTools');
	}

	private static function setLicense(): void
	{
		go()->getSettings()->license = License::create('localhost', [
			'groupoffice-pro' => ['expiresAt' => null, 'version' => go()->getMajorVersion()]
		]);
	}

	private static function uninstallFileSearch(): void
	{
		if (self::$moduleAdded) {
			Module::get()->uninstall();
			self::$moduleAdded = false;
		}
		go()->getSettings()->license = self::$oldLicense;
		\go\core\event\Listeners::get()->init();
		self::forgetFilters();
	}

	private static function forgetFilters(): void
	{
		$property = new \ReflectionProperty(Entity::class, 'filters');
		$filters = $property->getValue();
		unset($filters[FileNode::class]);
		$property->setValue(null, $filters);
	}
}
