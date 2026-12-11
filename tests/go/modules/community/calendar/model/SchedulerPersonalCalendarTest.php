<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use PHPUnit\Framework\TestCase;
use Sabre\VObject;

/**
 * Invitations go into the calendar of the "Personal calendar" preference. That can be a calendar that the user doesn't
 * own, for example after the upgrade that copied the default calendar into it. Processing the invitation mail again,
 * or an update of the organizer, must change the event in that calendar and not save a copy each time (#38417).
 */
class SchedulerPersonalCalendarTest extends TestCase
{
	/** @var User[] */
	private static array $users = [];
	private static ?Calendar $calendar = null;
	private static bool $sendMessages;

	private string $uid;

	public static function setUpBeforeClass(): void
	{
		self::$sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			foreach (['owner', 'attendee'] as $name) {
				$username = uniqid('schedpersonal' . $name);
				$user = new User();
				$user->setValues([
					'username' => $username,
					'displayName' => $name,
					'email' => $username . '@intermesh.localhost',
					'password' => 'Pa55word!!xyz'
				]);
				if (!$user->save()) {
					throw new \Exception(var_export($user->getValidationErrors(), true));
				}
				self::$users[$name] = $user;
			}

			// a calendar of someone else, like a shared or team calendar, that the attendee may write to
			go()->setAuthState(new TemporaryState(self::$users['owner']->id));
			self::$calendar = new Calendar();
			self::$calendar->name = 'Shared personal calendar';
			self::$calendar->setOwnerId(self::$users['owner']->id);
			self::$calendar->setAcl([self::$users['attendee']->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			if (!self::$calendar->save()) {
				throw new \Exception(var_export(self::$calendar->getValidationErrors(), true));
			}

			go()->setAuthState(new TemporaryState(self::$users['attendee']->id));
			$attendee = User::findById(self::$users['attendee']->id, ['id', 'calendarPreferences']);
			$attendee->calendarPreferences->personalCalendarId = self::$calendar->id;
			if (!$attendee->save()) {
				throw new \Exception(var_export($attendee->getValidationErrors(), true));
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (self::$calendar) {
			Calendar::delete(['id' => self::$calendar->id]);
			self::$calendar = null;
		}
		if (self::$users) {
			User::delete(['id' => array_map(fn(User $u) => $u->id, self::$users)]);
		}
		self::$users = [];
		CalendarEvent::$sendSchedulingMessages = self::$sendMessages;
	}

	protected function setUp(): void
	{
		$this->uid = uniqid('schedpersonal');
		go()->setAuthState(new TemporaryState(self::$users['attendee']->id));
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$eventIds = $this->eventIds();
		if ($eventIds) {
			go()->getDbConnection()->delete('calendar_calendar_event', ['eventId' => $eventIds])->execute();
		}
		\go\modules\community\calendar\Module::onGarbageCollection();
	}

	private function eventIds(): array
	{
		return go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_event')
			->where(['uid' => $this->uid])
			->all();
	}

	private function request(int $sequence, string $title, string $method = 'REQUEST', string $extra = ''): VObject\Component\VCalendar
	{
		return VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nMETHOD:{$method}\r\n" .
			"BEGIN:VEVENT\r\nUID:{$this->uid}\r\nDTSTAMP:20261201T100000Z\r\nSEQUENCE:{$sequence}\r\n" . $extra .
			"DTSTART:20271001T100000Z\r\nDTEND:20271001T110000Z\r\nSUMMARY:{$title}\r\n" .
			"ORGANIZER;CN=Organizer:mailto:organizer@example.com\r\n" .
			"ATTENDEE;CN=Attendee;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:" . self::$users['attendee']->email . "\r\n" .
			"END:VEVENT\r\nEND:VCALENDAR\r\n");
	}

	/**
	 * Process an invitation mail like Scheduler::handleIMIP() does
	 */
	private function process(VObject\Component\VCalendar $vcalendar): ?CalendarEvent
	{
		$method = new \ReflectionMethod(Scheduler::class, 'processMessage');
		$alreadyProcessed = false;
		return $method->invokeArgs(null, [$vcalendar, self::$users['attendee']->id, (object) ['email' => 'organizer@example.com', 'name' => 'Organizer'], &$alreadyProcessed]);
	}

	private function title(): array
	{
		return go()->getDbConnection()->selectSingleValue('title')
			->from('calendar_event')
			->where(['uid' => $this->uid])
			->all();
	}

	public function testInvitationIsSavedOnce(): void
	{
		$event = $this->process($this->request(0, 'Meeting'));
		$this->assertNotNull($event);
		$this->assertEquals(self::$calendar->id, $event->calendarId);

		// the cron job and opening the mail process the same invitation again
		$this->process($this->request(0, 'Meeting'));
		$this->process($this->request(0, 'Meeting'));

		$this->assertCount(1, $this->eventIds(), 'Processing the invitation again must not save a copy');
	}

	public function testUpdateChangesTheEvent(): void
	{
		$this->process($this->request(0, 'Meeting'));

		$event = $this->process($this->request(1, 'Meeting moved'));

		$this->assertCount(1, $this->eventIds(), 'An update of the organizer must not save a copy');
		$this->assertSame(['Meeting moved'], $this->title());
		$this->assertEquals(self::$calendar->id, $event->calendarId);
	}

	public function testCancelCancelsTheEvent(): void
	{
		$this->process($this->request(0, 'Meeting'));

		$this->process($this->request(1, 'Meeting', 'CANCEL', "STATUS:CANCELLED\r\n"));

		$this->assertCount(1, $this->eventIds());
		$status = go()->getDbConnection()->selectSingleValue('status')->from('calendar_event')->where(['uid' => $this->uid])->single();
		$this->assertSame(CalendarEvent::Cancelled, $status, 'The cancellation of the organizer must cancel the event');
	}

	/**
	 * Older versions saved copies. An update must change the event that CalDAV clients get: the series, else the oldest.
	 */
	public function testUpdateChangesTheSeriesWhenThereAreCopies(): void
	{
		$save = function (string $title, bool $series): CalendarEvent {
			$event = new CalendarEvent();
			$event->calendarId = self::$calendar->id;
			$event->uid = $this->uid;
			$event->isOrigin = false;
			$event->replyTo = 'organizer@example.com';
			$event->title = $title;
			$event->timeZone = 'UTC';
			$event->start = new \go\core\util\DateTime('2027-10-01 10:00:00');
			$event->duration = 'PT1H';
			if ($series) {
				$event->setRecurrenceRule((object) ['frequency' => 'weekly']);
			}
			$this->assertTrue($event->save(), json_encode($event->getValidationErrors()));
			return $event;
		};
		$copy = $save('Copy', false);
		$series = $save('Series', true);

		$this->process($this->request(1, 'Series moved', 'REQUEST', "RRULE:FREQ=WEEKLY\r\n"));

		$titles = go()->getDbConnection()->select('eventId, title')->from('calendar_event')->where(['uid' => $this->uid])
			->fetchMode(\PDO::FETCH_KEY_PAIR)->all();
		$this->assertCount(2, $titles, 'The update must not save another copy');
		$this->assertSame('Copy', $titles[$copy->customFieldsModelId()]);
		$this->assertSame('Series moved', $titles[$series->customFieldsModelId()]);
	}
}
