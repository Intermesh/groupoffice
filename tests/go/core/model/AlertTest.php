<?php
namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\controller\Alert as AlertController;
use go\core\util\DateTime;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;

/**
 * The e-mail of an alert holds the name and text of its item. A user may not point an alert to an item they can't
 * read, and no e-mail may be sent for such an item (GHSA-5pgr-9834-3ppg).
 */
class AlertTest extends TestCase
{
	private static $authState;
	private static User $user;
	private static NoteBook $privateBook;
	private static NoteBook $sharedBook;
	private static Note $privateNote;
	private static Note $sharedNote;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$name = uniqid('alertuser');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::$user->mail_reminders = true;
			self::assertTrue(self::$user->save(), self::$user->getValidationErrorsAsString());

			self::$privateBook = self::createBook([Group::ID_ADMINS => Acl::LEVEL_MANAGE]);
			self::$sharedBook = self::createBook([
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$user->getPersonalGroup()->id => Acl::LEVEL_READ
			]);
			self::$privateNote = self::createNote(self::$privateBook, 'The safe code is 4711');
			self::$sharedNote = self::createNote(self::$sharedBook, 'Shared text');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	private static function createBook(array $acl): NoteBook
	{
		$book = new NoteBook();
		$book->name = uniqid('alertbook');
		$book->setAcl($acl);
		self::assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private static function createNote(NoteBook $book, string $content): Note
	{
		$note = new Note();
		$note->noteBookId = $book->id;
		$note->name = uniqid('alertnote');
		$note->content = $content;
		self::assertTrue($note->save(), $note->getValidationErrorsAsString());
		return $note;
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset(self::$user->id)) {
			Alert::delete((new \go\core\orm\Query())->where(['userId' => self::$user->id])->setData(['preventDismiss' => true]));
		}
		foreach ([self::$privateBook ?? null, self::$sharedBook ?? null] as $book) {
			if (isset($book->id)) {
				NoteBook::delete(['id' => $book->id]);
			}
		}
		if (isset(self::$user->id)) {
			User::delete(['id' => self::$user->id]);
		}
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
	}

	/**
	 * An alert for the user, as the server makes it
	 */
	private function createAlert(Note $note): Alert
	{
		$alert = $note->createAlert(new DateTime("-1 minute"), '1', self::$user->id);
		$alert->staleAt = new DateTime("+2 days");
		$this->assertTrue($alert->save(), $alert->getValidationErrorsAsString());
		return $alert;
	}

	public function testUserCantPointAlertToAnotherItem(): void
	{
		$alert = $this->createAlert(self::$sharedNote);
		$alert->tag = 'mention';
		$this->assertTrue($alert->save());

		go()->setAuthState(new TemporaryState(self::$user->id));

		(new AlertController())->set(['update' => [$alert->id => [
			'entityId' => (string) self::$privateNote->id,
			'tag' => '1',
			'isSent' => false,
			'triggerAt' => (new DateTime("-1 minute"))->format('c')
		]]]);

		$stored = Alert::findById($alert->id);
		$this->assertEquals(self::$sharedNote->id, $stored->entityId);
		$this->assertSame('mention', $stored->tag);
	}

	/**
	 * The search record that the e-mail is made of, as {@see Alert::sendMail()} finds it
	 */
	private function searchRecordFor(Alert $alert): ?Search
	{
		$method = new \ReflectionMethod(Alert::class, 'findSearchRecordForUser');
		return $method->invoke($alert);
	}

	public function testNoMailForItemTheUserMayNotRead(): void
	{
		$alert = $this->createAlert(self::$privateNote);

		$this->assertNull($this->searchRecordFor($alert));

		// Doesn't fail and doesn't send
		$alert->sendMail();
		$this->assertTrue((bool) Alert::findById($alert->id)->isSent);
	}

	public function testMailForItemTheUserMayRead(): void
	{
		$record = $this->searchRecordFor($this->createAlert(self::$sharedNote));

		$this->assertNotNull($record);
		$this->assertSame(self::$sharedNote->name, $record->name);
	}
}
