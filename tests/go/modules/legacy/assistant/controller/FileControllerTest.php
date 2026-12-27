<?php

namespace go\modules\legacy\assistant\controller;

use GO\Assistant\Controller\FileController;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Files\Model\Folder;
use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\model\User;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\TestCase;

/**
 * The GroupOffice Assistant locks a file while it is edited on the desktop. A user may take over an own lock, but not
 * remove the lock of another user.
 */
class FileControllerTest extends TestCase
{
	private static User $user;
	private static User $other;
	private static User $stranger;
	/** May only read the files of the user */
	private static User $reader;
	private static Folder $folder;

	private $authState;
	private FileInfo $file;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(FileController::class)) {
			self::markTestSkipped('The assistant module is required');
		}
		try {
			self::$user = self::createUser('assistantuser');
			self::$other = self::createUser('assistantother');
			self::$stranger = self::createUser('assistantstranger');
			self::$reader = self::createUser('assistantreader');

			self::actAs(self::$user->id);
			self::$folder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$user->id));
			// The other user edits the files of the user together with them
			Acl::model()->findByPk(self::$folder->acl_id)->addGroup(self::$other->getPersonalGroup()->id, Acl::WRITE_PERMISSION);
			Acl::model()->findByPk(self::$folder->acl_id)->addGroup(self::$reader->getPersonalGroup()->id, Acl::READ_PERMISSION);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		if (isset(self::$folder)) {
			self::$folder->delete(true);
		}
		$ids = [];
		foreach (['user', 'other', 'stranger', 'reader'] as $name) {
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
		$this->file = FilesService::system()->add(self::$folder->id, 'content', uniqid('doc') . '.txt');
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

	private function invoke(string $action): array
	{
		// The constructor checks the license of the module
		$controller = (new \ReflectionClass(FileController::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(FileController::class, $action))->invoke($controller, ['path' => FilesService::system()->path($this->file->id)]);
	}

	private function lock(): ?\go\modules\community\files\service\FileLock
	{
		return FilesService::system()->getFile($this->file->id)->lock;
	}

	public function testOwnLockIsTakenOver(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');
		$first = $this->lock();
		$this->assertSame((int) self::$user->id, $first->userId);

		$this->invoke('actionLock');
		$this->assertNotSame($first->id, $this->lock()->id, 'the user locks the file again, with a new lock ID');

		$this->invoke('actionUnlock');
		$this->assertNull($this->lock());
	}

	public function testLockOfAnotherUserIsNotRemoved(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');
		$lockId = $this->lock()->id;

		// The other user may write the file, but not remove the lock of the user
		self::actAs(self::$other->id);
		try {
			$this->invoke('actionUnlock');
			$this->fail('The lock of another user was removed');
		} catch (AccessDenied) {
		}
		$this->assertSame($lockId, $this->lock()->id);
	}

	/**
	 * A lock keeps others from changing the file, so a user who may only read it can't set one
	 */
	public function testLockNeedsWritePermission(): void
	{
		self::actAs(self::$reader->id);
		try {
			$this->invoke('actionLock');
			$this->fail('A user with read permission locked the file');
		} catch (AccessDenied) {
		}
		$this->assertNull($this->lock());
	}

	public function testUnlockNeedsAccessToTheFile(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		$this->invoke('actionUnlock');
	}
}
