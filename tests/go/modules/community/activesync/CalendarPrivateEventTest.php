<?php

namespace go\modules\community\activesync;

use CalendarConvertor;
use CalendarStore;
use ContentParameters;
use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\calendar\model\Calendar;
use go\modules\community\calendar\model\CalendarEvent;
use PHPUnit\Framework\TestCase;
use SyncAppointment;

/**
 * ActiveSync shows private events of others like JMAP and CalDAV do: the time only, without the participants, and read
 * only. The creator of a private event sees and changes it, also in a calendar of someone else #38473.
 */
class CalendarPrivateEventTest extends TestCase
{
	private static ?int $errorReporting = null;
	private static User $viewer;
	private static Calendar $calendar;
	private $authState;
	private bool $sendSchedulingMessages;
	/** Private event of the admin, who owns the calendar */
	private CalendarEvent $ownerEvent;
	/** Private event that the viewer created in the calendar of the admin */
	private CalendarEvent $creatorEvent;

	public static function setUpBeforeClass(): void
	{
		// Z-Push declares classes that implement the deprecated Serializable interface, also when it loads them later, and
		// creates dynamic properties. The error handler of GroupOffice would turn that into an exception, so don't report
		// deprecations in this class. PHPUnit restores the level after each test, so setUp() sets it again.
		self::$errorReporting = error_reporting(E_ALL & ~E_DEPRECATED);
		if (!defined('ZPUSH_VERSION')) {
			require_once __DIR__ . '/../../../../../www/modules/z-push/bootstrap.php';
		}
		if (!class_exists(CalendarStore::class, false)) {
			require_once __DIR__ . '/../../../../../www/modules/z-push/backend/go/autoload.php';
		}
		// Loading ZLog sets the error handler of Z-Push. Remove it, so the tests that run after this one keep the error
		// handler of GroupOffice.
		if (!class_exists(\ZLog::class, false)) {
			class_exists(\ZLog::class);
			restore_error_handler();
		}
		// Z-Push logs with the logger of its configuration. Don't write a log.
		(new \ReflectionProperty(\ZLog::class, 'logger'))->setValue(null, new class extends \Log {
			public function Log($loglevel, $message) {}
			protected function Write($loglevel, $message) {}
			public function WriteForUser($loglevel, $message) {}
		});

		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$name = uniqid('easprivate');
			self::$viewer = new User();
			// Deleting by sync is off by default
			self::$viewer->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz', 'syncSettings' => ['allowDeletes' => true]]);
			self::assertTrue(self::$viewer->save(), self::$viewer->getValidationErrorsAsString());

			// The admin owns the calendar, like a group calendar. The viewer may change and delete its events.
			self::$calendar = new Calendar();
			self::$calendar->name = uniqid('easprivate');
			self::$calendar->setOwnerId(User::ID_SUPER_ADMIN);
			self::$calendar->setAcl([self::$viewer->getPersonalGroup()->id => Acl::LEVEL_DELETE]);
			self::assertTrue(self::$calendar->save(), self::$calendar->getValidationErrorsAsString());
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
		if (isset(self::$calendar)) {
			CalendarEvent::delete(['calendarId' => self::$calendar->id]);
			Calendar::delete(['id' => self::$calendar->id]);
		}
		if (isset(self::$viewer)) {
			User::delete(['id' => self::$viewer->id]);
		}
		go()->setAuthState($authState);
		if (isset(self::$errorReporting)) {
			error_reporting(self::$errorReporting);
		}
	}

