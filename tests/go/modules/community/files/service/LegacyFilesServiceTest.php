<?php

namespace go\modules\community\files\service;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;

/**
 * What only the implementation on the old files module does. FilesServiceTest has what every implementation does.
 */
class LegacyFilesServiceTest extends TestCase
{
	private $authState;
	private ?NoteBook $noteBook = null;

	/** Another user, who locks files */
	private static User $other;

	public static function setUpBeforeClass(): void
	{
		$name = uniqid('legacyfilesservice');
		self::$other = new User();
		self::$other->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue(self::$other->save(), self::$other->getValidationErrorsAsString());
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$other) && !self::$other->isNew()) {
			User::delete(['id' => self::$other->id]);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
	}

	protected function tearDown(): void
	{
		if ($this->noteBook) {
			NoteBook::delete(['id' => $this->noteBook->id]);
		}
		go()->setAuthState($this->authState);
	}

	/**
	 * A file counts for the user who shared the top folder, here the admin who created the note book
	 */
	public function testUsage(): void
	{
		$this->noteBook = new NoteBook();
		$this->noteBook->name = uniqid('legacyfilesservice');
		$this->assertTrue($this->noteBook->save(), $this->noteBook->getValidationErrorsAsString());
		$folder = FilesService::system()->entityFolder($this->noteBook);

		$before = FilesService::system()->usage(User::ID_SUPER_ADMIN);
		FilesService::system()->add($folder->id, str_repeat('x', 1000), 'usage.txt');

		$this->assertSame($before + 1000, FilesService::system()->usage(User::ID_SUPER_ADMIN));
		$this->assertSame(0, FilesService::system()->usage(PHP_INT_MAX), 'a user without files');

		$admin = \GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN, false, true);
		$this->assertEquals($before + 1000, $admin->calculatedDiskUsage()->disk_usage, 'the disk usage of the user is recalculated with it');
	}

	/**
	 * Copying the files of an item for a user only takes the subfolders that the user may read. A subfolder can have
	 * permissions of its own.
	 */
	public function testCopyContentsSkipsSubfoldersTheUserMayNotRead(): void
	{
		$books = [];
		try {
			foreach (['from', 'to'] as $key) {
				$book = new NoteBook();
				$book->name = uniqid('legacyfilesservice' . $key);
				$book->setAcl([
					\go\core\model\Group::ID_ADMINS => \go\core\model\Acl::LEVEL_MANAGE,
					self::$other->getPersonalGroup()->id => \go\core\model\Acl::LEVEL_MANAGE
				]);
				$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
				$books[$key] = $book;
			}
			$from = FilesService::system()->entityFolder($books['from']);
			$to = FilesService::system()->entityFolder($books['to']);
			FilesService::system()->add($from->id, 'public', 'public.txt');

			$model = \GO\Files\Model\Folder::model()->findByPk($from->id, false, true);
			$open = $model->addFolder('open');
			file_put_contents($open->fsFolder->path() . '/open.txt', 'open');
			$open->addFile('open.txt');
			$secret = $model->addFolder('secret');
			file_put_contents($secret->fsFolder->path() . '/secret.txt', 'secret');
			$secret->addFile('secret.txt');
			// Only for the administrator
			$secret->setNewAcl(User::ID_SUPER_ADMIN);
			$this->assertTrue($secret->save(true));

			go()->setAuthState(new TemporaryState(self::$other->id));
			\GO::session()->setCurrentUser(self::$other->id);

			FilesService::get()->copyContents($from->id, $to->id);

			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);

			$copy = \GO\Files\Model\Folder::model()->findByPk($to->id, false, true);
			$this->assertNotEmpty($copy->hasFile('public.txt'));
			$this->assertNotEmpty($copy->hasFolder('open'));
			$this->assertEmpty($copy->hasFolder('secret'), 'A subfolder the user may not read was copied');
			$this->assertDirectoryDoesNotExist($copy->fsFolder->path() . '/secret');
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
			foreach ($books as $book) {
				NoteBook::delete(['id' => $book->id]);
			}
		}
	}

	/**
	 * Moving the files of an item for a user is refused when it holds a subfolder the user may not delete
	 */
	public function testMoveContentsChecksSubfolders(): void
	{
		$books = [];
		try {
			foreach (['from', 'to'] as $key) {
				$book = new NoteBook();
				$book->name = uniqid('legacyfilesservicemove' . $key);
				$book->setAcl([
					\go\core\model\Group::ID_ADMINS => \go\core\model\Acl::LEVEL_MANAGE,
					self::$other->getPersonalGroup()->id => \go\core\model\Acl::LEVEL_MANAGE
				]);
				$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
				$books[$key] = $book;
			}
			$from = FilesService::system()->entityFolder($books['from']);
			$to = FilesService::system()->entityFolder($books['to']);

			$model = \GO\Files\Model\Folder::model()->findByPk($from->id, false, true);
			$secret = $model->addFolder('secret');
			$secret->setNewAcl(User::ID_SUPER_ADMIN);
			$this->assertTrue($secret->save(true));

			go()->setAuthState(new TemporaryState(self::$other->id));
			\GO::session()->setCurrentUser(self::$other->id);

			try {
				FilesService::get()->moveContents($from->id, $to->id);
				$this->fail('The move was allowed');
			} catch (\go\core\exception\Forbidden $e) {
			}

			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
			$this->assertNotEmpty(\GO\Files\Model\Folder::model()->findByPk($from->id, false, true)->hasFolder('secret'));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
			foreach ($books as $book) {
				NoteBook::delete(['id' => $book->id]);
			}
		}
	}

	private function lock(int $fileId, int $userId): void
	{
		$model = \GO\Files\Model\File::model()->findByPk($fileId, false, true);
		$model->locked_user_id = $userId;
		$this->assertTrue($model->save(true));
	}

	/**
	 * A lock of another user stops a replace. The own lock doesn't, and stays.
	 */
	public function testReplaceLockedFile(): void
	{
		$this->noteBook = new NoteBook();
		$this->noteBook->name = uniqid('legacyfilesservice');
		$this->assertTrue($this->noteBook->save(), $this->noteBook->getValidationErrorsAsString());
		$folder = FilesService::system()->entityFolder($this->noteBook);
		$file = FilesService::system()->add($folder->id, 'old', 'locked.txt');

		$this->lock($file->id, self::otherUserId());
		try {
			FilesService::get()->replace($file->id, 'new');
			$this->fail('Replaced a file that another user locked');
		} catch (FileLocked) {
		}
		$this->assertSame('old', FilesService::system()->contents($file->id));

		$this->lock($file->id, User::ID_SUPER_ADMIN);
		FilesService::get()->replace($file->id, 'new');
		$this->assertSame('new', FilesService::system()->contents($file->id));
		$this->assertSame(User::ID_SUPER_ADMIN, FilesService::system()->getFile($file->id)->lock->userId, 'the lock stays');
	}

	private function file(string $name, string $content = 'old'): FileInfo
	{
		$this->noteBook = new NoteBook();
		$this->noteBook->name = uniqid('legacyfilesservice');
		$this->assertTrue($this->noteBook->save(), $this->noteBook->getValidationErrorsAsString());
		$folder = FilesService::system()->entityFolder($this->noteBook);

		return FilesService::system()->add($folder->id, $content, $name);
	}

	private static function otherUserId(): int
	{
		return (int) self::$other->id;
	}

	/**
	 * A lock that expired, like of an editor that crashed, doesn't count
	 */
	public function testExpiredLock(): void
	{
		$file = $this->file('expired.docx');
		$model = \GO\Files\Model\File::model()->findByPk($file->id, false, true);
		$model->lock('crashed-editor', self::otherUserId());
		$model->lock_expires_at = time() - 1;
		$model->ignoreLockChange = true;
		$this->assertTrue($model->save(true));

		$this->assertNull(FilesService::get()->getFile($file->id)->lock);
		FilesService::get()->replace($file->id, 'new');
		$this->assertSame('new', FilesService::get()->contents($file->id));
		$this->assertSame('editor', FilesService::get()->lock($file->id, 'editor')->lock->id, 'another editor may lock it');
	}

	/**
	 * A lock that the user set with "Lock" in the menu stays when an editor locks and unlocks the file
	 */
	public function testUserLockStaysWithEditorLock(): void
	{
		$file = $this->file('userlock.docx');
		$this->lock($file->id, User::ID_SUPER_ADMIN);
		$this->assertTrue(FilesService::get()->getFile($file->id)->lock->isUserLock());

		$locked = FilesService::get()->lock($file->id, 'editor');
		$this->assertTrue($locked->lock->isUserLock(), 'the lock of the user stays without expiry time');
		$this->assertSame('editor', $locked->lock->id);
		$this->assertSame(User::ID_SUPER_ADMIN, $locked->lock->userId);

		$unlocked = FilesService::get()->unlock($file->id, 'editor');
		$this->assertTrue($unlocked->lock->isUserLock(), 'the lock of the user stays after editing');
		$this->assertNotSame('editor', $unlocked->lock->id);
		$this->assertSame(User::ID_SUPER_ADMIN, $unlocked->lock->userId);
	}

	/**
	 * Only the ID of the lock opens the lock that another user set
	 */
	public function testUserLockOfAnotherUser(): void
	{
		$file = $this->file('otheruserlock.docx');
		$this->lock($file->id, self::otherUserId());
		$lockId = FilesService::get()->getFile($file->id)->lock->id;

		try {
			FilesService::get()->lock($file->id, 'editor');
			$this->fail('Locked a file that another user locked');
		} catch (FileLocked) {
		}

		$this->assertSame('editor', FilesService::get()->lock($file->id, 'editor', $lockId)->lock->id);
	}

	/**
	 * The file isn't read through a symbolic link, which could point outside the file storage
	 */
	public function testSymbolicLinkIsNotRead(): void
	{
		$file = $this->file('link.txt');
		$path = \GO::config()->file_storage_path . FilesService::system()->path($file->id);
		$target = \GO\Base\Fs\File::tempFile();
		$target->putContents('secret');
		try {
			$this->assertTrue(unlink($path));
			$this->assertTrue(symlink($target->path(), $path));

			foreach ([
				'contents' => fn() => FilesService::get()->contents($file->id),
				'blob' => fn() => FilesService::get()->blob($file->id),
				'output' => fn() => FilesService::get()->output($file->id),
			] as $method => $call) {
				ob_start();
				try {
					$call();
					$this->fail($method . ' read through a symbolic link');
				} catch (\go\core\exception\Forbidden) {
				} finally {
					$this->assertSame('', ob_get_clean());
				}
			}
		} finally {
			if (is_link($path)) {
				unlink($path);
			}
			$target->delete();
		}
	}

	/**
	 * A file that was put in the folder on disk is picked up
	 */
	public function testSyncFolder(): void
	{
		$file = $this->file('existing.txt');
		$path = \GO::config()->file_storage_path . FilesService::system()->folderPath($file->folderId);
		file_put_contents($path . '/ondisk.txt', 'put there');

		$this->assertNull(FilesService::system()->findFileInFolder($file->folderId, 'ondisk.txt'));
		FilesService::system()->syncFolder($file->folderId);
		$this->assertSame('put there', FilesService::system()->contents(FilesService::system()->findFileInFolder($file->folderId, 'ondisk.txt')->id));
	}

	/**
	 * Deleting moves the file to the trash
	 */
	public function testDeleteMovesToTrash(): void
	{
		$file = $this->file('delete.txt');

		FilesService::get()->delete($file->id);
		$trashed = \GO\Files\Model\TrashedItem::model()->findSingleByAttributes(['entityId' => $file->id, 'entityTypeId' => \go\core\orm\EntityType::findByName('File')->getId()]);
		try {
			$this->assertNotEmpty($trashed, 'in the trash');
			$this->assertNull(FilesService::get()->findFileInFolder($file->folderId, 'delete.txt'));
		} finally {
			$trashed?->deletePermanently();
		}
	}
}
