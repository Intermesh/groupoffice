<?php
namespace go\modules\community\mcp\tool;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\core\util\ActiveItem;
use go\modules\community\mcp\McpFixtureTrait;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\Server;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../McpFixtureTrait.php';

/**
 * get_active_item only returns an item of an entity type picked for the key, that the user may still read
 */
class GetActiveItemTest extends TestCase
{
	use McpFixtureTrait;

	private $authState;
	private static McpKey $noteKey;
	private static McpKey $bookKey;
	private static NoteBook $sharedBook;
	private static NoteBook $privateBook;
	private static Note $sharedNote;
	private static Note $privateNote;

	public static function setUpBeforeClass(): void
	{
		self::setUpMcp();
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$noteKey = self::createMcpKey(['Note' => false]);
			self::$bookKey = self::createMcpKey(['NoteBook' => false]);

			self::$sharedBook = self::createBook([self::$mcpUser->getPersonalGroup()->id => Acl::LEVEL_READ]);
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
		if (isset(self::$mcpUser)) {
			ActiveItem::clear(self::$mcpUser->id);
		}
		go()->setAuthState($authState);
		self::tearDownMcp();
	}

	private static function createBook(array $acl): NoteBook
	{
		$book = new NoteBook();
		$book->name = uniqid('mcpactivebook');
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
		go()->setAuthState(new TemporaryState(self::$mcpUser->id));
		ActiveItem::clear(self::$mcpUser->id);
	}

	protected function tearDown(): void
	{
		ActiveItem::clear(self::$mcpUser->id);
		go()->setAuthState($this->authState);
	}

	/**
	 * Call get_active_item like an AI client
	 */
	private function getActiveItem(McpKey $key): array
	{
		$response = (new Server($key))->handle([
			'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
			'params' => ['name' => 'get_active_item', 'arguments' => []]
		]);
		$this->assertArrayHasKey('result', $response['body'], json_encode($response['body']));
		$this->assertFalse($response['body']['result']['isError'], json_encode($response['body']));
		return $response['body']['result']['structuredContent'];
	}

	public function testEveryKeyHasTheTool(): void
	{
		$response = (new Server(self::$bookKey))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
		$names = array_column($response['body']['result']['tools'], 'name');
		$this->assertContains('get_active_item', $names);
	}

	public function testInstructionsMentionTheTool(): void
	{
		$this->assertStringContainsString('get_active_item', (new Server(self::$noteKey))->getInstructions());
	}

	public function testNothingOpened(): void
	{
		$result = $this->getActiveItem(self::$noteKey);

		$this->assertNull($result['activeItem']);
		$this->assertNotEmpty($result['reason']);
	}

	public function testReturnsReferenceOfReadableItem(): void
	{
		ActiveItem::set(self::$mcpUser->id, 'Note', self::$sharedNote->id, 'Title from the client');

		$item = $this->getActiveItem(self::$noteKey)['activeItem'];

		$this->assertSame('Note', $item['entity']);
		$this->assertSame((string) self::$sharedNote->id, $item['id']);
		// The title of the note itself, not the one of the client
		$this->assertSame('Shared note', $item['title']);
		$this->assertLessThan(5, $item['secondsAgo']);
		$this->assertArrayNotHasKey('content', $item);
	}

	public function testItemTheUserMayNotReadIsNotReturned(): void
	{
		ActiveItem::set(self::$mcpUser->id, 'Note', self::$privateNote->id, 'Private note');

		$result = $this->getActiveItem(self::$noteKey);

		$this->assertNull($result['activeItem']);
		$this->assertStringNotContainsString('Private note', json_encode($result));
	}

	public function testItemOfEntityTypeNotPickedForKeyIsNotReturned(): void
	{
		ActiveItem::set(self::$mcpUser->id, 'Note', self::$sharedNote->id, 'Shared note');

		$result = $this->getActiveItem(self::$bookKey);

		$this->assertNull($result['activeItem']);
		$this->assertStringNotContainsString('Shared note', json_encode($result));
	}

	public function testExpiredItemIsNotReturned(): void
	{
		go()->getCache()->set('active-item-' . self::$mcpUser->id, [
			'entity' => 'Note',
			'id' => (string) self::$sharedNote->id,
			'title' => 'Shared note',
			'time' => time() - ActiveItem::TTL - 1
		]);

		$this->assertNull($this->getActiveItem(self::$noteKey)['activeItem']);
	}

	public function testEmailOfAccountNotPickedForKeyIsNotReturned(): void
	{
		ActiveItem::set(self::$mcpUser->id, 'Email', ['accountId' => '1', 'mailbox' => 'INBOX', 'uid' => 1], 'Secret subject');

		$result = $this->getActiveItem(self::$noteKey);

		$this->assertNull($result['activeItem']);
		$this->assertStringNotContainsString('Secret subject', json_encode($result));
	}
}
