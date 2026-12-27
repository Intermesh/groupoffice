<?php
namespace go\core\jmap;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\tasks\controller\Category as CategoryController;
use go\modules\community\tasks\model\Category;
use PHPUnit\Framework\TestCase;

/**
 * A category of which the permission depends on its name: write permission, and manage when it's named "mine".
 */
class PermissionGainCategory extends Category
{
	public static function entityType(): EntityType
	{
		return Category::entityType();
	}

	protected function internalGetPermissionLevel(): int
	{
		return $this->name === 'mine' ? Acl::LEVEL_MANAGE : Acl::LEVEL_WRITE;
	}
}

class PermissionGainController extends CategoryController
{
	protected function entityClass(): string
	{
		return PermissionGainCategory::class;
	}
}

/**
 * The permission of an entity can depend on properties that a client may set. An update may not give the user a
 * higher permission level than they had on the stored entity, also not above write permission: deleting and changing
 * permissions are checked on the stored entity in a next request.
 */
class PermissionGainTest extends TestCase
{
	private static $authState;
	private static User $user;
	private Category $category;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$name = uniqid('permgain');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::assertTrue(self::$user->save(), self::$user->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset(self::$user->id)) {
			User::delete(['id' => self::$user->id]);
		}
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->category = new Category();
		$this->category->name = 'theirs';
		$this->category->ownerId = null;
		$this->assertTrue($this->category->save(), $this->category->getValidationErrorsAsString());

		go()->setAuthState(new TemporaryState(self::$user->id));
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		Category::delete(['id' => $this->category->id]);
	}

	public function testUpdateWithoutGainIsAllowed(): void
	{
		$result = (new PermissionGainController())->set(['update' => [$this->category->id => ['name' => 'other']]])->getArray();

		$this->assertArrayHasKey($this->category->id, $result['updated'] ?? [], var_export($result, true));
	}

	public function testGainFromWriteToManageIsRefused(): void
	{
		$result = (new PermissionGainController())->set(['update' => [$this->category->id => ['name' => 'mine']]])->getArray();

		$this->assertArrayHasKey($this->category->id, $result['notUpdated'] ?? [], var_export($result, true));
		$this->assertSame('forbidden', $result['notUpdated'][$this->category->id]->type);
		$this->assertSame('theirs', Category::findById($this->category->id)->name);
	}
}
