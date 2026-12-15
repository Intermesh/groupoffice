<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\TestCase;
use Sabre\VObject;

/**
 * An iTIP message must have one UID (RFC 5546), but Zoom Events sends one event per conference day, each with its own
 * UID, in one invitation. Each opening of the mail saved a copy, because the event was looked up by the first UID but
 * saved with the last one (#38417).
 */
class SchedulerMultipleUidTest extends TestCase
{
	private static ?User $user = null;
	private static bool $sendMessages;

	private string $uid;

	public static function setUpBeforeClass(): void
	{
		self::$sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$username = uniqid('schedmultiuid');
			self::$user = new User();
			self::$user->setValues([
				'username' => $username,
				'displayName' => 'Attendee',
				'email' => $username . '@intermesh.localhost',
				'password' => 'Pa55word!!xyz'
			]);
			if (!self::$user->save()) {
				throw new \Exception(var_export(self::$user->getValidationErrors(), true));
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (self::$user && self::$user->id) {
			User::delete(['id' => self::$user->id]);
		}
		self::$user = null;
		CalendarEvent::$sendSchedulingMessages = self::$sendMessages;
	}

	protected function setUp(): void
	{
		$this->uid = uniqid('schedmultiuid');
		// opening the mail in the web client
		go()->setAuthState(new TemporaryState(self::$user->id));
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$eventIds = go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_event')
			->where('uid', 'LIKE', $this->uid . '%')
			->all();
		if ($eventIds) {
			go()->getDbConnection()->delete('calendar_calendar_event', ['eventId' => $eventIds])->execute();
		}
		\go\modules\community\calendar\Module::onGarbageCollection();
	}

	/**
	 * Like the reminders of Zoom Events: one VEVENT per day, each with its own UID
	 */
	private function invitation(string $dtstamp): VObject\Component\VCalendar
	{
		$vevent = function (string $uid, string $start, string $end) use ($dtstamp): string {
			return "BEGIN:VEVENT\r\nDTSTAMP:{$dtstamp}\r\nDTSTART;TZID=Europe/Berlin:{$start}\r\nDTEND;TZID=Europe/Berlin:{$end}\r\n" .
				"SUMMARY:Conference\r\nUID:{$uid}\r\nTZID:Europe/Berlin\r\n" .
				"ATTENDEE;ROLE=REQ-PARTICIPANT;CN=attendee:" . self::$user->email . "\r\n" .
				"ORGANIZER;ROLE=REQ-PARTICIPANT;CN=\"Organizer\":noreply@example.com\r\n" .
				"BEGIN:VALARM\r\nTRIGGER:-PT10M\r\nACTION:DISPLAY\r\nDESCRIPTION:Reminder\r\nEND:VALARM\r\nEND:VEVENT\r\n";
		};
		return VObject\Reader::read("BEGIN:VCALENDAR\r\nPRODID:-//zoom.us//iCalendar Event//EN\r\nVERSION:2.0\r\nCALSCALE:GREGORIAN\r\n" .
			"METHOD:REQUEST\r\nCLASS:PUBLIC\r\n" .
			"BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\nBEGIN:DAYLIGHT\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nDTSTART:19700329T020000\r\n" .
			"RRULE:FREQ=YEARLY;BYMONTH=3;BYDAY=-1SU\r\nEND:DAYLIGHT\r\nBEGIN:STANDARD\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\n" .
			"DTSTART:19701025T030000\r\nRRULE:FREQ=YEARLY;BYMONTH=10;BYDAY=-1SU\r\nEND:STANDARD\r\nEND:VTIMEZONE\r\n" .
			$vevent($this->uid . 'day1', '20271203T150000', '20271203T180000') .
			$vevent($this->uid . 'day2', '20271204T134500', '20271204T170000') .
			"END:VCALENDAR\r\n");
	}

	/**
	 * Process an invitation mail like Scheduler::handleIMIP() does
	 */
	private function process(VObject\Component\VCalendar $vcalendar, bool &$alreadyProcessed = false): ?CalendarEvent
	{
		$method = new \ReflectionMethod(Scheduler::class, 'processMessage');
		return $method->invokeArgs(null, [$vcalendar, self::$user->id, (object) ['email' => 'noreply@example.com', 'name' => 'Organizer'], &$alreadyProcessed]);
	}

	/**
	 * @return array<string, string> start by UID
	 */
	private function savedEvents(): array
	{
		return go()->getDbConnection()->select('uid, start')
			->from('calendar_event')
			->where('uid', 'LIKE', $this->uid . '%')
			->fetchMode(\PDO::FETCH_KEY_PAIR)
			->all();
	}

	public function testEachUidIsSavedAsItsOwnEvent(): void
	{
		$event = $this->process($this->invitation('20271202T140026Z'));

		$this->assertSame($this->uid . 'day1', $event->uid, 'The event of the first VEVENT is returned, like before');
		$saved = $this->savedEvents();
		$this->assertCount(2, $saved);
		$this->assertSame('2027-12-03 15:00:00', $saved[$this->uid . 'day1']);
		$this->assertSame('2027-12-04 13:45:00', $saved[$this->uid . 'day2']);
	}

	public function testOpeningTheMailAgainDoesNotSaveCopies(): void
	{
		$this->process($this->invitation('20271202T140026Z'));

		$alreadyProcessed = false;
		$this->process($this->invitation('20271202T140026Z'), $alreadyProcessed);
		$this->assertTrue($alreadyProcessed);

		// the next reminder of the organizer
		$this->process($this->invitation('20271203T133022Z'));

		$this->assertCount(2, go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_event')
			->where('uid', 'LIKE', $this->uid . '%')
			->all(), 'Each UID must be saved once');
	}

	public function testParseVObjectDoesNotMergeEventsWithAnotherUid(): void
	{
		$event = ICalendarHelper::parseVObject($this->invitation('20271202T140026Z'), new CalendarEvent());

		$this->assertSame($this->uid . 'day1', $event->uid);
		$this->assertSame('2027-12-03 15:00:00', $event->start->format('Y-m-d H:i:s'));
	}
}
