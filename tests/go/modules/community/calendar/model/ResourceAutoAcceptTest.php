<?php

namespace go\modules\community\calendar\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\core\util\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * A resource of a resource group with "Auto-accept available resources" accepts a booking when it is free (#1646).
 */
class ResourceAutoAcceptTest extends TestCase
{
	private static ?ResourceGroup $group = null;
	private static ?Calendar $room = null;
	private static bool $sendMessages;

	private $authState;
	/** @var string[] uids of the events to delete */
	private array $uids = [];

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		self::$sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$group = new ResourceGroup();
			self::$group->name = uniqid('rooms');
			self::$group->autoAccept = true;
			self::$group->defaultOwnerId = User::ID_SUPER_ADMIN;
			self::assertTrue(self::$group->save(), self::$group->getValidationErrorsAsString());

			self::$room = new Calendar();
			self::$room->name = uniqid('room');
			self::$room->groupId = self::$group->id;
			self::assertTrue(self::$room->save(), self::$room->getValidationErrorsAsString());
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
		if (isset(self::$room)) {
			CalendarEvent::delete(['calendarId' => self::$room->id]);
			Calendar::delete(['id' => self::$room->id]);
		}
		if (isset(self::$group)) {
			ResourceGroup::delete(['id' => self::$group->id]);
		}
		CalendarEvent::$sendSchedulingMessages = self::$sendMessages;
		go()->setAuthState($authState);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::$group->autoAccept = true;
		$this->assertTrue(self::$group->save());
	}

	protected function tearDown(): void
	{
		if ($this->uids) {
			$ids = CalendarEvent::find()->selectSingleValue('cce.id')->where(['eventdata.uid' => $this->uids])->all();
			if ($ids) {
				CalendarEvent::delete(['id' => $ids]);
			}
		}
		go()->setAuthState($this->authState);
	}

	private function roomId(): string
	{
		return 'Calendar:' . self::$room->id;
	}

	private function organizer(): array
	{
		return ['email' => 'admin@intermesh.localhost', 'name' => 'Admin', 'roles' => ['owner' => true, 'attendee' => true], 'kind' => 'individual', 'participationStatus' => 'accepted'];
	}

	private function room(): array
	{
		return ['email' => 'admin@intermesh.localhost', 'name' => self::$room->name, 'roles' => ['attendee' => true], 'kind' => 'resource', 'participationStatus' => 'needs-action'];
	}

	private function createEvent(string $start, bool $withRoom): CalendarEvent
	{
		$event = new CalendarEvent();
		$event->calendarId = Calendar::fetchPersonal(User::ID_SUPER_ADMIN);
		$event->title = 'Meeting';
		$event->timeZone = 'Europe/Amsterdam';
		$event->start = new DateTime($start);
		$event->duration = 'PT1H';
		$participants = [User::ID_SUPER_ADMIN => $this->organizer()];
		if ($withRoom) {
			$participants[$this->roomId()] = $this->room();
		}
		$event->setValues(['participants' => $participants]);
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());
		$this->uids[] = $event->uid;
		return $event;
	}

	private function roomStatus(CalendarEvent $event): string
	{
		return CalendarEvent::findById($event->id)->participants[$this->roomId()]->participationStatus;
	}

	public function testBookingOfFreeResourceIsAccepted(): void
	{
		$event = $this->createEvent('2031-03-03 10:00:00', true);
		$this->assertEquals(Participant::Accepted, $this->roomStatus($event));
	}

	public function testResourceAddedToExistingEventIsAccepted(): void
	{
		$event = $this->createEvent('2031-03-04 10:00:00', false);

		$event = CalendarEvent::findById($event->id);
		$event->setValues(['participants' => [$this->roomId() => $this->room()]]);
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());

		$this->assertEquals(Participant::Accepted, $this->roomStatus($event));
	}

	public function testMovedBookingIsAcceptedAgain(): void
	{
		$event = $this->createEvent('2031-03-05 10:00:00', true);

		$event = CalendarEvent::findById($event->id);
		$event->start = new DateTime('2031-03-05 14:00:00');
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());

		$this->assertEquals(Participant::Accepted, $this->roomStatus($event), 'The booking itself does not make the resource busy');
	}

	public function testBusyResourceIsNotAccepted(): void
	{
		$this->createEvent('2031-03-06 10:00:00', true);
		$event = $this->createEvent('2031-03-06 10:30:00', true);
		$this->assertEquals(Participant::NeedsAction, $this->roomStatus($event));
	}

	public function testResourceIsNotAcceptedWithoutAutoAccept(): void
	{
		self::$group->autoAccept = false;
		$this->assertTrue(self::$group->save());

		$event = $this->createEvent('2031-03-07 10:00:00', true);
		$this->assertEquals(Participant::NeedsAction, $this->roomStatus($event));
	}
}
