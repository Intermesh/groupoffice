<?php
namespace go\modules\community\tasks\controller;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\tasks\model\TaskList as TaskListModel;
use PHPUnit\Framework\TestCase;

/**
 * A new list may not use the permissions of something else. With "aclId" from the client, a user who may only add
 * items to a shared address book could send new permissions for it and become its manager (GHSA-45rc-w86f-cm9j).
 */
class TaskListAclIdTest extends TestCase
{
	private static $authState;
	private static User $user;
	private static AddressBook $addressBook;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$name = uniqid('tasklistaclid');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::assertTrue(self::$user->save(), self::$user->getValidationErrorsAsString());

			self::$addressBook = new AddressBook();
			self::$addressBook->name = uniqid('shared');
			self::$addressBook->setAcl([
				Group::ID_INTERNAL => null,
				Group::ID_EVERYONE => null,
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$user->getPersonalGroup()->id => Acl::LEVEL_CREATE
			]);
			self::assertTrue(self::$addressBook->save(), self::$addressBook->getValidationErrorsAsString());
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
			TaskListModel::delete(['createdBy' => self::$user->id]);
			User::delete(['id' => self::$user->id]);
		}
		if (isset(self::$addressBook->id)) {
			AddressBook::delete(['id' => self::$addressBook->id]);
		}
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(self::$user->id));
	}

	private function levelOnAddressBook(): int
	{
		return Acl::getUserPermissionLevel(self::$addressBook->findAclId(), self::$user->id);
	}

	private function groupsOfAddressBook(): array
	{
		return go()->getDbConnection()->select('groupId, level')->from('core_acl_group')
			->where(['aclId' => self::$addressBook->findAclId()])->orderBy(['groupId' => 'ASC'])->all();
	}

	public function testListCantTakePermissionsOfAddressBook(): void
	{
		$this->assertEquals(Acl::LEVEL_CREATE, $this->levelOnAddressBook());
		$groups = $this->groupsOfAddressBook();

		$result = (new TaskList())->set(['create' => ['new' => [
			'name' => uniqid('list'),
			'aclId' => self::$addressBook->findAclId(),
			'acl' => [self::$user->getPersonalGroup()->id => Acl::LEVEL_MANAGE, Group::ID_INTERNAL => Acl::LEVEL_DELETE]
		]]])->getArray();

		$this->assertEquals($groups, $this->groupsOfAddressBook(), var_export($result, true));
		$this->assertEquals(Acl::LEVEL_CREATE, $this->levelOnAddressBook());

		// The list is made with permissions of its own, or refused
		if (isset($result['created']['new'])) {
			$list = TaskListModel::findById($result['created']['new']['id']);
			$this->assertNotEquals(self::$addressBook->findAclId(), $list->findAclId());
		}
	}

	public function testListWithAclIdDoesntShowPermissionsOfAddressBook(): void
	{
		$result = (new TaskList())->set(['create' => ['new' => [
			'name' => uniqid('list'),
			'aclId' => self::$addressBook->findAclId()
		]]])->getArray();

		if (isset($result['created']['new'])) {
			$list = TaskListModel::findById($result['created']['new']['id']);
			$this->assertNotEquals(self::$addressBook->findAclId(), $list->findAclId());
		} else {
			$this->assertArrayHasKey('new', $result['notCreated'] ?? []);
		}
	}

	public function testUserCanCreateListWithOwnPermissions(): void
	{
		$result = (new TaskList())->set(['create' => ['new' => [
			'name' => uniqid('list'),
			'acl' => [self::$user->getPersonalGroup()->id => Acl::LEVEL_MANAGE]
		]]])->getArray();

		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result, true));
	}

	public function testAclIsRefusedForNewEntityOnExistingAcl(): void
	{
		// What the controller does with a model that sets the ACL itself before it's saved
		$list = new TaskListModel();
		$list->name = uniqid('list');
		$list->aclId = self::$addressBook->findAclId();
		$list->setAcl([self::$user->getPersonalGroup()->id => Acl::LEVEL_MANAGE]);

		$method = new \ReflectionMethod(TaskList::class, "checkAclChange");
		$method->setAccessible(true);
		$this->assertFalse($method->invoke(new TaskList(), $list));
	}
}
