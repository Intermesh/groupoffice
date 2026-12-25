<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Base\Model\Group;
use GO\Core\Controller\BatchEditController;
use GO\Files\Controller\FolderController;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * A user with write permission on a shared folder may not give it the ACL or the owner of something else: that
 * would change who has access to it. files/folder/submit and batch edit set properties from the request.
 */
class FolderAclFromRequestTest extends TestCase
{
	private static $authState;
	private static bool $ignoreAcl;
	private static bool $disableModelCache;
	private static User $owner;
	private static User $other;
	private static Folder $ownerHome;
	private static Folder $otherHome;

	/** A folder in the home folder of the owner, with the permissions of the home folder */
	private Folder $ownerFolder;
	private Folder $otherFolder;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		// cached models keep the permission level of the user that loaded them
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		try {
			self::$owner = self::createUser('folderaclowner');
			self::$other = self::createUser('folderaclother');

			self::actAs(self::$owner->id);
			self::$ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			self::actAs(self::$other->id);
			self::$otherHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$other->id));
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		try {
			foreach (['ownerHome', 'otherHome'] as $prop) {
				if (isset(self::$$prop)) {
					self::$$prop->delete(true);
				}
			}
			$ids = [];
			foreach (['owner', 'other'] as $prop) {
				if (isset(self::$$prop)) {
					$ids[] = self::$$prop->id;
				}
			}
			if ($ids) {
				User::delete(['id' => $ids]);
			}
		} finally {
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
			\GO::$disableModelCache = self::$disableModelCache;
		}
	}

	protected function tearDown(): void
	{
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		try {
			foreach (['ownerFolder', 'otherFolder'] as $prop) {
				if (isset($this->$prop) && ($folder = Folder::model()->findByPk($this->$prop->id, false, true, true))) {
					$folder->delete(true);
				}
			}
		} finally {
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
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
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private static function addFile(Folder $folder, string $name, string $content): File
	{
		file_put_contents($folder->fsFolder->path() . '/' . $name, $content);
		return $folder->addFile($name, true);
	}

	private function call(string $controllerClass, string $action, array $params)
	{
		$controller = new $controllerClass();
		$method = new \ReflectionMethod($controller, $action);
		$method->setAccessible(true);
		return $method->invoke($controller, $params);
	}

	/** Folder of the owner where the other user may write */
	private Folder $shared;

	protected function setUp(): void
	{
		\GO::$ignoreAclPermissions = false;

		self::actAs(self::$owner->id);
		$this->ownerFolder = self::$ownerHome->addFolder(uniqid('test'));

		$this->shared = $this->ownerFolder->addFolder('shared');
		$acl = $this->shared->setNewAcl(self::$owner->id);
		$acl->addGroup(Group::model()->findSingleByAttribute('isUserGroupFor', self::$other->id)->id, Acl::WRITE_PERMISSION);
		$this->shared->save();

		self::actAs(self::$other->id);
		$this->otherFolder = self::$otherHome->addFolder(uniqid('test'));
	}

	private function assertAclAndOwnerAreKept(): void
	{
		$row = go()->getDbConnection()->select('acl_id, user_id, comment')->from('fs_folders')->where(['id' => $this->shared->id])->single();

		$this->assertEquals('changed', $row['comment'], 'The user has write permission, so the comment is saved');
		$this->assertEquals($this->shared->acl_id, $row['acl_id']);
		$this->assertEquals(self::$owner->id, $row['user_id']);
	}

	public function testSubmitDoesntSetAclAndOwner(): void
	{
		$this->assertGreaterThan(0, self::$otherHome->acl_id);

		$response = $this->call(FolderController::class, 'actionSubmit', [
			'id' => $this->shared->id,
			'comment' => 'changed',
			'acl_id' => self::$otherHome->acl_id,
			'user_id' => self::$other->id
		]);

		$this->assertTrue($response['success']);
		$this->assertAclAndOwnerAreKept();
	}

	public function testBatchEditDoesntSetAclAndOwner(): void
	{
		$field = fn(string $name, $value) => ['name' => $name, 'value' => $value, 'mergeable' => false, 'replace' => true];

		$response = $this->call(BatchEditController::class, 'actionSubmit', [
			'model_name' => Folder::class,
			'keys' => json_encode([$this->shared->id]),
			'data' => json_encode([
				$field('comment', 'changed'),
				$field('acl_id', self::$otherHome->acl_id),
				$field('user_id', self::$other->id)
			])
		]);

		$this->assertTrue($response['success']);
		$this->assertAclAndOwnerAreKept();
	}

	public function testBatchEditDoesntSetSystemProperties(): void
	{
		$field = fn(string $name, $value) => ['name' => $name, 'value' => $value, 'mergeable' => false, 'replace' => true];
		$row = fn(int $id) => go()->getDbConnection()->select('readonly, visible, quota_user_id, muser_id, comment')->from('fs_folders')->where(['id' => $id])->single();

		// The home folder is made by the system, which is why it's read only. The user has manage permission on it.
		$before = $row(self::$otherHome->id);
		$this->assertEquals(1, $before['readonly']);
		$sharedBefore = $row($this->shared->id);

		$this->call(BatchEditController::class, 'actionSubmit', [
			'model_name' => Folder::class,
			'keys' => json_encode([self::$otherHome->id, $this->shared->id]),
			'data' => json_encode([
				$field('comment', 'changed'),
				$field('readonly', 0),
				$field('visible', empty($sharedBefore['visible']) ? 1 : 0),
				$field('quota_user_id', self::$other->id),
				$field('muser_id', 1)
			])
		]);

		$after = $row(self::$otherHome->id);
		$this->assertEquals('changed', $after['comment']);
		$this->assertEquals(1, $after['readonly']);
		$this->assertEquals($before['quota_user_id'], $after['quota_user_id']);

		$shared = $row($this->shared->id);
		$this->assertEquals('changed', $shared['comment']);
		$this->assertEquals($sharedBefore['visible'], $shared['visible']);
		$this->assertNotEquals(self::$other->id, $shared['quota_user_id']);
		$this->assertEquals($sharedBefore['quota_user_id'], $shared['quota_user_id']);
		$this->assertNotEquals(1, $shared['muser_id']);
	}

	public function testAdministratorCanSetOwnerWithBatchEdit(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);

		$this->call(BatchEditController::class, 'actionSubmit', [
			'model_name' => Folder::class,
			'keys' => json_encode([$this->shared->id]),
			'data' => json_encode([['name' => 'user_id', 'value' => self::$other->id, 'mergeable' => false, 'replace' => true]])
		]);

		$userId = go()->getDbConnection()->selectSingleValue('user_id')->from('fs_folders')->where(['id' => $this->shared->id])->single();
		$this->assertEquals(self::$other->id, $userId);
	}
}