	protected function setUp(): void
	{
		error_reporting(E_ALL & ~E_DEPRECATED);
		$this->authState = go()->getAuthState();
		// CalendarStore::ChangeMessage() turns it on for the rest of the ActiveSync request
		$this->sendSchedulingMessages = CalendarEvent::$sendSchedulingMessages;

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$admin = User::findById(User::ID_SUPER_ADMIN, ['email']);
		$this->ownerEvent = $this->createEvent('Owner plan', [
			User::ID_SUPER_ADMIN => ['email' => $admin->email, 'name' => 'Admin', 'roles' => ['owner' => true, 'attendee' => true], 'kind' => 'individual', 'participationStatus' => 'accepted'],
			'guest@example.com' => ['email' => 'guest@example.com', 'name' => 'Guest', 'roles' => ['attendee' => true], 'kind' => 'individual'],
		]);

		go()->setAuthState(new TemporaryState(self::$viewer->id));
		$this->creatorEvent = $this->createEvent('Creator plan');
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		CalendarEvent::delete(['calendarId' => self::$calendar->id]);
		go()->setAuthState($this->authState);
		CalendarEvent::$sendSchedulingMessages = $this->sendSchedulingMessages;
		error_reporting(self::$errorReporting);
	}

	private function createEvent(string $title, array $participants = []): CalendarEvent
	{
		$event = new CalendarEvent();
		$event->calendarId = self::$calendar->id;
		$event->title = $title;
		$event->description = $title . ' secret';
		$event->location = $title . ' room';
		$event->timeZone = 'Europe/Amsterdam';
		$event->start = new DateTime('2030-04-01 10:00:00');
		$event->duration = 'PT1H';
		$event->privacy = CalendarEvent::Private;
		if (!empty($participants)) {
			$event->setValues(['participants' => $participants]);
		}
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());
		return $event;
	}

	private function toSyncAppointment(CalendarEvent $event): SyncAppointment
	{
		go()->setAuthState(new TemporaryState(self::$viewer->id));
		$params = new ContentParameters();
		$params->BodyPreference(SYNC_BODYPREFERENCE_PLAIN);
		return CalendarConvertor::toSyncAppointment(CalendarEvent::findById($event->id), null, $params);
	}

	public function testPrivateEventOfOthersHasNoDetails(): void
	{
		$message = $this->toSyncAppointment($this->ownerEvent);

		$this->assertEquals('Private', $message->subject);
		$this->assertEmpty($message->location);
		$this->assertEmpty($message->attendees);
		$this->assertEmpty($message->organizeremail);
		$this->assertStringNotContainsString('Owner plan', serialize($message));
		$this->assertStringNotContainsString('guest@example.com', serialize($message));
	}

	public function testCreatorGetsDetails(): void
	{
		$message = $this->toSyncAppointment($this->creatorEvent);

		$this->assertEquals('Creator plan', $message->subject);
		$this->assertEquals('Creator plan room', $message->location);
	}

	private function store(): CalendarStore
	{
		go()->setAuthState(new TemporaryState(self::$viewer->id));
		return new CalendarStore();
	}

	private function changedMessage(CalendarEvent $event): SyncAppointment
	{
		$message = $this->toSyncAppointment($event);
		$message->subject = 'Changed on phone';
		return $message;
	}

	public function testPrivateEventOfOthersIsReadOnly(): void
	{
		$id = $this->ownerEvent->id;
		$this->store()->ChangeMessage(self::$calendar->id, $id, $this->changedMessage($this->ownerEvent), new ContentParameters());
		$this->assertFalse($this->store()->MoveMessage(self::$calendar->id, $id, self::$calendar->id, new ContentParameters()));
		$this->store()->DeleteMessage(self::$calendar->id, $id, new ContentParameters());

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$event = CalendarEvent::findById($id);
		$this->assertNotNull($event);
		$this->assertEquals('Owner plan', $event->title);
		$this->assertCount(2, $event->participants);
	}

	public function testCreatorMayChangeAndDelete(): void
	{
		$id = $this->creatorEvent->id;
		$this->store()->ChangeMessage(self::$calendar->id, $id, $this->changedMessage($this->creatorEvent), new ContentParameters());

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->assertEquals('Changed on phone', CalendarEvent::findById($id)->title);

		$this->store()->DeleteMessage(self::$calendar->id, $id, new ContentParameters());
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->assertNull(CalendarEvent::findById($id));
	}
}
