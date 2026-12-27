<?php

namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\controller\User as UserController;
use go\core\TemplateParser;
use PHPUnit\Framework\TestCase;

/**
 * Users can see each other, but the recovery address is only for the user and those who manage users
 */
class UserPrivatePropertiesTest extends TestCase
{
	private static $authState;
	private static ?User $user = null;
	private static ?User $other = null;

	private const RECOVERY = 'private-address@example.org';

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			self::$user = self::createUser('privuser');
			self::$other = self::createUser('privother');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach ([self::$user, self::$other] as $user) {
			if ($user) {
				User::delete(['id' => $user->id]);
			}
		}
		self::$user = self::$other = null;
		go()->setAuthState(self::$authState);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'recoveryEmail' => self::RECOVERY, 'password' => 'Pa55word!!xyz']);
		if (!$user->save()) {
			throw new \Exception($user->getValidationErrorsAsString());
		}
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private function recoveryEmail(int $actingUserId): ?string
	{
		self::actAs($actingUserId);
		$result = json_decode(json_encode((new UserController())->get(['ids' => [self::$user->id]])->getArray()), true);
		$this->assertSame(self::$user->username, $result['list'][0]['username'] ?? null);
		return $result['list'][0]['recoveryEmail'];
	}

	public function testOtherUsersDontSeeTheRecoveryAddress(): void
	{
		$this->assertNull($this->recoveryEmail(self::$other->id));
	}

	public function testTheUserAndAdministratorsSeeTheRecoveryAddress(): void
	{
		$this->assertSame(self::RECOVERY, $this->recoveryEmail(self::$user->id));
		$this->assertSame(self::RECOVERY, $this->recoveryEmail(User::ID_SUPER_ADMIN));
	}

	public function testTemplatesDontShowTheRecoveryAddress(): void
	{
		$tpl = '[assign u = id | entity:User]{{u.username}},{{u.recoveryEmail}},{{u | prop:recoveryEmail}}';

		self::actAs(self::$other->id);
		$this->assertSame(self::$user->username . ',,', (new TemplateParser())->addModel('id', self::$user->id)->parse($tpl));

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertStringContainsString(self::RECOVERY, (new TemplateParser())->addModel('id', self::$user->id)->parse($tpl));
	}

	/**
	 * Everybody who may see the user can read its history. With the recovery hash they could set a new password.
	 */
	public function testHistoryMasksRecoveryAddressAndHash(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$user = User::findById(self::$user->id);
		$user->recoveryEmail = 'new-address@example.org';
		(new \ReflectionProperty(User::class, 'recoveryHash'))->setValue($user, 'secrethash');

		$log = $user->historyLog();

		$this->assertSame(['MASKED', 'MASKED'], [$log['recoveryEmail'][0], $log['recoveryEmail'][1]]);
		$this->assertArrayHasKey('recoveryHash', $log);
		$this->assertStringNotContainsString('secrethash', json_encode($log));
	}
}
