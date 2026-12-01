<?php
namespace go\core\util;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The active item is a reference per user in the cache, and is only resolved to an entity the user may read
 */
class ActiveItemTest extends TestCase
{
	private $authState;
	private static User $user;
	private static NoteBook $sharedBook;
	private static NoteBook $privateBook;
	private static Note $sharedNote;
	private static Note $privateNote;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$name = uniqid('activeitem');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::assertTrue(self::$user->save(), self::$user->getValidationErrorsAsString());

			self::$sharedBook = self::createBook([self::$user->getPersonalGroup()->id => Acl::LEVEL_READ]);
			self::$privateBook = self::createBook([]);
			self::$sharedNote = self::createNote(self::$sharedBook, 'Shared note');
			self::$privateNote = self::createNote(self::$privateBook, 'Private note');
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (['sharedBook', 'privateBook'] as $prop) {
			if (isset(self::$$prop)) {
				Note::delete(['noteBookId' => self::$$prop->id]);
				NoteBook::delete(['id' => self::$$prop->id]);
			}
		}
		if (isset(self::$user)) {
			ActiveItem::clear(self::$user->id);
			User::delete(['id' => self::$user->id]);
		}
		go()->setAuthState($authState);
	}

	private static function createBook(array $acl): NoteBook
	{
		$book = new NoteBook();
		$book->name = uniqid('activeitembook');
		$book->setAcl($acl);
		self::assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private static function createNote(NoteBook $book, string $name): Note
	{
		$note = new Note();
		$note->noteBookId = $book->id;
		$note->name = $name;
		$note->content = 'Content of ' . $name;
		self::assertTrue($note->save(), $note->getValidationErrorsAsString());
		return $note;
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(self::$user->id));
		ActiveItem::clear(self::$user->id);
	}

	protected function tearDown(): void
	{
		ActiveItem::clear(self::$user->id);
		go()->setAuthState($this->authState);
	}

	public function testNothingOpened(): void
	{
		$this->assertNull(ActiveItem::get(self::$user->id));
	}

	public function testStoresAReferenceOnly(): void
	{
		ActiveItem::set(self::$user->id, 'Note', self::$sharedNote->id, 'Shared note');

		$item = ActiveItem::get(self::$user->id);
		$this->assertSame('Note', $item['entity']);
		$this->assertSame((string) self::$sharedNote->id, $item['id']);
		$this->assertSame('Shared note', $item['title']);
		$this->assertEqualsWithDelta(time(), $item['time'], 5);
		$this->assertSame(['entity', 'id', 'title', 'time'], array_keys($item));
	}

	public function testLastWriteWins(): void
	{
		ActiveItem::set(self::$user->id, 'Note', self::$sharedNote->id, 'First');
		ActiveItem::set(self::$user->id, 'Note', self::$privateNote->id, 'Second');

		$item = ActiveItem::get(self::$user->id);
		$this->assertSame((string) self::$privateNote->id, $item['id']);
		$this->assertSame('Second', $item['title']);
	}

	public function testItemsArePerUser(): void
	{
		ActiveItem::set(self::$user->id, 'Note', self::$sharedNote->id, 'Shared note');

		$this->assertNull(ActiveItem::get(User::ID_SUPER_ADMIN));
	}

	public function testExpiredItemIsIgnored(): void
	{
		// A cache that doesn't expire items itself, like the memory of the request, still has the old item
		go()->getCache()->set('active-item-' . self::$user->id, [
			'entity' => 'Note',
			'id' => (string) self::$sharedNote->id,
			'title' => 'Old',
			'time' => time() - ActiveItem::TTL - 1
		]);

		$this->assertNull(ActiveItem::get(self::$user->id));
	}

	public function testTitleIsCut(): void
	{
		ActiveItem::set(self::$user->id, 'Note', self::$sharedNote->id, str_repeat('a', 500));

		$this->assertSame(ActiveItem::MAX_TITLE_LENGTH, mb_strlen(ActiveItem::get(self::$user->id)['title']));
	}

	public function testIdWithMoreParts(): void
	{
		$id = ['accountId' => '1', 'mailbox' => 'INBOX/Sub folder', 'uid' => 12];
		ActiveItem::set(self::$user->id, 'Email', $id, 'Subject');

		$this->assertSame($id, ActiveItem::get(self::$user->id)['id']);
	}

	public static function invalidItems(): array
	{
		return [
			'entity with a backslash' => ['go\\core\\model\\User', '1'],
			'empty entity' => ['', '1'],
			'empty id' => ['Note', ''],
			'list as id' => ['Note', ['1', '2']],
			'nested id' => ['Email', ['accountId' => ['1']]],
			'boolean in id' => ['Email', ['uid' => true]],
			'invalid key in id' => ['Email', ['a b' => '1']],
			'too long id' => ['Note', str_repeat('1', ActiveItem::MAX_ID_LENGTH + 1)]
		];
	}

	#[DataProvider('invalidItems')]
	public function testInvalidItemIsRefused(string $entity, string|array $id): void
	{
		$this->expectException(\InvalidArgumentException::class);
		ActiveItem::set(self::$user->id, $entity, $id, 'Title');
	}

	public function testFindEntityReturnsReadableEntity(): void
	{
		$entity = ActiveItem::findEntity(['entity' => 'Note', 'id' => (string) self::$sharedNote->id]);

		$this->assertInstanceOf(Note::class, $entity);
		$this->assertEquals(self::$sharedNote->id, $entity->id);
	}

	public function testFindEntityChecksPermissions(): void
	{
		$this->assertNull(ActiveItem::findEntity(['entity' => 'Note', 'id' => (string) self::$privateNote->id]));
	}

	public function testFindEntityOfMissingOrOtherItem(): void
	{
		$this->assertNull(ActiveItem::findEntity(['entity' => 'Note', 'id' => '999999999']));
		$this->assertNull(ActiveItem::findEntity(['entity' => 'NoSuchEntity', 'id' => '1']));
		$this->assertNull(ActiveItem::findEntity(['entity' => 'Email', 'id' => ['accountId' => '1', 'mailbox' => 'INBOX', 'uid' => 1]]));
	}
}
