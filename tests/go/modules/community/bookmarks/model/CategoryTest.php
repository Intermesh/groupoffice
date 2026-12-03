<?php
namespace go\modules\community\bookmarks\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../business/fixtures/ModuleRightsTrait.php';

/**
 * Creating bookmark categories needs the "Change categories" right. "Manage" only allows changing the module settings
 * and permissions.
 */
class CategoryTest extends TestCase
{
	use ModuleRightsTrait;

	private static $authState;

	/**
	 * The module rights of the test users by role
	 */
	private const ROLES = [
		'change categories' => ['mayChangeCategories'],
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

		try {
			foreach (self::ROLES as $role => $rights) {
				$name = uniqid('bmcategory');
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
				self::grantModuleRights('community', 'bookmarks', $user, $rights);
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
			self::revokeModuleRights('community', 'bookmarks', $user);
			User::delete(['id' => $user->id]);
		}
		self::$users = [];
		go()->setAuthState(self::$authState);
	}

	/**
	 * @return array<string, array{string, bool}> The role of the user and whether creating a category is allowed
	 */
	public static function rightsProvider(): array
	{
		return [
			'change categories' => ['change categories', true],
			'module access only' => ['module access only', false],
			'manage only' => ['manage only', false],
		];
	}

	#[DataProvider('rightsProvider')]
	public function testCreate(string $role, bool $allowed): void
	{
		go()->setAuthState(new TemporaryState(self::$users[$role]->id));
		try {
			$book = new Category();
			$book->name = 'Test';
			$this->assertSame($allowed, $book->hasPermissionLevel(Acl::LEVEL_CREATE));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		}
	}
}
