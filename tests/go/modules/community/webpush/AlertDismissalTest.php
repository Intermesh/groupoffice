<?php
namespace go\modules\community\webpush;

use go\core\auth\TemporaryState;
use go\core\model\Alert;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\webpush\model\AlertDismissal;
use PHPUnit\Framework\TestCase;

/**
 * The service worker dismisses an alert without an access token, so only the token of that alert and its user may
 * dismiss it
 */
class AlertDismissalTest extends TestCase
{
	private static $authState;
	private static User $owner;
	private static User $other;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$owner = self::createUser('dismissowner');
			self::$other = self::createUser('dismissother');
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$ids = array_filter([isset(self::$owner) ? self::$owner->id : null, isset(self::$other) ? self::$other->id : null]);
		if ($ids) {
			// Deletes their alerts too
			User::delete(['id' => $ids]);
		}
		go()->setAuthState(self::$authState);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		if (!$user->save()) {
			throw new \Exception($user->getValidationErrorsAsString());
		}
		return $user;
	}

	private function createAlert(User $user): Alert
	{
		$alert = $user->createAlert(new DateTime(), uniqid('pushtest'), $user->id);
		$this->assertTrue($alert->save(), $alert->getValidationErrorsAsString());
		return $alert;
	}

	private function exists(Alert $alert): bool
	{
		return go()->getDbConnection()->selectSingleValue('id')->from('core_alert')->where('id', '=', $alert->id)->single() !== null;
	}

	public function testTokenDismissesTheAlert(): void
	{
		$alert = $this->createAlert(self::$owner);
		$token = AlertDismissal::createToken($alert->id, $alert->userId);

		$this->assertTrue(AlertDismissal::dismiss($alert->id, $alert->userId, $token));
		$this->assertFalse($this->exists($alert));

		// It may be closed after it was dismissed elsewhere
		$this->assertTrue(AlertDismissal::dismiss($alert->id, $alert->userId, $token));
	}

	public function testInvalidTokensDontDismiss(): void
	{
		$alert = $this->createAlert(self::$owner);
		$otherAlert = $this->createAlert(self::$owner);
		$othersAlert = $this->createAlert(self::$other);

		$this->assertFalse(AlertDismissal::dismiss($alert->id, $alert->userId, ''));
		$this->assertFalse(AlertDismissal::dismiss($alert->id, $alert->userId, str_repeat('0', 64)));
		// The token of another alert
		$this->assertFalse(AlertDismissal::dismiss($alert->id, $alert->userId, AlertDismissal::createToken($otherAlert->id, $otherAlert->userId)));
		// The token of the alert with another user
		$this->assertFalse(AlertDismissal::dismiss($alert->id, self::$other->id, AlertDismissal::createToken($alert->id, self::$other->id)));
		// The user's own token for an alert of another user
		$this->assertFalse(AlertDismissal::dismiss($othersAlert->id, self::$owner->id, AlertDismissal::createToken($othersAlert->id, self::$owner->id)));

		$this->assertTrue($this->exists($alert));
		$this->assertTrue($this->exists($othersAlert));
	}

	public function testAuthStateIsRestored(): void
	{
		go()->setAuthState(new TemporaryState(self::$other->id));
		$alert = $this->createAlert(self::$owner);

		AlertDismissal::dismiss($alert->id, $alert->userId, AlertDismissal::createToken($alert->id, $alert->userId));
		$this->assertSame(self::$other->id, go()->getAuthState()->getUserId());
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
	}
}
