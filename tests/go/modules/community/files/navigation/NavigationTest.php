<?php

namespace go\modules\community\files\navigation;

use go\core\model\Acl;
use go\core\model\User;
use go\core\util\ArrayObject;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileNodeTestCase;
use go\modules\community\notes\model\NoteBook;

require_once __DIR__ . '/../model/FileNodeTestCase.php';

/**
 * A navigation of note books for the test: "testnavigation" → "books" → the note books the user may read
 */
class TestNavigation extends NavigationProvider
{
	/** @var int[] The note books of the test, null when the test isn't running */
	public static ?array $bookIds = null;

	/**
	 * Listener of {@see Navigation::EVENT_PROVIDERS}, only while the test runs
	 */
	public static function onProviders(ArrayObject $providers): void
	{
		if (self::$bookIds !== null) {
			$providers[] = self::class;
		}
	}

	public function id(): string
	{
		return 'testnavigation';
	}

	public function name(): string
	{
		return 'Test navigation';
	}

	public function children(array $path): ?array
	{
		if ($path === []) {
			return [new NavigationItem('books', 'Note books')];
		}
		if ($path !== ['books']) {
			return null;
		}
		$books = NoteBook::find()->filter(['permissionLevel' => Acl::LEVEL_READ])
			->where('id', 'IN', self::$bookIds ?: [0])->orderBy(['name' => 'ASC'])->all();
		return array_map(fn(NoteBook $book) => new NavigationItem((string) $book->id, $book->name, $book), $books);
	}
}

/**
 * The navigation that modules add, through FileNode/navigation
 */
class NavigationTest extends FileNodeTestCase
{
	private NoteBook $shared;
	private NoteBook $private;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		// only for this request; it only answers while the test runs
		Navigation::on(Navigation::EVENT_PROVIDERS, TestNavigation::class, 'onProviders');
	}

	protected function setUp(): void
	{
		parent::setUp();
		self::actAs(User::ID_SUPER_ADMIN);
		$this->shared = $this->noteBook('Shared', [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->private = $this->noteBook('Private ' . uniqid(), []);
		TestNavigation::$bookIds = [$this->shared->id, $this->private->id];
	}

	protected function tearDown(): void
	{
		TestNavigation::$bookIds = null;
		self::actAs(User::ID_SUPER_ADMIN);
		NoteBook::delete(['id' => [$this->shared->id, $this->private->id]]);
		parent::tearDown();
	}

	private function noteBook(string $name, array $acl): NoteBook
	{
		$book = new NoteBook();
		$book->name = $name;
		$book->setAcl($acl);
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	/**
	 * The folder of a note book, in the test root, with the ACL of the book or another
	 */
	private function folderOf(NoteBook $book, ?int $aclId = null): string
	{
		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => uniqid('book'), 'parentId' => $this->root->id]);
		$folder->setEntityInternal(NoteBook::entityType()->getId(), (int) $book->id);
		$folder->setAclIdInternal($aclId ?? $book->findAclId());
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		return $folder->id;
	}

	private function navigation(int $userId, ?string $id): array
	{
		return $this->call($userId, 'FileNode/navigation', ['id' => $id]);
	}

	/**
	 * The type of the error of FileNode/navigation, null when there's none
	 */
	private function navigationError(int $userId, string $id): ?string
	{
		self::actAs($userId);
		try {
			ob_start();
			(new \go\core\jmap\Router())->run([['FileNode/navigation', ['id' => $id], 'c1']], false);
			ob_end_clean();
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
		$responses = \go\core\jmap\Response::get()->getData();
		$response = json_decode(json_encode(end($responses)), true);
		$this->assertStringNotContainsString($this->private->name, json_encode($response));
		return $response[0] === 'error' ? $response[1]['type'] : null;
	}

	public function testTheReaderSeesTheEntitiesTheyMayRead(): void
	{
		$folderId = $this->folderOf($this->shared);

		$roots = $this->navigation(self::$reader->id, null)['list'];
		$this->assertContains(['id' => 'testnavigation', 'name' => 'Test navigation', 'hasChildren' => true,
			'folderId' => null, 'entity' => null, 'entityId' => null], $roots);

		$this->assertSame([['id' => 'testnavigation/books', 'name' => 'Note books', 'hasChildren' => true,
			'folderId' => null, 'entity' => null, 'entityId' => null]], $this->navigation(self::$reader->id, 'testnavigation')['list']);

		$response = $this->navigation(self::$reader->id, 'testnavigation/books');
		$this->assertSame([['id' => 'testnavigation/books/' . $this->shared->id, 'name' => 'Shared', 'hasChildren' => false,
			'folderId' => $folderId, 'entity' => 'NoteBook', 'entityId' => (string) $this->shared->id]], $response['list']);
		$this->assertStringNotContainsString($this->private->name, json_encode($response));
	}

	public function testAnEntityWithoutFolderHasNone(): void
	{
		$list = $this->navigation(self::$reader->id, 'testnavigation/books')['list'];
		$this->assertNull($list[0]['folderId']);
		$this->assertNull(FileNode::find()->where('entityTypeId', '=', NoteBook::entityType()->getId())
			->andWhere('entityId', '=', $this->shared->id)->single(), 'navigating creates no folder');
	}

	/**
	 * Only a folder that the user may read is given
	 */
	public function testAFolderTheUserMayNotReadIsNotGiven(): void
	{
		$this->folderOf($this->shared, $this->private->findAclId());
		$this->assertNull($this->navigation(self::$reader->id, 'testnavigation/books')['list'][0]['folderId']);
	}

	public function testAPathThatDoesNotExistIsNotFound(): void
	{
		foreach (['nothing', 'testnavigation/nothing', 'testnavigation//books', 'testnavigation/books/' . $this->shared->id] as $id) {
			$this->assertSame('notFound', $this->navigationError(self::$reader->id, $id), $id);
		}
	}

	/**
	 * Only providers that are there for the user are listed
	 */
	public function testAProviderThatIsNotThereIsNotListed(): void
	{
		TestNavigation::$bookIds = null;
		$ids = array_column($this->navigation(self::$reader->id, null)['list'], 'id');
		$this->assertNotContains('testnavigation', $ids);
		$this->assertSame('notFound', $this->navigationError(self::$reader->id, 'testnavigation'));
	}

	public function testALeafHasChildrenWhenItsFolderHasFolders(): void
	{
		$hasChildren = fn() => $this->navigation(self::$reader->id, 'testnavigation/books')['list'][0]['hasChildren'];
		$folderId = $this->folderOf($this->shared);
		$this->assertFalse($hasChildren());
		$this->folder('sub', $folderId);
		$this->assertTrue($hasChildren());
	}
}
