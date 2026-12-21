<?php

namespace go\modules\community\files\service;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\User;
use go\core\http\PostResponseProcessor;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The files service, as other modules use it. The fixtures are made through the service and core entities only, so the
 * same tests run on the new files module.
 *
 * The folders are the folders of note books: the owner may delete in a book, the reader may only read and the
 * stranger has no access.
 *
 * The tests run on the old files module here, and on the new one in {@see FileNodeFilesServiceTest}.
 */
class FilesServiceTest extends TestCase
{
	/**
	 * The implementation of the service that the tests run on
	 *
	 * @return class-string<FilesService>
	 */
	protected static function implementation(): string
	{
		return LegacyFilesService::class;
	}

	protected static User $owner;
	protected static User $reader;
	protected static User $stranger;

	private $authState;
	private static string $language;

	/** @var int[] */
	private array $noteBookIds = [];

	/** @var int[] */
	private array $addressBookIds = [];

	/**
	 * Files that a test moved to the trash, to delete in tearDown()
	 *
	 * @var int[]
	 */
	protected array $trashedFileIds = [];

	public static function setUpBeforeClass(): void
	{
		// Acting as a new user switches to the language of that user
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		FilesService::useImplementation(static::implementation());
		try {
			self::$owner = self::newUser();
			self::$reader = self::newUser();
			self::$stranger = self::newUser();
		} catch (Throwable $e) {
			self::cleanUpUsers();
			FilesService::useImplementation(null);
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::cleanUpUsers();
			PostResponseProcessor::get()->runTasks();
		} finally {
			// after the cleanup, which deletes folders through the service
			FilesService::useImplementation(null);
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUpUsers(): void
	{
		foreach (['owner', 'reader', 'stranger'] as $user) {
			if (isset(self::$$user) && !self::$$user->isNew()) {
				User::delete(['id' => self::$$user->id]);
			}
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if ($this->noteBookIds) {
			NoteBook::delete(['id' => $this->noteBookIds]);
		}
		if ($this->addressBookIds) {
			Contact::delete(['addressBookId' => $this->addressBookIds]);
			AddressBook::delete(['id' => $this->addressBookIds]);
		}
		// The folders of deleted entities are deleted after the response, so with the implementation of this test
		PostResponseProcessor::get()->runTasks();
		if ($this->trashedFileIds) {
			static::deleteFromTrash($this->trashedFileIds);
		}
		go()->setAuthState($this->authState);
	}

	/**
	 * Delete files from the trash for good
	 *
	 * @param int[] $fileIds
	 */
	protected static function deleteFromTrash(array $fileIds): void
	{
		$entityTypeId = \go\core\orm\EntityType::findByName('File')->getId();
		foreach ($fileIds as $fileId) {
			\GO\Files\Model\TrashedItem::model()->findSingleByAttributes(['entityId' => $fileId, 'entityTypeId' => $entityTypeId])
				?->deletePermanently();
		}
	}

	protected static function newUser(): User
	{
		$name = uniqid('filesservice');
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

	/**
	 * Act as a user, also in the session of the old framework, which the old files module reads
	 */
	protected static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * A new note book. By default the owner may delete and the reader may read.
	 *
	 * @param int $readerLevel The level of the reader
	 */
	protected function noteBook(int $readerLevel = Acl::LEVEL_READ): NoteBook
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$noteBook = new NoteBook();
		$noteBook->name = uniqid('filesservice');
		$noteBook->setAcl([
			self::$owner->getPersonalGroup()->id => Acl::LEVEL_DELETE,
			self::$reader->getPersonalGroup()->id => $readerLevel
		]);
		$this->assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());
		$this->noteBookIds[] = $noteBook->id;

		return $noteBook;
	}

	/**
	 * The folder of a new note book
	 */
	protected function folder(int $readerLevel = Acl::LEVEL_READ): int
	{
		return FilesService::system()->entityFolder($this->noteBook($readerLevel))->id;
	}

	protected function contentOf(FilesService $service, int $fileId): string
	{
		return $service->blob($fileId)->getFile()->getContents();
	}

	/**
	 * The home folder is at the home directory of the user. Only the user and admins may ask for it.
	 */
	public function testHomeFolder(): void
	{
		// a user of its own, as the test deletes the home folder
		$user = self::newUser();
		$home = null;
		try {
			self::actAs($user->id);
			$home = FilesService::get()->homeFolder($user->id);
			$this->assertSame(User::findById($user->id, ['homeDir'])->homeDir, FilesService::get()->folderPath($home->id));
			$this->assertSame($home->id, FilesService::get()->homeFolder($user->id)->id, 'it is made once');

			self::actAs(self::$reader->id);
			try {
				FilesService::get()->homeFolder($user->id);
				$this->fail("Another user may not ask for the home folder");
			} catch (Forbidden) {
			}

			self::actAs(User::ID_SUPER_ADMIN);
			$this->assertSame($home->id, FilesService::get()->homeFolder($user->id)->id);
			$this->assertSame($home->id, FilesService::system()->homeFolder($user->id)->id);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			if ($home) {
				// the old module keeps home folders of deleted users
				FilesService::system()->deleteFolders([$home->id]);
			}
			User::delete(['id' => $user->id]);
		}
	}

	public function testEntityFolderIsCreatedAndStored(): void
	{
		$noteBook = $this->noteBook();
		$this->assertNull(FilesService::system()->entityFolder($noteBook, false));

		$folder = FilesService::system()->entityFolder($noteBook);
		$this->assertEquals($folder->id, $noteBook->filesFolderId);
		$this->assertEquals($folder->id, NoteBook::findById($noteBook->id)->filesFolderId, 'stored in the database');
		$this->assertEquals($noteBook->findAclId(), $folder->aclId, 'the folder has the ACL of the entity');

		$this->assertEquals($folder->id, FilesService::system()->entityFolder($noteBook)->id, 'the same folder again');
	}

	/**
	 * The path of a contact's folder has its name. A rename moves the folder with its files.
	 */
	public function testEntityFolderFollowsTheEntity(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$addressBook = new AddressBook();
		$addressBook->name = uniqid('filesservice');
		$this->assertTrue($addressBook->save(), $addressBook->getValidationErrorsAsString());
		$this->addressBookIds[] = $addressBook->id;

		$contact = new Contact();
		$contact->addressBookId = $addressBook->id;
		$contact->firstName = 'Before';
		$contact->lastName = uniqid('Rename');
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());

		$folder = FilesService::system()->entityFolder($contact);
		FilesService::system()->add($folder->id, 'moves along', 'along.txt');

		$contact = Contact::findById($contact->id);
		$contact->firstName = 'After';
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());

		$moved = FilesService::system()->entityFolder(Contact::findById($contact->id), false);
		$this->assertNotNull($moved);
		$this->assertStringContainsString('After', $moved->name);
		$this->assertSame(['along.txt'], array_map(fn(FileInfo $f) => $f->name, FilesService::system()->listFiles($moved->id)));
		$this->assertSame('moves along', $this->contentOf(FilesService::system(), FilesService::system()->listFiles($moved->id)[0]->id));
	}

