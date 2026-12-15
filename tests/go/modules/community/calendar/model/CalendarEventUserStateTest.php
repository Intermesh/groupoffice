<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\calendar\Module;
use PHPUnit\Framework\TestCase;

/**
 * The JMAP state is per user. An attendee has an own instance of the event in its own calendar, so a change by the
 * organizer must also change the state of the attendee and show up in its changes.
 */
class CalendarEventUserStateTest extends TestCase
{
	/** @var User[] */
	private array $users = [];
	private string $uid;
	private bool $sendMessages;
	private $authState;
	private array $aliceCalendarAcl;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;

		// Users are reused and never deleted, like in CalendarDeleteResyncTest
		foreach (['alice', 'bob'] as $name) {
			$username = 'userstate' . $name;
			$user = User::find()->where(['username' => $username])->single();
			if (!$user) {
				go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
				$user = new User();
				$user->username = $username;
				$user->displayName = $name;
				$user->email = $user->recoveryEmail = $username . '@intermesh.localhost';
				$user->setPassword('sdfTgs-Dfgg-$#ddg');
				$this->assertTrue($user->save(), json_encode($user->getValidationErrors()));
			}
			$this->users[$name] = $user;
		}

		$this->uid = 'userstate-' . uniqid();

		// Personal calendars may be shared with a group that bob is in. Make the one of alice private, so bob can only see
		// the event through his own instance.
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$calendar = Calendar::findById(Calendar::fetchPersonal($this->users['alice']->id));
		$this->aliceCalendarAcl = $calendar->getAcl()->getArrayCopy();
		// level 0 removes a group
		$acl = array_fill_keys(array_keys($this->aliceCalendarAcl), 0);
		$acl[$this->users['alice']->getPersonalGroup()->id] = Acl::LEVEL_MANAGE;
		$calendar->setAcl($acl);
		$this->assertTrue($calendar->save());
		EntityType::push();
		$this->assertLessThan(Acl::LEVEL_READ, Acl::getUserPermissionLevel($calendar->findAclId(), $this->users['bob']->id),
			'Bob can read the calendar of alice');
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$eventIds = go()->getDbConnection()->selectSingleValue('eventId')->from('calendar_event')
			->where(['uid' => $this->uid])->all();
		if ($eventIds) {
			// the garbage collector deletes the events that are in no calendar anymore
			go()->getDbConnection()->delete('calendar_calendar_event', ['eventId' => $eventIds])->execute();
		}
		Module::onGarbageCollection();

		$calendar = Calendar::findById(Calendar::fetchPersonal($this->users['alice']->id));
		$calendar->setAcl($this->aliceCalendarAcl);
		$calendar->save();
		EntityType::push();

		CalendarEvent::$sendSchedulingMessages = $this->sendMessages;
		go()->setAuthState($this->authState);
	}

	private function actAs(string $name): void
	{
		go()->setAuthState(new TemporaryState($this->users[$name]->id));
		CalendarEvent::entityType()->clearCache();
		Acl::entityType()->clearCache();
	}

	private function put(int $sequence, string $title): void
	{
		$this->actAs('alice');
		$alice = $this->users['alice']->email;
		$bob = $this->users['bob']->email;
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nBEGIN:VEVENT\r\n" .
			"UID:{$this->uid}\r\nSEQUENCE:$sequence\r\nDTSTAMP:20261001T100000Z\r\n" .
			"DTSTART:20271001T100000Z\r\nDTEND:20271001T110000Z\r\nSUMMARY:$title\r\n" .
			"ORGANIZER;CN=alice:mailto:$alice\r\n" .
			"ATTENDEE;CN=alice;PARTSTAT=ACCEPTED;ROLE=CHAIR:mailto:$alice\r\n" .
			"ATTENDEE;CN=bob;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:$bob\r\n" .
			"END:VEVENT\r\nEND:VCALENDAR\r\n";

		$calendarId = Calendar::fetchPersonal($this->users['alice']->id);
		$backend = new CalDAVBackend();
		if ($sequence === 1) {
			$backend->createCalendarObject('c-' . $calendarId, $this->uid . '.ics', $ics);
		} else {
			$backend->updateCalendarObject('c-' . $calendarId, $this->uid . '.ics', $ics);
		}
		EntityType::push();
	}

	/**
	 * The id of the instance of the event in the personal calendar of bob
	 */
	private function bobsInstanceId(): string
	{
		return (string) go()->getDbConnection()
			->selectSingleValue('cce.id')
			->from('calendar_calendar_event', 'cce')
			->join('calendar_event', 'e', 'e.eventId = cce.eventId')
			->where(['e.uid' => $this->uid, 'cce.calendarId' => Calendar::fetchPersonal($this->users['bob']->id)])
			->single();
	}

	public function testOrganizerChangeReachesAttendee(): void
	{
		$this->put(1, 'Original');
		$instanceId = $this->bobsInstanceId();
		$this->assertNotEmpty($instanceId, 'Bob has no instance of the event');

		$this->actAs('bob');
		$bobState = CalendarEvent::getState();

		$this->put(2, 'Changed by the organizer');

		$this->actAs('bob');
		$this->assertNotSame($bobState, CalendarEvent::getState(), 'The change of the organizer didn\'t change the state of the attendee');

		$changes = CalendarEvent::getChanges($bobState, 100);
		$this->assertContains($instanceId, array_map('strval', $changes['changed']));
	}
}
