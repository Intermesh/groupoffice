<?php
namespace go\modules\community\tasks\controller;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\tasks\model\Category as CategoryModel;
use PHPUnit\Framework\TestCase;

/**
 * The permission of a category depends on its owner and list. A user may not get write permission on a category of
 * somebody else by sending their own user ID as owner in the same update (GHSA-hq29-f9f5-c5h7).
 */
class TaskCategoryTakeOverTest extends TestCase
{
	private static $authState;
	private static User $owner;
	private static User $other;
	private static CategoryModel $global;
	private static CategoryModel $personal;

	private static function createUser(): User
	{
		$name = uniqid('taskcat');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			self::$owner = self::createUser();
			self::$other = self::createUser();

			self::$global = new CategoryModel();
			self::$global->name = 'Global';
			self::$global->ownerId = null;
			self::assertTrue(self::$global->save(), self::$global->getValidationErrorsAsString());

			self::$personal = new CategoryModel();
			self::$personal->name = 'Personal';
			self::$personal->ownerId = self::$owner->id;
			self::assertTrue(self::$personal->save(), self::$personal->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach ([self::$global ?? null, self::$personal ?? null] as $category) {
			if (isset($category->id)) {
				CategoryModel::delete(['id' => $category->id]);
			}
		}
		foreach ([self::$owner ?? null, self::$other ?? null] as $user) {
			if (isset($user->id)) {
				CategoryModel::delete(['ownerId' => $user->id]);
				User::delete(['id' => $user->id]);
			}
		}
		go()->setAuthState(self::$authState);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function categories(): array
	{
		return ['global' => ['global'], 'personal' => ['personal']];
	}

	/**
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('categories')]
	public function testOtherUserCantTakeCategory(string $which): void
	{
		$category = self::$$which;
		go()->setAuthState(new TemporaryState(self::$other->id));

		$result = (new Category())->set(['update' => [$category->id => ['name' => 'hacked']]])->getArray();
		$this->assertArrayHasKey($category->id, $result['notUpdated'] ?? [], "Rename without owner");

		$result = (new Category())->set(['update' => [$category->id => [
			'name' => 'hacked',
			'ownerId' => self::$other->id
		]]])->getArray();
		$this->assertArrayHasKey($category->id, $result['notUpdated'] ?? [], var_export($result, true));

		$stored = CategoryModel::findById($category->id);
		$this->assertSame($category->name, $stored->name);
		$this->assertEquals($category->ownerId, $stored->ownerId);
	}

	/** @return array{bool, bool} Is it in the list, and can it be read by ID */
	private function visible(User $user, CategoryModel $category): array
	{
		go()->setAuthState(new TemporaryState($user->id));
		// Permission levels are cached for the request, but the test changes them
		(new \ReflectionProperty(\go\core\model\Acl::class, 'permissionLevelCache'))->setValue(null, []);
		(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);
		$ids = array_map('strval', (new Category())->query(['filter' => [], 'limit' => 1000])['ids']);
		$all = array_map('strval', array_column((new Category())->get([])['list'], 'id'));
		$listed = in_array((string) $category->id, $ids, true);
		$this->assertSame($listed, in_array((string) $category->id, $all, true));

		return [$listed, count((new Category())->get(['ids' => [$category->id]])['list']) === 1];
	}

	/**
	 * A personal category is only visible for others on an item that is shared with them
	 */
	public function testOthersSeePersonalCategoryOnlyOnSharedTask(): void
	{
		$this->assertSame([true, true], $this->visible(self::$owner, self::$personal));
		$this->assertSame([true, true], $this->visible(self::$other, self::$global));
		$this->assertSame([false, false], $this->visible(self::$other, self::$personal));

		go()->setAuthState(new TemporaryState(self::$owner->id));
		$list = new \go\modules\community\tasks\model\TaskList();
		$list->name = uniqid('shared');
		$this->assertTrue($list->save(), $list->getValidationErrorsAsString());

		try {
			$ofList = new CategoryModel();
			$ofList->setValues(['name' => 'Of list', 'ownerId' => null, 'tasklistId' => $list->id]);
			$this->assertTrue($ofList->save(), $ofList->getValidationErrorsAsString());

			$task = new \go\modules\community\tasks\model\Task();
			$task->setValues(['tasklistId' => $list->id, 'title' => 'Shared', 'categories' => [self::$personal->id]]);
			$this->assertTrue($task->save(), $task->getValidationErrorsAsString());

			$this->assertSame([false, false], $this->visible(self::$other, self::$personal));
			$this->assertSame([false, false], $this->visible(self::$other, $ofList));

			go()->setAuthState(new TemporaryState(self::$owner->id));
			$list->setAcl([self::$other->getPersonalGroup()->id => \go\core\model\Acl::LEVEL_READ]);
			$this->assertTrue($list->save(), $list->getValidationErrorsAsString());

			$this->assertSame([false, true], $this->visible(self::$other, self::$personal));
			$this->assertSame([true, true], $this->visible(self::$other, $ofList));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\go\modules\community\tasks\model\TaskList::delete(['id' => $list->id]);
		}
	}

	public function testOwnerCanChangeOwnCategory(): void
	{
		go()->setAuthState(new TemporaryState(self::$owner->id));

		$result = (new Category())->set(['update' => [self::$personal->id => [
			'name' => 'Personal',
			'ownerId' => self::$owner->id
		]]])->getArray();

		$this->assertArrayHasKey(self::$personal->id, $result['updated'] ?? [], var_export($result, true));
	}

	/**
	 * The manager of a list has the same level on its categories as the owner of a personal one. Otherwise making a
	 * category of the list personal would be a gain in permission, which is refused.
	 */
	public function testListManagerCanMakeListCategoryPersonal(): void
	{
		go()->setAuthState(new TemporaryState(self::$owner->id));

		$list = new \go\modules\community\tasks\model\TaskList();
		$list->name = uniqid('catlist');
		$this->assertTrue($list->save(), $list->getValidationErrorsAsString());

		try {
			$category = new CategoryModel();
			$category->name = 'Of list';
			$category->ownerId = null;
			$category->tasklistId = $list->id;
			$this->assertTrue($category->save(), $category->getValidationErrorsAsString());

			$result = (new Category())->set(['update' => [$category->id => [
				'tasklistId' => null,
				'ownerId' => self::$owner->id
			]]])->getArray();

			$this->assertArrayHasKey($category->id, $result['updated'] ?? [], var_export($result, true));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\go\modules\community\tasks\model\TaskList::delete(['id' => $list->id]);
		}
	}
}