	public function testEntityFolderPermissions(): void
	{
		$noteBook = $this->noteBook();

		self::actAs(self::$stranger->id);
		try {
			FilesService::get()->entityFolder(NoteBook::findById($noteBook->id), false);
			$this->fail('A user without access to the entity got its folder');
		} catch (Forbidden) {
		}

		self::actAs(self::$reader->id);
		try {
			FilesService::get()->entityFolder(NoteBook::findById($noteBook->id));
			$this->fail('A reader of the entity created its folder');
		} catch (Forbidden) {
		}

		self::actAs(self::$owner->id);
		$folder = FilesService::get()->entityFolder(NoteBook::findById($noteBook->id));

		self::actAs(self::$reader->id);
		$this->assertEquals($folder->id, FilesService::get()->entityFolder(NoteBook::findById($noteBook->id), false)->id);
	}

	public function testAddListAndRead(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$service = FilesService::get();

		$text = $service->add($folderId, 'Hello', 'hello.txt');
		$this->assertSame('hello.txt', $text->name);
		$this->assertSame(5, $text->size);
		$this->assertSame($folderId, $text->folderId);
		$this->assertSame('text/plain', $text->mediaType);

		$blob = Blob::fromString('From a blob ' . uniqid());
		$blob->name = 'x.txt';
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());
		$fromBlob = $service->add($folderId, $blob, 'blob.txt');
		$this->assertTrue(is_file($blob->path()), 'the blob stays');

