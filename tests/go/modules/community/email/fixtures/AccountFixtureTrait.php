<?php

namespace go\modules\community\email;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Identity;

require_once __DIR__ . '/../../../business/fixtures/ModuleRightsTrait.php';

/**
 * Users with different permissions on an e-mail account of an owner, for the permission tests of the JMAP methods
 *
 * The users are created once per class, the account and its default identity for every test. The account points to a
 * closed port, so nothing connects to a server.
 */
trait AccountFixtureTrait
{
	use \go\modules\business\ModuleRightsTrait;

	private static $authState;

	private static ?string $language = null;

	/**
	 * @var array<string, User> By role: "owner" (manage), "writer" (write), "user" ("Use account"), "delegate"
	 *   ("Delegated"), "reader" (read), "stranger" (no access) and "changer" (write and the "Change accounts" right)
	 */
	private static array $users = [];

	private ?EmailAccount $account = null;

	private ?Identity $identity = null;

	private const ACCOUNT_LEVELS = [
		'owner' => Acl::LEVEL_MANAGE,
		'writer' => Acl::LEVEL_WRITE,
		'user' => EmailAccount::LEVEL_USE,
		'delegate' => EmailAccount::LEVEL_DELEGATED,
		'reader' => Acl::LEVEL_READ,
		'stranger' => null,
		'changer' => Acl::LEVEL_WRITE,
	];

	private static function setUpUsers(): void
	{
		self::$authState = go()->getAuthState();
		// the tests check English messages, and a test before this one may have left the language of its user
		self::$language = go()->getLanguage()->setLanguage('en');
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			foreach (array_keys(self::ACCOUNT_LEVELS) as $role) {
				$name = uniqid('em' . $role);
				$user = new User();
				$user->setValues([
					'username' => $name,
					'displayName' => $name,
					'email' => $name . '@example.com',
					'password' => 'Pa55word!!xyz'
				]);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$role] = $user;
				self::grantModuleRights('community', 'email', $user, $role === 'changer' ? ['mayChangeAccounts'] : []);
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownUsers();
			throw $e;
		}
	}

	private static function tearDownUsers(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (self::$users as $user) {
			self::revokeModuleRights('community', 'email', $user);
			User::delete(['id' => $user->id]);
		}
		self::$users = [];
		go()->setAuthState(self::$authState);
		if (self::$language) {
			go()->getLanguage()->setLanguage(self::$language);
			self::$language = null;
		}
	}

	private function setUpAccount(): void
	{
		$this->actAs('admin');

		$acl = [];
		foreach (self::ACCOUNT_LEVELS as $role => $level) {
			if (isset($level)) {
				$acl[self::$users[$role]->getPersonalGroup()->id] = $level;
			}
		}

		$account = new EmailAccount();
		$account->setValues([
			'userId' => self::$users['owner']->id,
			'host' => '127.0.0.1',
			'port' => 1,
			'username' => 'owner',
			'password' => 'imap-secret',
			'smtpHost' => '127.0.0.1',
			'smtpPort' => 1,
			'smtpUsername' => 'owner',
			'smtpPassword' => 'smtp-secret',
			'acl' => $acl
		]);
		$this->assertTrue($account->save(), $account->getValidationErrorsAsString());
		$this->account = $account;

		// the default identity, as the old module creates it
		go()->getDbConnection()->insert('em_aliases', [
			'account_id' => $account->id,
			'name' => 'Owner',
			'email' => 'owner@example.com',
			'signature' => "Regards,\nOwner",
			'default' => 1
		])->execute();
		$this->identity = Identity::findById(go()->getDbConnection()->getPDO()->lastInsertId());
	}

	private function tearDownAccount(): void
	{
		$this->actAs('admin');
		if (isset($this->account->id)) {
			EmailAccount::delete(['id' => $this->account->id]);
		}
		$this->account = null;
		$this->identity = null;
		go()->setAuthState(self::$authState);
	}

	/**
	 * @param string $role A key of {@see ACCOUNT_LEVELS} or "admin"
	 */
	private function actAs(string $role): void
	{
		go()->setAuthState(new TemporaryState($role === 'admin' ? User::ID_SUPER_ADMIN : self::$users[$role]->id));
	}

	/**
	 * Set the mail client of a user, which decides whether their accounts are synced
	 */
	private static function chooseClient(string $role, string $client): void
	{
		go()->getDbConnection()->replace('email_user_settings', ['userId' => self::$users[$role]->id, 'mailClient' => $client])->execute();
	}

	/**
	 * Remove the access of a user to the account, as an administrator
	 */
	private function revokeAccess(string $role): void
	{
		$current = go()->getAuthState();
		$this->actAs('admin');
		$acl = \go\core\model\Acl::findById($this->account->getAclId());
		$acl->removeGroup(self::$users[$role]->getPersonalGroup()->id);
		$this->assertTrue($acl->save());
		go()->setAuthState($current);
	}

	/**
	 * Assert the error type of an update, create or destroy that wasn't done
	 *
	 * @param array $result The result of the set method
	 * @param string $key "notUpdated", "notCreated" or "notDestroyed"
	 * @param string $id
	 * @param string $type eg. "forbidden" or "notFound"
	 */
	private function assertSetError(array $result, string $key, string $id, string $type): void
	{
		$this->assertArrayHasKey($id, $result[$key] ?? [], $key . ' should have ' . $id . ': ' . var_export($result, true));
		$this->assertSame($type, $result[$key][$id]->type ?? null);
	}
}
