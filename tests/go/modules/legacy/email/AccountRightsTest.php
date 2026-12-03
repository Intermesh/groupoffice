<?php

namespace go\modules\legacy\email;

use go\core\auth\TemporaryState;
use go\core\controller\Module as ModuleController;
use go\core\model\Module;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Email\Model\Account;
use PHPUnit\Framework\TestCase;

/**
 * The "Change accounts" right of the e-mail module allows creating e-mail accounts. It doesn't allow changing the
 * settings and permissions of the module, which need "Manage".
 */
class AccountRightsTest extends TestCase
{
	private static $authState;
	private static bool $disableModelCache;
	private static User $user;
	private static Module $module;
	private ?Account $account = null;

	public static function setUpBeforeClass(): void
	{
		if(!\GO::modules()->isInstalled('email')) {
			self::markTestSkipped('The email module is required');
		}

		self::$authState = go()->getAuthState();
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		self::$module = Module::findByName('legacy', 'email');

		$name = uniqid('emrights');
		self::$user = new User();
		self::$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if(!self::$user->save()) {
			throw new \Exception(var_export(self::$user->getValidationErrors(), true));
		}
	}

	public static function tearDownAfterClass(): void
	{
		if(isset(self::$user)) {
			go()->getDbConnection()->delete('core_permission', ['moduleId' => self::$module->id, 'groupId' => self::$user->getPersonalGroup()->id])->execute();
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			User::delete(['id' => self::$user->id]);
		}
		self::resetRightsCache();
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$disableModelCache = self::$disableModelCache;
	}

	protected function tearDown(): void
	{
		if($this->account) {
			$this->actAs(User::ID_SUPER_ADMIN);
			\GO::$ignoreAclPermissions = true;
			$this->account->delete(true);
			\GO::$ignoreAclPermissions = false;
			$this->account = null;
		}
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
	}

	private static function resetRightsCache(): void
	{
		(new \ReflectionProperty(Module::class, 'userRightsCache'))->setValue(null, []);
	}

	/**
	 * Store the rights for the personal group of the user, like the system settings do
	 *
	 * @param string[] $rights
	 */
	private function grant(array $rights): void
	{
		$bits = 0;
		foreach(self::$module->module()->getRights() as $name => $bit) {
			if(in_array($name, $rights)) {
				$bits |= $bit;
			}
		}
		$groupId = self::$user->getPersonalGroup()->id;
		go()->getDbConnection()->delete('core_permission', ['moduleId' => self::$module->id, 'groupId' => $groupId])->execute();
		go()->getDbConnection()->insert('core_permission', ['moduleId' => self::$module->id, 'groupId' => $groupId, 'rights' => $bits])->execute();
		self::resetRightsCache();
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function newAccount(): Account
	{
		$account = new Account();
		$account->user_id = self::$user->id;
		$account->host = '127.0.0.1';
		$account->port = 1;
		$account->imap_encryption = '';
		$account->smtp_encryption = '';
		$account->username = 'someone';
		$account->password = 'secret';
		$account->smtp_host = '127.0.0.1';
		$account->smtp_port = 1;
		$account->checkImapConnectionOnSave = false;
		return $account;
	}

	public function testUserWithChangeAccountsMayCreateAccount(): void
	{
		$this->grant(['mayChangeAccounts']);
		$this->actAs(self::$user->id);

		$this->assertTrue(Module::findByName('legacy', 'email')->getUserRights()->mayChangeAccounts);
		$this->assertEmpty(Module::findByName('legacy', 'email')->getUserRights()->mayManage);

		$account = $this->newAccount();
		$this->assertTrue($account->save(), var_export($account->getValidationErrors(), true));
		$this->account = $account;
	}

	public static function rightsWithoutChangeAccounts(): array
	{
		return [
			'module access only' => [[]],
			'manage' => [['mayManage']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('rightsWithoutChangeAccounts')]
	public function testUserWithoutChangeAccountsMayNotCreateAccount(array $rights): void
	{
		$this->grant($rights);
		$this->actAs(self::$user->id);

		$account = $this->newAccount();
		try {
			$account->save();
			$this->account = $account;
			$this->fail('The account was created');
		} catch (AccessDenied $e) {
			$this->assertTrue($account->isNew);
		}
	}

	public function testUserWithChangeAccountsMayNotChangeModulePermissions(): void
	{
		$this->grant(['mayChangeAccounts']);
		$groupId = self::$user->getPersonalGroup()->id;
		$this->actAs(self::$user->id);

		$result = (new ModuleController())->set(['update' => [self::$module->id => [
			'permissions' => [$groupId => ['rights' => ['mayManage' => true, 'mayChangeAccounts' => true]]]
		]]])->getArray();

		$this->assertSame('forbidden', $result['notUpdated'][self::$module->id]->type ?? null);
		$this->assertSame(2, (int) go()->getDbConnection()->selectSingleValue('rights')->from('core_permission')
			->where(['moduleId' => self::$module->id, 'groupId' => $groupId])->single());
	}
}
