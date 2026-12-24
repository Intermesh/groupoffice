<?php
namespace go\core\model;

use go\core\util\JSON;
use PHPUnit\Framework\TestCase;

/**
 * Changing the password, the e-mail address or the two factor authentication of a user requires the current password
 * of that user. The password of another account may never be accepted, also not when the username is changed in the
 * same request.
 */
class UserCurrentPasswordTest extends TestCase
{
	const VICTIM_PASSWORD = 'V1ctim!!pass';
	const ATTACKER_PASSWORD = 'Att4cker!!pass';

	private static User $victim;
	private static User $attacker;

	public static function setUpBeforeClass(): void
	{
		try {
			self::$victim = self::createUser('cpvictim', self::VICTIM_PASSWORD);
			self::$attacker = self::createUser('cpattacker', self::ATTACKER_PASSWORD);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		$ids = [];
		foreach (['victim', 'attacker'] as $prop) {
			if (isset(self::$$prop)) {
				$ids[] = self::$$prop->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
	}

	private static function createUser(string $prefix, string $password): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => $password
		]);
		if (!$user->save()) {
			throw new \Exception($user->getValidationErrorsAsString());
		}
		return $user;
	}

	private function victim(): User
	{
		return User::findById(self::$victim->id);
	}

	public function testOwnPasswordIsAccepted(): void
	{
		$victim = $this->victim();

		$this->assertTrue($victim->checkPassword(self::VICTIM_PASSWORD));
		$this->assertTrue($victim->isPasswordVerified());
	}

	public function testWrongPasswordIsRefused(): void
	{
		$victim = $this->victim();

		$this->assertFalse($victim->checkPassword(self::ATTACKER_PASSWORD));
		$this->assertNotTrue($victim->isPasswordVerified());
	}

	public function testPasswordOfOtherUserIsRefusedAfterSettingUsername(): void
	{
		$victim = $this->victim();
		$victim->username = self::$attacker->username;

		$this->assertFalse($victim->checkPassword(self::ATTACKER_PASSWORD));
		$this->assertNotTrue($victim->isPasswordVerified());
	}

	public function testOwnPasswordIsAcceptedWhileChangingUsername(): void
	{
		$victim = $this->victim();
		$victim->username = uniqid('cprenamed');

		$this->assertTrue($victim->checkPassword(self::VICTIM_PASSWORD));
	}

	/**
	 * A JMAP patch can hold the same property twice, as "username" and "/username". They are applied in order.
	 */
	public function testPatchThatSwitchesUsernameAndBack(): void
	{
		$victim = $this->victim();

		JSON::patch($victim, [
			'username' => self::$attacker->username,
			'currentPassword' => self::ATTACKER_PASSWORD,
			'/username' => self::$victim->username,
			'password' => 'N3w!!password'
		]);

		$this->assertNotTrue($victim->isPasswordVerified());

		// An administrator may change a password without the current one, so save as the user
		$authState = go()->getAuthState();
		go()->setAuthState(new \go\core\auth\TemporaryState(self::$victim->id));
		try {
			$this->assertFalse($victim->save());
		} finally {
			go()->setAuthState($authState);
		}
		$this->assertTrue($this->victim()->checkPassword(self::VICTIM_PASSWORD), "The password was changed");
	}
}
