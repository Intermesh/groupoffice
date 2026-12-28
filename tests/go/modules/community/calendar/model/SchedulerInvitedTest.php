<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\core\util\DateTime;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sabre\VObject;

/**
 * An event is stored once for all calendars it's in. An invitation with the UID of an existing event adds that event to
 * the calendar of the user, where they see all details. Anyone can write such a message, so the stored event must show
 * that the user is invited.
 */
class SchedulerInvitedTest extends TestCase
{
	private const EXTERNAL = 'organizer@example.com';

	/** @var User[] */
	private static array $users = [];
	private static bool $sendMessages;

	private string $uid;

	public static function setUpBeforeClass(): void
	{
		self::$sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			foreach (['owner', 'other'] as $name) {
				$username = uniqid('schedinvited' . $name);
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
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (self::$users) {
			User::delete(['id' => array_map(fn(User $u) => $u->id, self::$users)]);
		}
		self::$users = [];
		CalendarEvent::$sendSchedulingMessages = self::$sendMessages;
	}

	protected function setUp(): void
	{
		$this->uid = uniqid('schedinvited');
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$eventIds = go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_event')
			->where(['uid' => $this->uid])
			->all();
		if ($eventIds) {
			go()->getDbConnection()->delete('calendar_calendar_event', ['eventId' => $eventIds])->execute();
		}
		\go\modules\community\calendar\Module::onGarbageCollection();
	}

	/**
	 * An event in the calendar of the owner only
	 */
	private function createEvent(array $values = []): CalendarEvent
	{
		go()->setAuthState(new TemporaryState(self::$users['owner']->id));
		$event = new CalendarEvent();
		$event->setValues(array_merge([
			'calendarId' => Calendar::fetchPersonal(self::$users['owner']->id),
			'uid' => $this->uid,
			'title' => 'Original',
			'timeZone' => 'UTC',
			'start' => new DateTime('2027-10-01 10:00:00'),
			'duration' => 'PT1H',
		], $values));
		$this->assertTrue($event->save(), json_encode($event->getValidationErrors()));
		return $event;
	}

	private static function participant(string $email, array $roles = ['attendee' => true]): array
	{
		return ['email' => $email, 'name' => $email, 'roles' => $roles, 'kind' => 'individual'];
	}

	/**
	 * Process an invitation for the other user like Scheduler::handleIMIP() does
	 *
	 * @return bool The existing event is in the calendar of the other user
	 */
	private function invite(CalendarEvent $event, string $organizer, string $extra = ''): bool
	{
		$other = self::$users['other'];
		go()->setAuthState(new TemporaryState($other->id));
		$vcalendar = VObject\Reader::read("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nMETHOD:REQUEST\r\n" .
			"BEGIN:VEVENT\r\nUID:{$this->uid}\r\nDTSTAMP:20261201T100000Z\r\nSEQUENCE:0\r\n" . $extra .
			"DTSTART:20271001T100000Z\r\nDTEND:20271001T110000Z\r\nSUMMARY:Invitation\r\n" .
			"ORGANIZER:mailto:{$organizer}\r\nATTENDEE;PARTSTAT=NEEDS-ACTION:mailto:{$other->email}\r\n" .
			"END:VEVENT\r\nEND:VCALENDAR\r\n");
		$alreadyProcessed = false;
		$refused = false;
		try {
			(new \ReflectionMethod(Scheduler::class, 'processMessage'))->invokeArgs(null,
				[$vcalendar, $other->id, (object) ['email' => $organizer, 'name' => 'Organizer'], &$alreadyProcessed]);
		} catch (\Exception $e) {
			$this->assertSame(go()->t('You are not invited to this event', 'community', 'calendar'), $e->getMessage());
			$refused = true;
		}

		$linked = (bool) go()->getDbConnection()->selectSingleValue('id')
			->from('calendar_calendar_event')
			->where(['eventId' => $event->customFieldsModelId(), 'calendarId' => Calendar::fetchPersonal($other->id)])
			->single();
		$this->assertSame(!$linked, $refused);
		return $linked;
	}

	public function testEventOfSomeoneElseIsNotAdded(): void
	{
		$event = $this->createEvent(['privacy' => CalendarEvent::Private]);

		$this->assertFalse($this->invite($event, self::$users['other']->email));
		$this->assertFalse($this->invite($event, self::$users['owner']->email), 'The organizer of a local event is no proof');
	}

	public function testEventWithOtherParticipantsIsNotAdded(): void
	{
		$owner = self::$users['owner'];
		$event = $this->createEvent(['participants' => [
			$owner->id => self::participant($owner->email, ['owner' => true, 'attendee' => true]),
			'guest@example.com' => self::participant('guest@example.com'),
		]]);

		$this->assertFalse($this->invite($event, $owner->email));
	}

	/**
	 * The event isn't in the calendar of the participant, for example because their calendar was made later
	 */
	public function testParticipantGetsTheEvent(): void
	{
		$owner = self::$users['owner'];
		$other = self::$users['other'];
		$event = $this->createEvent(['participants' => [
			$owner->id => self::participant($owner->email, ['owner' => true, 'attendee' => true]),
			$other->id => self::participant(strtoupper($other->email)),
		]]);
		go()->getDbConnection()->delete('calendar_calendar_event', [
			'eventId' => $event->customFieldsModelId(), 'calendarId' => Calendar::fetchPersonal($other->id)
		])->execute();

		$this->assertTrue($this->invite($event, $owner->email));
	}

	/**
	 * The participants of an occurrence are stored as a whole or as a patch for one participant
	 */
	#[TestWith([true])]
	#[TestWith([false])]
	public function testParticipantOfOneOccurrenceGetsTheEvent(bool $patch): void
	{
		$owner = self::$users['owner'];
		$other = self::$users['other'];
		$organizer = self::participant($owner->email, ['owner' => true, 'attendee' => true]);
		$guest = self::participant($other->email);
		$event = $this->createEvent([
			'recurrenceRule' => (object) ['frequency' => 'weekly'],
			'participants' => [$owner->id => $organizer],
			'recurrenceOverrides' => ['2027-10-08T10:00:00' => $patch ?
				['participants/' . $other->id => $guest] :
				['participants' => [$owner->id => $organizer, $other->id => $guest]]
			]
		]);
		go()->getDbConnection()->delete('calendar_calendar_event', [
			'eventId' => $event->customFieldsModelId(), 'calendarId' => Calendar::fetchPersonal($other->id)
		])->execute();

		$this->assertTrue($this->invite($event, $owner->email, "RECURRENCE-ID:20271008T100000Z\r\n"));
	}

	/**
	 * An organizer outside GroupOffice invites another user later
	 */
	public function testExternalOrganizerCanInviteAnotherUser(): void
	{
		$owner = self::$users['owner'];
		$event = $this->createEvent([
			'isOrigin' => false,
			'replyTo' => self::EXTERNAL,
			'participants' => [
				self::EXTERNAL => self::participant(self::EXTERNAL, ['owner' => true]),
				$owner->id => self::participant($owner->email),
			]
		]);

		$this->assertFalse($this->invite($event, 'someone@example.com'), 'Another organizer');
		$this->assertTrue($this->invite($event, 'Organizer@example.com'));
	}
}
