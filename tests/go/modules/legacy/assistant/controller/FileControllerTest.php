<?php

namespace go\modules\legacy\assistant\controller;

use GO\Assistant\Controller\FileController;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * The GroupOffice Assistant locks a file while the user edits it on their computer. A lock keeps others from changing
 * the file, so it needs write permission.
 */
class FileControllerTest extends TestCase
{
	private static User $user;
	/** May only read the files of the user */
	private static User $reader;
	private static Folder $folder;

	private $authState;
	private File $file;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(FileController::class)) {
			self::markTestSkipped('The assistant module is required');
		}
		try {
			self::$user = self::createUser('assistantuser');
			self::$reader = self::createUser('assistantreader');

			self::actAs(self::$user->id);
			self::$folder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$user->id));
			Acl::model()->findByPk(self::$folder->acl_id)->addGroup(self::$reader->getPersonalGroup()->id, Acl::READ_PERMISSION);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if (isset(self::$folder)) {
			self::$folder->delete(true);
		}
		$ids = [];
		foreach (['user', 'reader'] as $name) {
			if (isset(self::$$name)) {
				$ids[] = self::$$name->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(self::$user->id);
		$name = uniqid('doc') . '.txt';
		file_put_contents(self::$folder->fsFolder->path() . '/' . $name, 'content');
		$this->file = self::$folder->addFile($name);
	}

	protected function tearDown(): void
	{
		// The files are deleted with the home folder
		self::actAs(User::ID_SUPER_ADMIN);
		go()->setAuthState($this->authState);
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
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function invoke(string $action): array
	{
		// The constructor checks the license of the module
		$controller = (new \ReflectionClass(FileController::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(FileController::class, $action))->invoke($controller, ['path' => $this->file->path]);
	}

	private function lockedUserId(): int
	{
		// From the database, not from the model cache
		return (int) go()->getDbConnection()->selectSingleValue('locked_user_id')->from('fs_files')->where(['id' => $this->file->id])->single();
	}

	public function testUserWithWritePermissionLocks(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');
		$this->assertSame((int) self::$user->id, $this->lockedUserId());
	}

	public function testLockNeedsWritePermission(): void
	{
		self::actAs(self::$reader->id);
		try {
			$this->invoke('actionLock');
			$this->fail('A user with read permission locked the file');
		} catch (AccessDenied) {
		}
		$this->assertSame(0, $this->lockedUserId());
	}

	public function testUnlockNeedsWritePermission(): void
	{
		// A lock in the name of the reader. The lock of another user can't be removed anyway.
		go()->getDbConnection()->update('fs_files', ['locked_user_id' => self::$reader->id], ['id' => $this->file->id])->execute();

		self::actAs(self::$reader->id);
		try {
			$this->invoke('actionUnlock');
			$this->fail('A user with read permission unlocked the file');
		} catch (AccessDenied) {
		}
		$this->assertSame((int) self::$reader->id, $this->lockedUserId());
	}

	public function testUserWithWritePermissionUnlocks(): void
	{
		$this->invoke('actionLock');
		$this->assertSame((int) self::$user->id, $this->lockedUserId());
		$this->invoke('actionUnlock');
		$this->assertSame(0, $this->lockedUserId());
	}
}
