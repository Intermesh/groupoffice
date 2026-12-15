<?php
namespace go\modules\business\forms\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * Creating form books needs the "Change form books" right. "Manage" only allows changing the module settings and
 * permissions.
 */
class FormBookTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;

	/**
	 * The module rights of the test users by role
	 */
	private const ROLES = [
		'change form books' => ['mayChangeFormBooks'],
		'module access only' => [],
		'manage only' => ['mayManage'],
	];

	/**
	 * @var array<string, User> Users by role
	 */
	private static array $users = [];

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'forms', $path . 'forms/install/install.sql');

			foreach (self::ROLES as $role => $rights) {
				$name = uniqid('formbook');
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
				self::grantModuleRights('business', 'forms', $user, $rights);
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function cleanUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (self::$users as $user) {
			self::revokeModuleRights('business', 'forms', $user);
			User::delete(['id' => $user->id]);
		}
		self::$users = [];
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	/**
	 * @return array<string, array{string, bool}> The role of the user and whether creating a book is allowed
	 */
	public static function rightsProvider(): array
	{
		return [
			'change form books' => ['change form books', true],
			'module access only' => ['module access only', false],
			'manage only' => ['manage only', false],
		];
	}

	#[DataProvider('rightsProvider')]
	public function testCreate(string $role, bool $allowed): void
	{
		go()->setAuthState(new TemporaryState(self::$users[$role]->id));
		try {
			$book = new FormBook();
			$book->name = 'Test';
			$this->assertSame($allowed, $book->hasPermissionLevel(Acl::LEVEL_CREATE));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		}
	}
}
