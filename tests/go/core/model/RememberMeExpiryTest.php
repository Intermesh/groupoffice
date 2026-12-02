<?php
namespace go\core\model;

use DateInterval;
use go\core\util\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * A remember me login must stay valid as long as it's used within its lifetime, not end a fixed time after the
 * password login.
 */
class RememberMeExpiryTest extends TestCase
{
	private static User $user;

	public static function setUpBeforeClass(): void
	{
		$name = uniqid('rememberexpiry');
		self::$user = new User();
		self::$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if (!self::$user->save()) {
			throw new \Exception(var_export(self::$user->getValidationErrors(), true));
		}

		try {
			// logging in creates the client that the remember me login belongs to
			$token = new Token();
			$token->userId = self::$user->id;
			if (!$token->setAuthenticated(false)) {
				throw new \Exception("Could not authenticate token");
			}
		} catch (\Throwable $e) {
			User::delete(['id' => self::$user->id]);
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		User::delete(['id' => self::$user->id]);
	}

	/**
	 * Create a remember me login that was created a while ago and expires soon
	 */
	private function almostExpired(): RememberMe
	{
		$rememberMe = new RememberMe();
		$rememberMe->userId = self::$user->id;
		$rememberMe->expiresAt = (new DateTime())->add(new DateInterval('PT1H'));
		$this->assertTrue($rememberMe->save(), var_export($rememberMe->getValidationErrors(), true));
		return $rememberMe;
	}

	private function expiresAt(string $id): DateTime
	{
		return new DateTime(go()->getDbConnection()->selectSingleValue('expiresAt')->from('core_auth_remember_me')->where(['id' => $id])->single());
	}

	public function testUsingRememberMeExtendsExpiry(): void
	{
		$rememberMe = $this->almostExpired();

		$verified = RememberMe::verify($rememberMe->getToken());
		$this->assertInstanceOf(RememberMe::class, $verified);

		$minimum = (new DateTime())->add(new DateInterval(RememberMe::LIFETIME))->sub(new DateInterval('PT1M'));
		$this->assertGreaterThan($minimum, $verified->expiresAt);
		$this->assertGreaterThan($minimum, $this->expiresAt($rememberMe->id), 'the new expiry is saved');

		// the new token keeps working and is extended again
		$this->assertInstanceOf(RememberMe::class, RememberMe::verify($verified->getToken()));
	}

	public function testExpiredRememberMeIsNotExtended(): void
	{
		$rememberMe = new RememberMe();
		$rememberMe->userId = self::$user->id;
		$rememberMe->expiresAt = (new DateTime())->sub(new DateInterval('PT1M'));
		$this->assertTrue($rememberMe->save());

		$this->assertFalse(RememberMe::verify($rememberMe->getToken()));
		$this->assertNull(RememberMe::findById($rememberMe->id), 'an expired remember me login is deleted');
	}
}