		$tmp = \go\core\fs\File::tempFile('txt');
		$tmp->putContents('From a file');
		$fromFile = $service->add($folderId, $tmp, 'file.txt');
		$this->assertTrue($tmp->exists(), 'the file stays');
		$tmp->delete();

		$this->assertSame(['blob.txt', 'file.txt', 'hello.txt'], array_map(fn(FileInfo $f) => $f->name, $service->listFiles($folderId)));
		$this->assertSame('Hello', $this->contentOf($service, $text->id));
		$this->assertSame($blob->getFile()->getContents(), $this->contentOf($service, $fromBlob->id));
		$this->assertSame('From a file', $this->contentOf($service, $fromFile->id));
		$this->assertEquals($text, $service->getFile($text->id));
	}

	public function testOnExists(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$service = FilesService::get();

		$first = $service->add($folderId, 'one', 'a.txt');

		$renamed = $service->add($folderId, 'two', 'a.txt');
		$this->assertNotSame($first->id, $renamed->id);
		$this->assertSame('a (1).txt', $renamed->name);

		$replaced = $service->add($folderId, 'three', 'a.txt', OnExists::Replace);
		$this->assertSame($first->id, $replaced->id);
		$this->assertSame('three', $this->contentOf($service, $first->id));

		try {
			$service->add($folderId, 'four', 'a.txt', OnExists::Fail);
			$this->fail('An existing file was overwritten');
		} catch (FileExists) {
		}
		$this->assertSame('three', $this->contentOf($service, $first->id));
	}

	public function testInvalidName(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);

		$this->expectException(\InvalidArgumentException::class);
		FilesService::get()->add($folderId, 'x', '../x.txt');
	}

	public function testReadPermissions(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'secret', 'secret.txt');

		self::actAs(self::$reader->id);
		$this->assertSame('secret', $this->contentOf(FilesService::get(), $file->id));
		$this->assertCount(1, FilesService::get()->listFiles($folderId));

		self::actAs(self::$stranger->id);
		foreach ([
			'getFile' => fn(FilesService $s) => $s->getFile($file->id),
			'getFolder' => fn(FilesService $s) => $s->getFolder($folderId),
			'listFiles' => fn(FilesService $s) => $s->listFiles($folderId),
			'blob' => fn(FilesService $s) => $s->blob($file->id),
		] as $method => $call) {
			try {
				$call(FilesService::get());
				$this->fail($method . ' without access to the folder');
			} catch (Forbidden) {
			}
		}

		$this->assertSame('secret', $this->contentOf(FilesService::system(), $file->id), 'system() checks nothing');
	}

	public function testBlobIsReadableByTheUser(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'For the reader ' . uniqid(), 'r.txt');

		self::actAs(self::$reader->id);
		$blob = FilesService::get()->blob($file->id);
		$this->assertTrue($blob->mayRead(), 'like a download, the user may read the blob of a file they may read');
	}

	public function testWritePermissions(): void
	{
		$folderId = $this->folder();
		$otherFolderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'mine', 'mine.txt');

		self::actAs(self::$reader->id);
		foreach ([
			'add' => fn(FilesService $s) => $s->add($folderId, 'x', 'x.txt'),
			'replace' => fn(FilesService $s) => $s->add($folderId, 'x', 'mine.txt', OnExists::Replace),
			'moveContents' => fn(FilesService $s) => $s->moveContents($folderId, $otherFolderId),
		] as $method => $call) {
			try {
				$call(FilesService::get());
				$this->fail($method . ' with only read access');
			} catch (Forbidden) {
			}
		}

		self::actAs(self::$owner->id);
		$this->assertSame('mine', $this->contentOf(FilesService::get(), $file->id));
		$this->assertCount(1, FilesService::get()->listFiles($folderId));
	}

	public function testNotFound(): void
	{
		self::actAs(self::$owner->id);
		$this->expectException(NotFound::class);
		FilesService::get()->getFile(PHP_INT_MAX);
	}

	public function testQuota(): void
	{
		$folderId = $this->folder();
		self::actAs(User::ID_SUPER_ADMIN);
		$owner = User::findById(self::$owner->id);
		$owner->disk_quota = 1; // MB
		$this->assertTrue($owner->save(), $owner->getValidationErrorsAsString());

		try {
			self::actAs(self::$owner->id);
			$this->assertTrue(FilesService::get()->checkQuota(1000));
			$this->assertFalse(FilesService::get()->checkQuota(2 * 1024 * 1024));

			$this->expectException(QuotaExceeded::class);
			FilesService::get()->add($folderId, str_repeat('x', 2 * 1024 * 1024), 'big.txt');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			$owner = User::findById(self::$owner->id);
			$owner->disk_quota = null;
			$owner->save();
		}
	}

	public function testMoveContents(): void
	{
		$from = $this->folder();
		$to = $this->folder();
		self::actAs(self::$owner->id);
		$service = FilesService::get();
		$moved = $service->add($from, 'a', 'same.txt');
		$service->add($to, 'b', 'same.txt');

		$service->moveContents($from, $to);

		$this->assertSame([], $service->listFiles($from));
		$this->assertSame(['same (1).txt', 'same.txt'], array_map(fn(FileInfo $f) => $f->name, $service->listFiles($to)));
		$this->assertSame($to, $service->getFile($moved->id)->folderId, 'the file keeps its ID');
	}

	public function testFindFileByPath(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'by path', 'path.txt');
		$path = FilesService::get()->path($file->id);
		$this->assertStringEndsWith('/path.txt', $path);

		self::actAs(self::$reader->id);
		$this->assertEquals($file, FilesService::get()->findFileByPath($path));

		self::actAs(self::$stranger->id);
		foreach ([
			'findFileByPath' => fn(FilesService $s) => $s->findFileByPath($path),
			'path' => fn(FilesService $s) => $s->path($file->id),
		] as $method => $call) {
			try {
				$call(FilesService::get());
				$this->fail($method . ' without access to the folder');
			} catch (Forbidden) {
			}
		}

		foreach (['', $path . '.missing', '../' . $path] as $missing) {
			try {
				FilesService::system()->findFileByPath($missing);
				$this->fail('Found "' . $missing . '"');
			} catch (NotFound) {
			}
		}
	}

	public function testCopyContents(): void
	{
		$from = $this->folder();
		$to = $this->folder();
		self::actAs(self::$owner->id);
		$service = FilesService::get();
		$original = $service->add($from, 'a', 'same.txt');
		$service->add($to, 'b', 'same.txt');

		self::actAs(self::$reader->id);
		try {
			FilesService::get()->copyContents($from, $to);
			$this->fail('Copied into a folder with only read access');
		} catch (Forbidden) {
		}

		self::actAs(self::$owner->id);
		$service->copyContents($from, $to);

		$this->assertEquals([$original], $service->listFiles($from), 'the original stays');
		$copies = $service->listFiles($to);
		$this->assertSame(['same (1).txt', 'same.txt'], array_map(fn(FileInfo $f) => $f->name, $copies));
		$this->assertNotSame($original->id, $copies[0]->id);
		$this->assertSame('a', $this->contentOf($service, $copies[0]->id));
		$this->assertSame('b', $this->contentOf($service, $copies[1]->id));
	}

	public function testReplace(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'old', 'replace.txt');

		foreach ([self::$reader, self::$stranger] as $user) {
			self::actAs($user->id);
			try {
				FilesService::get()->replace($file->id, 'not allowed');
				$this->fail('Replaced without write access');
			} catch (Forbidden) {
			}
		}

		self::actAs(self::$owner->id);
		$replaced = FilesService::get()->replace($file->id, 'new content');
		$this->assertSame($file->id, $replaced->id);
		$this->assertSame(11, $replaced->size);
		$this->assertSame('new content', FilesService::get()->contents($file->id));
		$this->assertCount(1, FilesService::get()->listFiles($folderId));
	}

	public function testContents(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'BEGIN:VCARD', 'card.vcf');

		self::actAs(self::$reader->id);
		$this->assertSame('BEGIN:VCARD', FilesService::get()->contents($file->id));

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->contents($file->id);
	}

	public function testFolderPath(): void
	{
		$folderId = $this->folder();
		$path = FilesService::system()->folderPath($folderId);

		self::actAs(self::$reader->id);
		$this->assertSame($folderId, FilesService::get()->findFolderByPath($path)->id);
		$this->assertSame($path, FilesService::get()->folderPath($folderId));

		try {
			FilesService::system()->findFolderByPath($path . '/missing');
			$this->fail('Found a folder that does not exist');
		} catch (NotFound) {
		}

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->findFolderByPath($path);
	}

	public function testEnsureFolder(): void
	{
		$noteBook = $this->noteBook();
		$base = FilesService::system()->folderPath(FilesService::system()->entityFolder($noteBook)->id);
		$path = $base . '/' . uniqid('ensure') . '/sub';

		$folder = FilesService::system()->ensureFolder($path, $noteBook->findAclId());
		$this->assertSame('sub', $folder->name);
		$this->assertEquals($noteBook->findAclId(), $folder->aclId);
		$this->assertSame($folder->id, FilesService::system()->ensureFolder($path . '/')->id, 'the same folder again');

		self::actAs(self::$owner->id);
		$created = FilesService::get()->ensureFolder($path . '/mine');
		$this->assertSame($folder->id, $created->parentId);

		self::actAs(self::$reader->id);
		$this->assertSame($created->id, FilesService::get()->ensureFolder($path . '/mine')->id, 'reading an existing folder');
		try {
			FilesService::get()->ensureFolder($path . '/not-mine');
			$this->fail('Created a folder with only read access');
		} catch (Forbidden) {
		}

		try {
			FilesService::get()->ensureFolder($path . '/acl', $noteBook->findAclId());
			$this->fail('A user gave a folder an ACL');
		} catch (\LogicException) {
		}

		foreach (['', $base . '/../x', $base . '//x'] as $invalid) {
			try {
				FilesService::system()->ensureFolder($invalid);
				$this->fail('Created "' . $invalid . '"');
			} catch (\InvalidArgumentException) {
			}
		}
	}

	public function testDeleteFolders(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'gone', 'gone.txt');

		FilesService::system()->deleteFolders([$folderId, 0]);

		foreach ([fn() => FilesService::system()->getFolder($folderId), fn() => FilesService::system()->getFile($file->id)] as $call) {
			try {
				$call();
				$this->fail('Still there after deleting the folder');
			} catch (NotFound) {
			}
		}
	}

	/**
	 * Everyone who edits a document together shares the lock of the editor: whoever presents its ID holds it
	 */
	public function testEditorLock(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'old', 'edit.docx');
		$this->assertNull($file->lock);

		// An editor locks a file that it opens, also for a user who may only read it
		self::actAs(self::$reader->id);
		$locked = FilesService::get()->lock($file->id, 'editor-1');
		$this->assertSame('editor-1', $locked->lock->id);
		$this->assertSame((int) self::$reader->id, $locked->lock->userId);
		$this->assertFalse($locked->lock->isUserLock());
		$this->assertEqualsWithDelta(time() + FileLock::LENGTH, $locked->lock->expiresAt->getTimestamp(), 5);
		$this->assertFalse($locked->isLockedForCurrentUser());

		self::actAs(self::$owner->id);
		$this->assertTrue(FilesService::get()->getFile($file->id)->isLockedForCurrentUser());
		foreach ([
			'replace' => fn() => FilesService::get()->replace($file->id, 'new'),
			'replace with another lock ID' => fn() => FilesService::get()->replace($file->id, 'new', 'editor-2'),
			'rename' => fn() => FilesService::get()->rename($file->id, 'renamed.docx'),
			'delete' => fn() => FilesService::get()->delete($file->id),
			'lock' => fn() => FilesService::get()->lock($file->id, 'editor-2'),
			'unlock' => fn() => FilesService::get()->unlock($file->id, 'editor-2'),
		] as $method => $call) {
			try {
				$call();
				$this->fail($method . ' of a file that another user locked');
			} catch (FileLocked) {
			}
		}
		$this->assertSame('old', FilesService::get()->contents($file->id));

		// With the ID of the lock, the owner edits in the same session
		$replaced = FilesService::get()->replace($file->id, 'new', 'editor-1');
		$this->assertSame('new', FilesService::get()->contents($file->id));
		$this->assertSame('editor-1', $replaced->lock->id, 'the lock stays');
		$this->assertSame((int) self::$reader->id, $replaced->lock->userId);

		$this->assertSame('editor-1', FilesService::get()->lock($file->id, 'editor-1')->lock->id, 'refreshing with the same ID');
		$relocked = FilesService::get()->lock($file->id, 'editor-2', 'editor-1');
		$this->assertSame('editor-2', $relocked->lock->id, 'replaced with the old lock ID');
		$this->assertSame((int) self::$owner->id, $relocked->lock->userId);

		self::actAs(self::$reader->id);
		try {
			FilesService::get()->unlock($file->id, 'editor-1');
			$this->fail('Unlocked with an old lock ID');
		} catch (FileLocked) {
		}
		$this->assertNull(FilesService::get()->unlock($file->id, 'editor-2')->lock);
		$this->assertNull(FilesService::get()->unlock($file->id, 'editor-2')->lock, 'unlocking a file without lock');

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->lock($file->id, 'editor-3');
	}

	public function testReplaceRaisesTheVersion(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'v1', 'version.txt');
		$this->assertSame('txt', $file->extension());

		$replaced = FilesService::get()->replace($file->id, 'v2');
		$this->assertGreaterThan($file->version, $replaced->version);
		$this->assertSame($replaced->version, FilesService::get()->getFile($file->id)->version);
	}

	public function testPermissionLevel(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'x', 'level.txt');

		$this->assertSame(Acl::LEVEL_DELETE, FilesService::get()->permissionLevel($file->id));
		self::actAs(self::$reader->id);
		$this->assertSame(Acl::LEVEL_READ, FilesService::get()->permissionLevel($file->id));
		self::actAs(self::$stranger->id);
		$this->assertSame(0, FilesService::get()->permissionLevel($file->id));
		$this->assertSame(Acl::LEVEL_MANAGE, FilesService::system()->permissionLevel($file->id));

		self::actAs(self::$owner->id);
		$this->assertSame(Acl::LEVEL_DELETE, FilesService::get()->folderPermissionLevel($folderId));
		self::actAs(self::$reader->id);
		$this->assertSame(Acl::LEVEL_READ, FilesService::get()->folderPermissionLevel($folderId));
	}

	public function testFindFileInFolder(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'x', 'find.txt');

		self::actAs(self::$reader->id);
		$this->assertSame($file->id, FilesService::get()->findFileInFolder($folderId, 'find.txt')->id);
		$this->assertNull(FilesService::get()->findFileInFolder($folderId, 'other.txt'));

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->findFileInFolder($folderId, 'find.txt');
	}

	public function testIsEmpty(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$this->assertTrue(FilesService::get()->isEmpty($folderId));

		$subfolder = FilesService::get()->ensureFolder(FilesService::get()->folderPath($folderId) . '/sub');
		$this->assertFalse(FilesService::get()->isEmpty($folderId), 'a subfolder is content');
		$this->assertTrue(FilesService::get()->isEmpty($subfolder->id));

		FilesService::get()->add($subfolder->id, 'x', 'file.txt');
		$this->assertFalse(FilesService::get()->isEmpty($subfolder->id));

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->isEmpty($folderId);
	}

	public function testOutput(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'downloaded', 'output.txt');

		self::actAs(self::$reader->id);
		ob_start();
		try {
			FilesService::get()->output($file->id);
		} finally {
			$output = ob_get_clean();
		}
		$this->assertSame('downloaded', $output);

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->output($file->id);
	}

	public function testRename(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'a', 'a.txt');
		FilesService::get()->add($folderId, 'b', 'b.txt');

		try {
			FilesService::get()->rename($file->id, 'b.txt');
			$this->fail('Renamed to the name of another file');
		} catch (FileExists) {
		}
		foreach (['', '../c.txt', 'c/d.txt'] as $invalid) {
			try {
				FilesService::get()->rename($file->id, $invalid);
				$this->fail('Renamed to "' . $invalid . '"');
			} catch (\InvalidArgumentException) {
			}
		}

		self::actAs(self::$reader->id);
		try {
			FilesService::get()->rename($file->id, 'c.txt');
			$this->fail('Renamed with only read access');
		} catch (Forbidden) {
		}

		self::actAs(self::$owner->id);
		$this->assertSame('c.txt', FilesService::get()->rename($file->id, 'c.txt')->name);
		$this->assertSame('a', FilesService::get()->contents($file->id));
		$this->assertSame($file->id, FilesService::get()->findFileInFolder($folderId, 'c.txt')->id);
	}

	/**
	 * Who may only add files adds a copy with a number, but doesn't replace what's there
	 */
	public function testCreatePermission(): void
	{
		$folderId = $this->folder(Acl::LEVEL_CREATE);
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'mine', 'mine.txt');

		self::actAs(self::$reader->id);
		$this->assertSame('mine (1).txt', FilesService::get()->add($folderId, 'theirs', 'mine.txt')->name);
		try {
			FilesService::get()->add($folderId, 'theirs', 'mine.txt', OnExists::Replace);
			$this->fail('Replaced a file with only create access');
		} catch (Forbidden) {
		}
		$this->assertSame('mine', FilesService::get()->contents($file->id));
	}

	/**
	 * Moving the files out of a folder deletes them there
	 */
	public function testMoveContentsNeedsDeletePermission(): void
	{
		$from = $this->folder();
		$to = $this->folder(Acl::LEVEL_DELETE);
		self::actAs(self::$owner->id);
		FilesService::get()->add($from, 'stays', 'stays.txt');

		self::actAs(self::$reader->id);
		try {
			FilesService::get()->moveContents($from, $to);
			$this->fail('Moved the files out of a folder with only read access');
		} catch (Forbidden) {
		}
		$this->assertCount(1, FilesService::get()->listFiles($from));
		$this->assertSame([], FilesService::get()->listFiles($to));
	}

	public function testDeletePermission(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'x', 'delete.txt');

		foreach ([self::$reader, self::$stranger] as $user) {
			self::actAs($user->id);
			try {
				FilesService::get()->delete($file->id);
				$this->fail('Deleted without delete access');
			} catch (Forbidden) {
			}
		}

		self::actAs(self::$owner->id);
		FilesService::get()->delete($file->id);
		$this->trashedFileIds[] = $file->id;
		$this->assertSame([], FilesService::get()->listFiles($folderId));
	}

	/**
	 * Deleting an entity deletes its folder, after the response
	 */
	public function testDeletingTheEntityDeletesItsFolder(): void
	{
		$noteBook = $this->noteBook();
		$folder = FilesService::system()->entityFolder($noteBook);
		$file = FilesService::system()->add($folder->id, 'x', 'with the entity.txt');

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue(NoteBook::delete(['id' => $noteBook->id]));
		PostResponseProcessor::get()->runTasks();

		foreach ([fn() => FilesService::system()->getFolder($folder->id), fn() => FilesService::system()->getFile($file->id)] as $call) {
			try {
				$call();
				$this->fail('Still there after deleting the entity');
			} catch (NotFound) {
			}
		}
	}

	/**
	 * The folder of a contact that moves to another address book gets the permissions of that book, also in its subfolders
	 */
	public function testEntityFolderTakesThePermissionsOfTheEntity(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$books = [];
		foreach ([self::$reader, self::$owner] as $user) {
			$addressBook = new AddressBook();
			$addressBook->name = uniqid('filesservice');
			$addressBook->setAcl([$user->getPersonalGroup()->id => Acl::LEVEL_DELETE]);
			$this->assertTrue($addressBook->save(), $addressBook->getValidationErrorsAsString());
			$this->addressBookIds[] = $addressBook->id;
			$books[] = $addressBook;
		}

		$contact = new Contact();
		$contact->addressBookId = $books[0]->id;
		$contact->firstName = 'Moves';
		$contact->lastName = uniqid('Book');
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());

		$folder = FilesService::system()->entityFolder($contact);
		$file = FilesService::system()->add($folder->id, 'private', 'moves.txt');
		$subfolder = FilesService::system()->ensureFolder(FilesService::system()->folderPath($folder->id) . '/sub');
		$inSubfolder = FilesService::system()->add($subfolder->id, 'private', 'deeper.txt');

		$contact = Contact::findById($contact->id);
		$contact->addressBookId = $books[1]->id;
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());

		// only after the move: the levels are cached for the request
		self::actAs(self::$reader->id);
		foreach ([$file->id, $inSubfolder->id] as $fileId) {
			try {
				FilesService::get()->contents($fileId);
				$this->fail('The reader of the old address book still reads file ' . $fileId);
			} catch (Forbidden) {
			}
		}

		self::actAs(self::$owner->id);
		$this->assertSame('private', FilesService::get()->contents($file->id));
		$this->assertSame('private', FilesService::get()->contents($inSubfolder->id));
	}
}
