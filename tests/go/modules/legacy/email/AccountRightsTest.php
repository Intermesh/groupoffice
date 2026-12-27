<?php

namespace go\modules\legacy\email;

use go\core\auth\TemporaryState;
use go\core\controller\Module as ModuleController;
use go\core\model\Module;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Email\Controller\AccountController;
use GO\Email\Model\Account;
use PHPUnit\Framework\TestCase;

/**
 * The "Change accounts" right of the e-mail module allows creating e-mail accounts and changing their server settings.
 * It doesn't allow changing the settings and permissions of the module, which need "Manage".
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

		// Saving the first account registers its entity type, which rebuilds the entity type cache. Entities keep their
		// old entity type with a stale modseq, so later tests would get a JMAP state that doesn't change.
		\go\core\orm\Entity::clearCache();
	}

	protected function tearDown(): void
	{
		if($this->account) {
			$this->actAs(User::ID_SUPER_ADMIN);
			$ignoreAcl = \GO::$ignoreAclPermissions;
			\GO::$ignoreAclPermissions = true;
			$this->account->delete(true);
			\GO::$ignoreAclPermissions = $ignoreAcl;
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

	/**
	 * An account of the user, created by the administrator. The user manages it through its ACL.
	 */
	private function createOwnAccount(): Account
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$account = $this->newAccount();
		$this->assertTrue($account->save(), var_export($account->getValidationErrors(), true));
		$account->addAlias(self::$user->email, 'Before');
		$this->account = $account;
		return $account;
	}

	/**
	 * Submit the account dialog like the client does, with the fields of the Server tab
	 */
	private function submit(Account $account): array
	{
		$this->actAs(self::$user->id);
		$method = new \ReflectionMethod(AccountController::class, 'actionSubmit');
		ob_start();
		try {
			return $method->invoke(new AccountController(), [
				'id' => $account->id,
				'name' => 'After',
				'signature' => '',
				'signature_below_reply' => 1,
				'smtp_host' => 'smtp.example.com',
				'smtp_port' => 2525,
			]);
		} finally {
			ob_end_clean();
		}
	}

	public function testUserWithoutChangeAccountsMayNotChangeServerSettings(): void
	{
		$this->grant([]);
		$account = $this->createOwnAccount();

		$response = $this->submit($account);
		$this->assertTrue($response['success'], var_export($response, true));

		$account = Account::model()->findByPk($account->id);
		$this->assertSame('127.0.0.1', $account->smtp_host);
		$this->assertEquals(1, $account->smtp_port);
		// other settings are saved
		$this->assertEquals(1, $account->signature_below_reply);
		$this->assertSame('After', $account->getDefaultAlias()->name);
	}

	public function testUserWithChangeAccountsMayChangeServerSettings(): void
	{
		$this->grant(['mayChangeAccounts']);
		$account = $this->createOwnAccount();

		$response = $this->submit($account);
		$this->assertTrue($response['success'], var_export($response, true));

		$account = Account::model()->findByPk($account->id);
		$this->assertSame('smtp.example.com', $account->smtp_host);
		$this->assertEquals(2525, $account->smtp_port);
	}

	private function invokeAction(string $controllerClass, string $action, array $params)
	{
		$this->actAs(self::$user->id);
		\GO::request()->get['security_token'] = '';
		$method = new \ReflectionMethod($controllerClass, $action);
		ob_start();
		try {
			return $method->invoke(new $controllerClass(), $params);
		} finally {
			ob_end_clean();
		}
	}

	private function batchEdit(Account $account): void
	{
		$this->invokeAction(\GO\Core\Controller\BatchEditController::class, 'actionSubmit', [
			'model_name' => Account::class,
			'keys' => json_encode([$account->id]),
			'data' => json_encode([
				['name' => 'smtp_host', 'value' => 'smtp.example.com', 'mergeable' => false, 'replace' => true],
				['name' => 'signature_below_reply', 'value' => 1, 'mergeable' => false, 'replace' => true],
			])
		]);
	}

	public function testBatchEditWithoutChangeAccountsLeavesServerSettings(): void
	{
		$this->grant([]);
		$account = $this->createOwnAccount();

		$this->batchEdit($account);

		$account = Account::model()->findByPk($account->id);
		$this->assertSame('127.0.0.1', $account->smtp_host);
		// other settings are saved
		$this->assertEquals(1, $account->signature_below_reply);
	}

	public function testBatchEditWithChangeAccountsChangesServerSettings(): void
	{
		$this->grant(['mayChangeAccounts']);
		$account = $this->createOwnAccount();

		$this->batchEdit($account);

		$this->assertSame('smtp.example.com', Account::model()->findByPk($account->id)->smtp_host);
	}

	/**
	 * With $config['email_disable_aliases'] only users with the right may add or delete aliases and change addresses
	 */
	public function testDisabledAliasesWithoutChangeAccounts(): void
	{
		$this->grant([]);
		$account = $this->createOwnAccount();
		$alias = $account->getDefaultAlias();
		$old = \GO::config()->email_disable_aliases;
		\GO::config()->email_disable_aliases = true;
		try {
			// The account dialog still saves the name, but not the address
			$this->invokeAction(AccountController::class, 'actionSubmit', [
				'id' => $account->id, 'name' => 'After', 'signature' => '', 'email' => 'other@example.com'
			]);
			$stored = Account::model()->findByPk($account->id)->getDefaultAlias();
			$this->assertSame('After', $stored->name);
			$this->assertSame(self::$user->email, $stored->email);

			$this->invokeAction(\GO\Email\Controller\AliasController::class, 'actionSubmit', [
				'id' => $alias->id, 'name' => 'Again', 'email' => 'other@example.com'
			]);
			$stored = Account::model()->findByPk($account->id)->getDefaultAlias();
			$this->assertSame('Again', $stored->name);
			$this->assertSame(self::$user->email, $stored->email);

			try {
				$this->invokeAction(\GO\Email\Controller\AliasController::class, 'actionSubmit', [
					'account_id' => $account->id, 'name' => 'New', 'email' => 'new@example.com'
				]);
				$this->fail('A new alias was allowed');
			} catch (\GO\Base\Exception\AccessDenied $e) {
			}

			try {
				$this->invokeAction(\GO\Email\Controller\AliasController::class, 'actionDelete', ['id' => $alias->id]);
				$this->fail('Deleting an alias was allowed');
			} catch (\GO\Base\Exception\AccessDenied $e) {
			}
			$this->assertNotEmpty(Account::model()->findByPk($account->id)->getDefaultAlias());
		} finally {
			\GO::config()->email_disable_aliases = $old;
		}
	}

	public function testAliasesAreFreeWhenNotDisabled(): void
	{
		$this->grant([]);
		$account = $this->createOwnAccount();

		$this->invokeAction(\GO\Email\Controller\AliasController::class, 'actionSubmit', [
			'account_id' => $account->id, 'name' => 'New', 'email' => 'new@example.com'
		]);

		$this->assertNotEmpty(\GO\Email\Model\Alias::model()->findSingleByAttributes(['account_id' => $account->id, 'email' => 'new@example.com']));
	}

	/**
	 * Without the right, posting the id of an ACL the user manages must not skip the check for new accounts
	 */
	public function testUserWithoutChangeAccountsMayNotCreateAccountWithOwnAcl(): void
	{
		$this->grant([]);

		$this->actAs(User::ID_SUPER_ADMIN);
		$acl = new \go\core\model\Acl();
		$acl->ownedBy = self::$user->id;
		$acl->usedIn = 'em_accounts.acl_id';
		$acl->addGroup(self::$user->getPersonalGroup()->id, \go\core\model\Acl::LEVEL_MANAGE);
		$this->assertTrue($acl->save());

		$this->actAs(self::$user->id);
		$method = new \ReflectionMethod(AccountController::class, 'actionSubmit');
		ob_start();
		try {
			$method->invoke(new AccountController(), [
				'acl_id' => $acl->id,
				'name' => 'Forged',
				'email' => 'forged@example.com',
				'signature' => '',
				'host' => '127.0.0.1',
				'port' => 1,
				'username' => 'forged',
				'password' => 'secret',
				'smtp_host' => '127.0.0.1',
				'smtp_port' => 1,
			]);
			$this->fail('The account was created');
		} catch (AccessDenied $e) {
			$this->assertTrue(true);
		} finally {
			ob_end_clean();
			$this->actAs(User::ID_SUPER_ADMIN);
			$ignoreAcl = \GO::$ignoreAclPermissions;
			\GO::$ignoreAclPermissions = true;
			foreach(Account::model()->findByAttribute('acl_id', $acl->id) as $account) {
				$account->delete(true);
			}
			\GO::$ignoreAclPermissions = $ignoreAcl;
			\go\core\model\Acl::delete(['id' => $acl->id]);
		}
	}
}
