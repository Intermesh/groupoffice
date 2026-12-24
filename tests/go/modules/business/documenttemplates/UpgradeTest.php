<?php

namespace go\modules\business\documenttemplates;

use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\modules\business\license\model\License;
use go\modules\community\files\model\FileTemplate;
use PHPUnit\Framework\TestCase;

/**
 * The upgrade installs this module where the old documenttemplates module is enabled
 */
class UpgradeTest extends TestCase
{
	private bool $wasInstalled;
	/** @var int[] */
	private array $templateIds;
	private ?string $license;
	/** The old module needs a license too, so it isn't installed in the tests */
	private bool $legacyAdded = false;

	protected function setUp(): void
	{
		// the update tells what it does
		$this->expectOutputRegex('//');
		$db = go()->getDbConnection();
		if (!$this->legacyId()) {
			$db->insert('core_module', ['name' => 'documenttemplates', 'package' => null, 'version' => 0, 'enabled' => true])->execute();
			$db->insert('core_permission', ['moduleId' => $this->legacyId(), 'groupId' => Group::ID_ADMINS, 'rights' => 0])->execute();
			$this->legacyAdded = true;
		}
		$this->license = go()->getSettings()->license;
		$this->templateIds = FileTemplate::find(['id'])->selectSingleValue('template.id')->all();
		$this->wasInstalled = $this->module() !== null;
		if ($this->wasInstalled) {
			Module::get()->uninstall();
		}
		// The tests have no license. It's not saved.
		go()->getSettings()->license = License::create('localhost', [
			'groupoffice-pro' => ['expiresAt' => null, 'version' => go()->getMajorVersion()]
		]);
	}

	protected function tearDown(): void
	{
		if ($this->legacyAdded) {
			// its permissions go with it
			go()->getDbConnection()->delete('core_module', ['id' => $this->legacyId()])->execute();
		} else {
			$this->setLegacyEnabled(true);
		}
		$installed = $this->module() !== null;
		if ($installed && !$this->wasInstalled) {
			Module::get()->uninstall();
		} elseif (!$installed && $this->wasInstalled) {
			Module::get()->install();
		}
		$new = array_diff(FileTemplate::find(['id'])->selectSingleValue('template.id')->all(), $this->templateIds);
		if ($new && !$this->wasInstalled) {
			FileTemplate::delete(['id' => $new]);
		}
		go()->getSettings()->license = $this->license;
	}

	private function module(): ?ModuleModel
	{
		return ModuleModel::findByName('business', 'documenttemplates', null);
	}

	private function setLegacyEnabled(bool $enabled): void
	{
		go()->getDbConnection()->update('core_module', ['enabled' => $enabled], ['id' => $this->legacyId()])->execute();
	}

	private function legacyId(): int
	{
		return (int) go()->getDbConnection()->selectSingleValue('id')->from('core_module')
			->where(['package' => null, 'name' => 'documenttemplates'])->single();
	}

	private function runUpdate(): void
	{
		$updates = [];
		require go()->getEnvironment()->getInstallFolder()->getFile('modules/documenttemplates/install/updates.php')->getPath();
		foreach ($updates['202612241000'] as $update) {
			$update();
		}
	}

	/**
	 * @return int[]
	 */
	private function groupIds(int $moduleId): array
	{
		return go()->getDbConnection()->selectSingleValue('groupId')->from('core_permission')
			->where(['moduleId' => $moduleId])->orderBy(['groupId' => 'ASC'])->all();
	}

	public function testInstallsWithTheGroupsOfTheOldModule(): void
	{
		$this->runUpdate();

		$module = ModuleModel::findByName('business', 'documenttemplates');
		$this->assertNotNull($module);
		$this->assertContainsEquals(Group::ID_ADMINS, $this->groupIds($this->legacyId()));
		$this->assertSame($this->groupIds($this->legacyId()), $this->groupIds((int) $module->id));

		// a run that's repeated after a failed upgrade
		$this->runUpdate();
		$this->assertSame($module->id, ModuleModel::findByName('business', 'documenttemplates')->id);
	}

	public function testNotInstalledWithoutALicense(): void
	{
		go()->getSettings()->license = null;
		$this->runUpdate();
		$this->assertNull($this->module());
	}

	public function testNotInstalledWhenTheOldModuleIsDisabled(): void
	{
		$this->setLegacyEnabled(false);
		$this->runUpdate();
		$this->assertNull($this->module());
	}
}
