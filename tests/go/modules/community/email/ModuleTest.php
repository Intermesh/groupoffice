<?php

namespace go\modules\community\email;

use go\core\auth\TemporaryState;
use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\core\model\Permission;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * The "Change accounts" right only exists in community/email, which owns the accounts; the old module uses it too. The
 * modules have the same name, so the old module must still be found by name.
 */
class ModuleTest extends TestCase
{
	private $authState;

	private ?Group $group = null;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->group = new Group();
		$this->group->name = uniqid('emrights');
		$this->assertTrue($this->group->save());
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset($this->group->id)) {
			$legacy = ModuleModel::findByName('legacy', 'email');
			unset($legacy->permissions[$this->group->id]);
			$legacy->save();
			Group::delete(['id' => $this->group->id]);
		}
		go()->setAuthState($this->authState);
	}

	private function rightsOf(string $package): ?int
	{
		$moduleId = ModuleModel::findByName($package, 'email')->id;
		$rights = go()->getDbConnection()->selectSingleValue('rights')->from('core_permission')
			->where(['moduleId' => $moduleId, 'groupId' => $this->group->id])->single();
		return $rights === null || $rights === false ? null : (int) $rights;
	}

	public function testOnlyThisModuleHasTheChangeAccountsRight(): void
	{
		$this->assertArrayHasKey('mayChangeAccounts', ModuleModel::findByName('community', 'email')->module()->getRights());
		$this->assertArrayNotHasKey('mayChangeAccounts', ModuleModel::findByName('legacy', 'email')->module()->getRights());
	}

	public function testPermissionsOfOldModuleAreNotCopiedAfterInstall(): void
	{
		$legacy = ModuleModel::findByName('legacy', 'email');
		$legacy->permissions[$this->group->id] = (new Permission($legacy))->setRights(['mayManage' => true]);
		$this->assertTrue($legacy->save(), $legacy->getValidationErrorsAsString());

		$this->assertSame(1, $this->rightsOf('legacy'));
		$this->assertNull($this->rightsOf('community'), 'the rights of the modules are separate');
	}

	public function testOldModuleIsFoundByName(): void
	{
		$this->assertNotNull(ModuleModel::findByName('community', 'email'));

		// A new collection, because GO::modules() caches the modules it found. On a fresh install community/email is
		// installed first, so it has the lowest id.
		$modules = new \GO\Base\ModuleCollection();
		$this->assertNotFalse($modules->email);
		$this->assertNull($modules->email->package, 'GO::modules() returns the old module');
		$this->assertSame('GO\\Email\\EmailModule', get_class($modules->email->moduleManager));
	}
}
