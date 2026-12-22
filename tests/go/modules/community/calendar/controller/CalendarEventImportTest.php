<?php

namespace go\modules\community\calendar\controller;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\calendar\model\Calendar;
use go\modules\community\calendar\model\CalendarEvent;
use go\modules\community\calendar\model\ICalendarHelper;
use PHPUnit\Framework\TestCase;

/**
 * The import must check the permission on the target calendar and may only read files from the blob store. The print
 * reports must not show the details of private events of others.
 */
class CalendarEventImportTest extends TestCase
{
	private $authState;
	private bool $sendMessages;
	private User $user;
	private int $adminCalendarId;
	private array $eventIds = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$name = uniqid('calimport');
		$this->user = new User();
		$this->user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), var_export($this->user->getValidationErrors(), true));

		$this->adminCalendarId = (int) Calendar::fetchPersonal(User::ID_SUPER_ADMIN);
		$this->assertNotEmpty($this->adminCalendarId);
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if ($this->eventIds) {
			CalendarEvent::delete(['id' => $this->eventIds]);
		}
		User::delete(['id' => $this->user->id]);
		CalendarEvent::$sendSchedulingMessages = $this->sendMessages;
		go()->setAuthState($this->authState);
	}

	/**
	 * The controller without the constructor, which checks the module permissions of the test user
	 */
	private function controller(): \go\modules\community\calendar\controller\CalendarEvent
	{
		return (new \ReflectionClass(\go\modules\community\calendar\controller\CalendarEvent::class))->newInstanceWithoutConstructor();
	}

	private function icsBlob(string $uid): Blob
	{
		$start = (new DateTime('+1 week'))->format('Ymd\T100000');
		$end = (new DateTime('+1 week'))->format('Ymd\T110000');
		$blob = Blob::fromString("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:$start\r\nDTEND:$end\r\nSUMMARY:Imported\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n");
		$blob->name = 'import.ics';
		$blob->type = 'text/calendar';
		$blob->staleAt = new DateTime('+1 hour');
		$this->assertTrue($blob->save(), var_export($blob->getValidationErrors(), true));
		return $blob;
	}

	public function testUserCannotImportIntoCalendarWithoutPermission()
	{
		$blob = $this->icsBlob(uniqid('imp'));
		go()->setAuthState(new TemporaryState($this->user->id));

		$controller = $this->controller();

		$this->expectException(Forbidden::class);
		$controller->import(['blobIds' => [$blob->id], 'calendarId' => $this->adminCalendarId]);
	}

	public function testOwnerCanImport()
	{
		$uid = uniqid('imp');
		$blob = $this->icsBlob($uid);

		$controller = $this->controller();
		$result = $controller->import(['blobIds' => [$blob->id], 'calendarId' => $this->adminCalendarId]);

		$this->eventIds = CalendarEvent::find()->selectSingleValue('cce.id')->where(['eventdata.uid' => $uid])->all();
		$this->assertSame(1, $result->saved);
		$this->assertCount(1, $this->eventIds);
	}

	/**
	 * An event in the admin calendar with the given UID. With participants, it's an invitation of the admin to an
	 * external guest, so it is in no other calendar.
	 */
	private function adminEvent(string $uid, bool $withParticipants): CalendarEvent
	{
		$event = new CalendarEvent();
		$event->calendarId = $this->adminCalendarId;
		$event->uid = $uid;
		$event->title = 'Meeting';
		$event->timeZone = 'Europe/Amsterdam';
		$event->start = (new DateTime('+1 week'))->setTime(10, 0, 0, 0);
		$event->duration = 'PT1H';
		if ($withParticipants) {
			$admin = User::findById(User::ID_SUPER_ADMIN, ['email']);
			$event->setValues(['participants' => [
				User::ID_SUPER_ADMIN => ['email' => $admin->email, 'name' => 'Admin', 'roles' => ['owner' => true, 'attendee' => true], 'kind' => 'individual', 'participationStatus' => 'accepted'],
				'guest@example.com' => ['email' => 'guest@example.com', 'name' => 'Guest', 'roles' => ['attendee' => true], 'kind' => 'individual'],
			]]);
		}
		$this->assertTrue($event->save(), json_encode($event->getValidationErrors()));
		$this->eventIds[] = $event->id;
		return $event;
	}

	private function importAsUser(string $ics, string $uid): object
	{
		// Uploaded by the user, who may read it from then on
		go()->setAuthState(new TemporaryState($this->user->id));
		$blob = Blob::fromString($ics);
		$blob->name = 'invite.ics';
		$blob->type = 'text/calendar';
		$blob->staleAt = new DateTime('+1 hour');
		$this->assertTrue($blob->save(), var_export($blob->getValidationErrors(), true));

		$result = $this->controller()->import(['blobIds' => [$blob->id], 'calendarId' => Calendar::fetchPersonal($this->user->id)]);

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->eventIds = array_merge($this->eventIds,
			CalendarEvent::find()->selectSingleValue('cce.id')->where(['eventdata.uid' => $uid])->all());
		return $result;
	}

	private function countEventsWithUid(string $uid): int
	{
		return (int) go()->getDbConnection()->selectSingleValue('count(*)')
			->from('calendar_event')->where(['uid' => $uid])->single();
	}

	public function testInvitationInAnotherCalendarIsSkipped()
	{
		$event = $this->adminEvent(uniqid('impinvite'), true);
		$ics = ICalendarHelper::toVObject(CalendarEvent::findById($event->id))->serialize();

		$result = $this->importAsUser($ics, $event->uid);

		$this->assertSame(0, $result->saved, 'A copy of the invitation must not be imported');
		$this->assertSame(1, $result->skipped);
		$this->assertSame(1, $this->countEventsWithUid($event->uid));
	}

	public function testPlainEventInAnotherCalendarIsImported()
	{
		// Like a holiday that is imported in more than one calendar
		$uid = uniqid('impplain');
		$this->adminEvent($uid, false);
		$start = (new DateTime('+1 week'))->format('Ymd\T100000');
		$end = (new DateTime('+1 week'))->format('Ymd\T110000');

		$result = $this->importAsUser("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//test//EN\r\nBEGIN:VEVENT\r\nUID:$uid\r\nDTSTART:$start\r\nDTEND:$end\r\nSUMMARY:Holiday\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n", $uid);

		$this->assertSame(1, $result->saved);
		$this->assertSame(2, $this->countEventsWithUid($uid));
	}

	public function testBlobIdCannotPointOutsideTheBlobStore()
	{
		$this->expectException(NotFound::class);
		foreach (ICalendarHelper::calendarEventFromFile('../../../../../../etc/passwd') as $event) {
			$this->fail('A file outside the blob store was read');
		}
	}

	public function testPrivateDetailsAreHiddenForOthers()
	{
		$event = new CalendarEvent();
		$event->calendarId = $this->adminCalendarId;
		$event->title = 'Secret meeting';
		$event->location = 'Room 1';
		$event->description = 'Private notes';
		$event->privacy = CalendarEvent::Private;
		$event->timeZone = 'Europe/Amsterdam';
		$event->start = (new DateTime('+1 week'))->setTime(10, 0, 0, 0);
		$event->duration = 'PT1H';
		$this->assertTrue($event->save(), json_encode($event->getValidationErrors()));
		$this->eventIds[] = $event->id;

		// The owner sees the details
		$own = CalendarEvent::findById($event->id);
		$own->hidePrivateDetails();
		$this->assertSame('Secret meeting', $own->title);

		go()->setAuthState(new TemporaryState($this->user->id));
		$other = CalendarEvent::findById($event->id);
		$other->hidePrivateDetails();
		$this->assertSame('', $other->title);
		$this->assertSame('', $other->location);
		$this->assertSame('', $other->description);
	}

	/**
	 * An ICS file of the files module is only read when the user may read the file
	 */
	public function testLoadIcsFromFileNeedsReadPermission(): void
	{
		$shared = new \go\modules\community\notes\model\NoteBook();
		$shared->name = uniqid('calimport');
		$shared->setAcl([$this->user->getPersonalGroup()->id => \go\core\model\Acl::LEVEL_READ]);
		$this->assertTrue($shared->save(), $shared->getValidationErrorsAsString());
		$private = new \go\modules\community\notes\model\NoteBook();
		$private->name = uniqid('calimport');
		$this->assertTrue($private->save(), $private->getValidationErrorsAsString());
		try {
			$files = \go\modules\community\files\service\FilesService::system();
			$readable = $files->add($files->entityFolder($shared)->id, $this->icsBlob(uniqid('fromfile')), 'event.ics');
			$unreadable = $files->add($files->entityFolder($private)->id, $this->icsBlob(uniqid('fromfile')), 'event.ics');

			go()->setAuthState(new TemporaryState($this->user->id));
			$this->assertSame('Imported', $this->controller()->loadICS(['fileId' => $readable->id])['data']->title);

			$this->expectException(Forbidden::class);
			$this->controller()->loadICS(['fileId' => $unreadable->id]);
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\go\modules\community\notes\model\NoteBook::delete(['id' => [$shared->id, $private->id]]);
		}
	}

	/**
	 * ICS data in a blob, like an e-mail attachment, is only read when the user may read the blob
	 */
	public function testLoadIcsFromBlobNeedsReadPermissionOnTheBlob(): void
	{
		// an administrator's blob has no grant for other users
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$private = $this->icsBlob(uniqid('fromblob'));

		go()->setAuthState(new TemporaryState($this->user->id));
		$own = $this->icsBlob(uniqid('fromblob'));

		try {
			$this->assertSame('Imported', $this->controller()->loadICS(['blobId' => $own->id])['data']->title);

			$this->expectException(\go\core\exception\NotFound::class);
			$this->controller()->loadICS(['blobId' => $private->id]);
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			go()->getDbConnection()->delete('core_blob_grant', ['blobId' => [$own->id, $private->id]])->execute();
			\go\core\fs\Blob::delete(['id' => [$own->id, $private->id]]);
		}
	}

	public function testLoadIcsFromUnknownFile(): void
	{
		go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
		$this->expectException(\go\core\exception\NotFound::class);
		(new \go\modules\community\calendar\controller\CalendarEvent())->loadICS(['fileId' => 999999999]);
	}
}
