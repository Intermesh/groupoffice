<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Model\Acl;
use GO\Base\Model\Group;
use GO\Core\Controller\BatchEditController;
use GO\Files\Controller\FileController;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * A user with write permission on a file may change its name and comment, but not the properties that the system
 * sets. With the download link properties a user without delete permission could have the file deleted, and with
 * the lock properties a user could lock in the name of somebody else or end the lock of another user.
 * files/file/submit and batch edit set properties from the request.
 */
class FileSystemPropertiesTest extends TestCase
{
	private const COLUMNS = 'comment, user_id, muser_id, ctime, status_id, version, expire_time, random_code, delete_when_expired, locked_user_id, lock_id, lock_expires_at';

	private static $authState;
	private static bool $ignoreAcl;
	private static bool $disableModelCache;
	private static User $owner;
	private static User $other;
	private static Folder $ownerHome;

	/** Folder of the owner where the other user may write, but not delete */
	private Folder $shared;
	private File $file;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		// cached models keep the permission level of the user that loaded them
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		try {
			self::$owner = self::createUser('fileprops');
			self::$other = self::createUser('filepropsother');

			self::actAs(self::$owner->id);
			self::$ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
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
			if (isset(self::$ownerHome)) {
				self::$ownerHome->delete(true);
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

	protected function setUp(): void
	{
		\GO::$ignoreAclPermissions = false;

		self::actAs(self::$owner->id);
		$this->shared = self::$ownerHome->addFolder(uniqid('shared'));
		$acl = $this->shared->setNewAcl(self::$owner->id);
		$acl->addGroup(Group::model()->findSingleByAttribute('isUserGroupFor', self::$other->id)->id, Acl::WRITE_PERMISSION);
		$this->shared->save();

		file_put_contents($this->shared->fsFolder->path() . '/test.txt', 'test');
		$this->file = $this->shared->addFile('test.txt', true);

		self::actAs(self::$other->id);
	}

	protected function tearDown(): void
	{
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		try {
			if (isset($this->shared) && ($folder = Folder::model()->findByPk($this->shared->id, false, true, true))) {
				$folder->delete(true);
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

	private function call(string $controllerClass, string $action, array $params)
	{
		$controller = new $controllerClass();
		$method = new \ReflectionMethod($controller, $action);
		$method->setAccessible(true);
		return $method->invoke($controller, $params);
	}

	private function row(): array
	{
		return go()->getDbConnection()->select(self::COLUMNS)->from('fs_files')->where(['id' => $this->file->id])->single();
	}

	private function batchEdit(array $values): void
	{
		$data = [];
		foreach ($values as $name => $value) {
			$data[] = ['name' => $name, 'value' => $value, 'mergeable' => false, 'replace' => true];
		}

		$this->call(BatchEditController::class, 'actionSubmit', [
			'model_name' => File::class,
			'keys' => json_encode([$this->file->id]),
			'data' => json_encode($data)
		]);
	}

	/** What a user could send to take over the properties that the system sets */
	private function systemValues(): array
	{
		return [
			'user_id' => self::$other->id,
			'muser_id' => User::ID_SUPER_ADMIN,
			'ctime' => 1,
			'status_id' => 5,
			'version' => 99,
			// the cron job deletes files with a link that has expired
			'expire_time' => '01-01-2020',
			'random_code' => 'known',
			'delete_when_expired' => 1,
			'lock_id' => 'other',
			'lock_expires_at' => time() + 3600
		];
	}

	private function assertSystemPropertiesAreKept(array $before): void
	{
		$after = $this->row();
		$this->assertEquals('changed', $after['comment'], 'The user has write permission, so the comment is saved');
		unset($before['comment'], $after['comment'], $before['muser_id'], $after['muser_id']);
		$this->assertEquals($before, $after);
		$this->assertNotEquals(User::ID_SUPER_ADMIN, $this->row()['muser_id'], 'The administrator did not make this change');
	}

	public function testBatchEditDoesntSetSystemProperties(): void
	{
		$before = $this->row();
		$this->assertFalse($this->file->checkPermissionLevel(Acl::DELETE_PERMISSION));

		$this->batchEdit(['comment' => 'changed', 'locked_user_id' => self::$owner->id] + $this->systemValues());

		$this->assertSystemPropertiesAreKept($before);
	}

	public function testSubmitDoesntSetSystemProperties(): void
	{
		$before = $this->row();

		$response = $this->call(FileController::class, 'actionSubmit', ['id' => $this->file->id, 'comment' => 'changed'] + $this->systemValues());

		$this->assertTrue($response['success']);
		$this->assertSystemPropertiesAreKept($before);
	}

	public function testBatchEditDoesntEndLockOfAnotherUser(): void
	{
		self::actAs(self::$owner->id);
		$file = File::model()->findByPk($this->file->id);
		$file->lock('owner-lock');
		$file->save();
		$before = $this->row();
		$this->assertEquals(self::$owner->id, $before['locked_user_id']);

		self::actAs(self::$other->id);
		$this->batchEdit(['comment' => 'changed', 'lock_expires_at' => 1, 'lock_id' => 'other']);

		$after = $this->row();
		$this->assertEquals($before['lock_expires_at'], $after['lock_expires_at']);
		$this->assertEquals('owner-lock', $after['lock_id']);
		$this->assertTrue(File::model()->findByPk($this->file->id)->isLocked());
	}

	public function testUserCanStillLockAndUnlockWithSubmit(): void
	{
		// The id of another user is ignored: a user locks in their own name
		$this->call(FileController::class, 'actionSubmit', ['id' => $this->file->id, 'locked_user_id' => self::$owner->id]);
		$row = $this->row();
		$this->assertEquals(self::$other->id, $row['locked_user_id']);
		$this->assertNull($row['lock_expires_at']);

		$this->call(FileController::class, 'actionSubmit', ['id' => $this->file->id, 'locked_user_id' => 0]);
		$this->assertEquals(0, $this->row()['locked_user_id']);
	}

	public function testAdministratorCanSetSystemPropertiesWithBatchEdit(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);

		$this->batchEdit(['user_id' => self::$other->id]);

		$this->assertEquals(self::$other->id, $this->row()['user_id']);
	}
}
