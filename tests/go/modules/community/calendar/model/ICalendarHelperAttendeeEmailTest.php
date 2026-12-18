<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use go\core\model\Principal;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * The value of ATTENDEE is a calendar address. Some servers use a URI that isn't "mailto:", like "urn:uuid:", and put
 * the e-mail address in the EMAIL parameter (RFC 7986). The participant must get that e-mail address and a local user
 * must be found by it.
 */
class ICalendarHelperAttendeeEmailTest extends TestCase
{
	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(1));
	}

	private function parse(string $attendee): CalendarEvent
	{
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//GroupOffice//test\r\n" .
			"BEGIN:VEVENT\r\nUID:attendee-email-" . uniqid() . "@intermesh.localhost\r\n" .
			"DTSTART;TZID=Europe/Amsterdam:20270310T093000\r\nDTEND;TZID=Europe/Amsterdam:20270310T103000\r\n" .
			"SUMMARY:Attendee e-mail\r\n" .
			$attendee . "\r\n" .
			"END:VEVENT\r\nEND:VCALENDAR\r\n";
		return ICalendarHelper::parseVObject($ics, new CalendarEvent());
	}

	public function testUriAttendeeWithEmailOfLocalUserIsPrincipal(): void
	{
		$email = User::findById(1, ['email'])->email;
		$principalId = Principal::findIdsByEmail($email)[0] ?? null;
		$this->assertNotNull($principalId, "The admin user has no principal");

		$event = $this->parse("ATTENDEE;EMAIL=" . $email . ";PARTSTAT=ACCEPTED:urn:uuid:3f2a9c1e-0000-4000-8000-000000000001");

		$this->assertArrayHasKey($principalId, $event->participants);
		$this->assertArrayNotHasKey('urn:uuid:3f2a9c1e-0000-4000-8000-000000000001', $event->participants);
		$this->assertEquals($email, $event->participants[$principalId]->email);
	}

	public function testUriAttendeeWithEmailOfExternalKeepsUriAsId(): void
	{
		$uri = 'urn:uuid:3f2a9c1e-0000-4000-8000-000000000002';
		$event = $this->parse("ATTENDEE;EMAIL=external@attendee-email.localhost:" . $uri);

		$this->assertArrayHasKey($uri, $event->participants);
		$this->assertEquals('external@attendee-email.localhost', $event->participants[$uri]->email);
	}

	public function testMailtoAttendeeWithOtherEmailUsesEmailParameter(): void
	{
		$event = $this->parse("ATTENDEE;EMAIL=john.doe@attendee-email.localhost:mailto:jd@attendee-email.localhost");

		$this->assertArrayHasKey('jd@attendee-email.localhost', $event->participants);
		$this->assertEquals('john.doe@attendee-email.localhost', $event->participants['jd@attendee-email.localhost']->email);
	}

	public function testEmptyAddressUsesEmailParameter(): void
	{
		$event = $this->parse("ATTENDEE;EMAIL=empty@attendee-email.localhost:mailto:");

		$this->assertArrayHasKey('empty@attendee-email.localhost', $event->participants);
		$this->assertEquals('empty@attendee-email.localhost', $event->participants['empty@attendee-email.localhost']->email);
	}
}
