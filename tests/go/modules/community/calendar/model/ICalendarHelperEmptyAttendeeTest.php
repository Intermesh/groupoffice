<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use PHPUnit\Framework\TestCase;

/**
 * Clients like Outlook CalDav Synchronizer send "ATTENDEE:mailto:" for attendees without an e-mail address. That
 * must not create a participant without e-mail, which fails to save.
 */
class ICalendarHelperEmptyAttendeeTest extends TestCase
{
	private static ?Calendar $calendar = null;

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(1));
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$calendar && isset(self::$calendar->id)) {
			CalendarEvent::delete(['calendarId' => self::$calendar->id]);
			Calendar::delete(['id' => self::$calendar->id]);
		}
	}

	private function ics(string $organizer, string $override = ''): string
	{
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//CalDavSynchronizer//test\r\n" .
			"BEGIN:VEVENT\r\nUID:empty-attendee-" . uniqid() . "@intermesh.localhost\r\n" .
			"DTSTART;TZID=Europe/Berlin:20270310T093000\r\nDTEND;TZID=Europe/Berlin:20270310T103000\r\n" .
			"RRULE:FREQ=WEEKLY;COUNT=4\r\n" .
			"SUMMARY:Empty attendee\r\n" .
			$organizer .
			"ATTENDEE;ROLE=REQ-PARTICIPANT:mailto:attendee@roles.localhost\r\n" .
			"ATTENDEE;ROLE=OPT-PARTICIPANT;PARTSTAT=NEEDS-ACTION:mailto:\r\n" .
			"END:VEVENT\r\n" .
			$override .
			"END:VCALENDAR\r\n";
	}

	private function save(CalendarEvent $event): void
	{
		if (!self::$calendar) {
			self::$calendar = new Calendar();
			self::$calendar->name = 'Empty attendee test ' . uniqid();
			$this->assertTrue(self::$calendar->save(), self::$calendar->getValidationErrorsAsString());
		}
		$event->calendarId = self::$calendar->id;
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());
	}

	public function testAttendeeWithoutEmailIsSkipped(): void
	{
		$event = ICalendarHelper::parseVObject($this->ics("ORGANIZER;CN=Organizer:mailto:organizer@roles.localhost\r\n"), new CalendarEvent());
		$this->assertArrayNotHasKey('', $event->participants);
		$this->assertArrayHasKey('attendee@roles.localhost', $event->participants);
		$this->assertArrayHasKey('organizer@roles.localhost', $event->participants);
		$this->save($event);
	}

	public function testOrganizerWithoutEmailIsSkipped(): void
	{
		$event = ICalendarHelper::parseVObject($this->ics("ORGANIZER;CN=Organizer:mailto:\r\n"), new CalendarEvent());
		$this->assertArrayNotHasKey('', $event->participants);
		$this->assertArrayHasKey('attendee@roles.localhost', $event->participants);
		$this->save($event);
	}

	public function testAttendeeWithoutEmailInOverrideIsSkipped(): void
	{
		$override = "BEGIN:VEVENT\r\nUID:will-be-replaced\r\nRECURRENCE-ID;TZID=Europe/Berlin:20270317T093000\r\n" .
			"DTSTART;TZID=Europe/Berlin:20270317T110000\r\nDTEND;TZID=Europe/Berlin:20270317T120000\r\n" .
			"SUMMARY:Moved\r\nATTENDEE;ROLE=OPT-PARTICIPANT:mailto:\r\nEND:VEVENT\r\n";
		$ics = $this->ics("ORGANIZER;CN=Organizer:mailto:organizer@roles.localhost\r\n", $override);
		// The override must have the same UID as the series
		preg_match('/UID:(empty-attendee-[^\r]+)/', $ics, $m);
		$ics = str_replace('UID:will-be-replaced', 'UID:' . $m[1], $ics);

		$event = ICalendarHelper::parseVObject($ics, new CalendarEvent());
		$this->assertArrayHasKey('2027-03-17T09:30:00', $event->recurrenceOverrides);
		$this->save($event);
		$this->assertNotContains('', array_keys($event->participants));
	}
}
