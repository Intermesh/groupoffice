<?php

namespace go\modules\legacy;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;

/**
 * Users to act as in tests of permission checks of legacy models, created once per class
 */
trait PermissionFixturesTrait
{
	private static $authState;
	private static bool $ignoreAcl;
	private static bool $disableModelCache;
	/** @var User[] */
	private static array $users = [];

	/**
	 * Remember the state and stop caching models: cached models keep the permission level of the user that loaded
	 * them, and the users change in these tests.
	 */
	private static function startPermissionFixtures(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		\GO::$ignoreAclPermissions = false;
	}

	/**
	 * Delete the users and restore the state
	 */
	private static function stopPermissionFixtures(): void
	{
		self::actAsAdmin();
		try {
			if (!empty(self::$users)) {
				User::delete(['id' => array_map(fn(User $user) => $user->id, self::$users)]);
				self::$users = [];
			}
		} finally {
			go()->setAuthState(self::$authState);
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
			\GO::$disableModelCache = self::$disableModelCache;
		}
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if (!$user->save()) {
			throw new \Exception(var_export($user->getValidationErrors(), true));
		}
		self::$users[] = $user;
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
		\GO::$ignoreAclPermissions = false;
	}

	private static function actAsAdmin(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
	}

	/**
	 * Id of the personal group of a user, to share something with only this user
	 */
	private static function groupOf(User $user): int
	{
		return $user->getPersonalGroup()->id;
	}

	/**
	 * Assert that the function is refused with AccessDenied
	 */
	private function assertDenied(callable $fn, string $what): void
	{
		try {
			$fn();
		} catch (AccessDenied $e) {
			$this->assertTrue(true);
			return;
		}
		$this->fail($what . ' was allowed');
	}

	/**
	 * Run a protected controller action and return what it printed
	 */
	private function callAction(object $controller, string $action, array $args): string
	{
		$method = new \ReflectionMethod($controller, $action);
		ob_start();
		try {
			$method->invokeArgs($controller, $args);
			return ob_get_contents();
		} finally {
			ob_end_clean();
		}
	}
}
