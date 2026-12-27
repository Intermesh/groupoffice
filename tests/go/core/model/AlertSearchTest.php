<?php
namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\controller\Alert as AlertController;
use go\core\util\DateTime;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use go\modules\community\tasks\model\Task;
use PHPUnit\Framework\TestCase;

/**
 * Alert/get and the push message hold the name and text of the item of an alert. They may only do so when the user of
 * the alert can read the item, and a client may not point an alert to another kind of item.
 */
class AlertSearchTest extends TestCase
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
			$name = uniqid('alertsearch');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::assertTrue(self::$user->save(), self::$user->getValidationErrorsAsString());

			self::$privateBook = self::createBook([Group::ID_ADMINS => Acl::LEVEL_MANAGE]);
			self::$sharedBook = self::createBook([
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$user->getPersonalGroup()->id => Acl::LEVEL_READ
			]);
			self::$privateNote = self::createNote(self::$privateBook);
			self::$sharedNote = self::createNote(self::$sharedBook);
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	private static function createBook(array $acl): NoteBook
	{
		$book = new NoteBook();
		$book->name = uniqid('alertsearchbook');
		$book->setAcl($acl);
		self::assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private static function createNote(NoteBook $book): Note
	{
		$note = new Note();
		$note->noteBookId = $book->id;
		$note->name = uniqid('alertsearchnote');
		$note->content = 'The safe code is 4711';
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

	private function createAlert(Note $note): Alert
	{
		$alert = $note->createAlert(new DateTime("-1 minute"), uniqid(), self::$user->id);
		$this->assertTrue($alert->save(), $alert->getValidationErrorsAsString());
		return $alert;
	}

	public function testSearchRecordOnlyForItemTheUserMayRead(): void
	{
		$shared = $this->createAlert(self::$sharedNote);
		$private = $this->createAlert(self::$privateNote);

		$this->assertSame(self::$sharedNote->name, Alert::findById($shared->id)->getSearch()->name);
		$this->assertNull(Alert::findById($private->id)->getSearch());

		$array = Alert::findById($private->id)->toArray();
		$this->assertArrayHasKey('search', $array);
		$this->assertNull($array['search']);
	}

	public function testUserCantPointAlertToAnotherKindOfItem(): void
	{
		$alert = $this->createAlert(self::$sharedNote);
		$noteTypeId = Note::entityType()->getId();

		go()->setAuthState(new TemporaryState(self::$user->id));

		$response = (new AlertController())->set(['update' => [$alert->id => ['entity' => Task::entityType()->getName()]]]);

		$this->assertArrayHasKey($alert->id, $response['notUpdated'] ?? []);

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$stored = go()->getDbConnection()->selectSingleValue('entityTypeId')->from('core_alert')->where(['id' => $alert->id])->single();
		$this->assertEquals($noteTypeId, $stored);
	}

	public function testUserCanStillDelayAnAlert(): void
	{
		$alert = $this->createAlert(self::$sharedNote);

		go()->setAuthState(new TemporaryState(self::$user->id));

		$response = (new AlertController())->set(['update' => [$alert->id => [
			'triggerAt' => (new DateTime("+1 hour"))->format('c')
		]]]);

		$this->assertArrayHasKey($alert->id, $response['updated'] ?? []);
	}
}
