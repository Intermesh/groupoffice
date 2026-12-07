<?php

namespace go\modules\community\calendar\controller;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\calendar\model\Calendar as CalendarModel;
use go\modules\community\calendar\model\CalendarEvent as EventModel;
use PHPUnit\Framework\TestCase;

/**
 * Calendar/set with "onDestroyRemoveEvents" must not remove events from calendars the user may not destroy.
 */
class CalendarDestroyTest extends TestCase
{
	private static ?User $outsider = null;
	private static bool $sendMessages;

	private $authState;
	private ?CalendarModel $calendar = null;
	private ?int $eventId = null;
	private ?int $calendarEventId = null;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		self::$sendMessages = EventModel::$sendSchedulingMessages;
		EventModel::$sendSchedulingMessages = false;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$name = uniqid('caldestroy');
			self::$outsider = new User();
			self::$outsider->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			self::assertTrue(self::$outsider->save(), self::$outsider->getValidationErrorsAsString());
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
		if (isset(self::$outsider->id)) {
			User::delete(['id' => self::$outsider->id]);
		}
		EventModel::$sendSchedulingMessages = self::$sendMessages;
		go()->setAuthState($authState);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->calendar = new CalendarModel();
		$this->calendar->name = uniqid('caldestroy');
		$this->calendar->setOwnerId(User::ID_SUPER_ADMIN);
		$this->assertTrue($this->calendar->save(), $this->calendar->getValidationErrorsAsString());

		$event = new EventModel();
		$event->calendarId = $this->calendar->id;
		$event->title = 'Private plan';
		$event->timeZone = 'Europe/Amsterdam';
		$event->start = new DateTime('2030-03-04 10:00:00');
		$event->duration = 'PT1H';
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());
		$this->calendarEventId = (int)$event->id;
		$this->eventId = (int)go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_calendar_event')
			->where(['id' => $event->id])
			->single();
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if ($this->calendar) {
			CalendarModel::delete(['id' => $this->calendar->id]);
		}
		if ($this->eventId) {
			go()->getDbConnection()->delete('calendar_calendar_event', ['eventId' => $this->eventId])->execute();
			go()->getDbConnection()->delete('calendar_event', ['eventId' => $this->eventId])->execute();
		}
		go()->setAuthState($this->authState);
	}

	private function linkCount(): int
	{
		return (int)go()->getDbConnection()->selectSingleValue('count(*)')
			->from('calendar_calendar_event')
			->where(['calendarId' => $this->calendar->id, 'eventId' => $this->eventId])
			->single();
	}

	public function testOutsiderCannotRemoveEventsFromCalendar(): void
	{
		$this->assertSame(1, $this->linkCount());

		go()->setAuthState(new TemporaryState(self::$outsider->id));
		$result = (new Calendar())->set(['onDestroyRemoveEvents' => true, 'destroy' => [$this->calendar->id]]);

		$this->assertArrayHasKey($this->calendar->id, $result['notDestroyed'] ?? []);
		$this->assertSame(1, $this->linkCount(), 'The event was removed from a calendar the user may not destroy');
		$this->assertNotNull(CalendarModel::findById($this->calendar->id));
	}

	public function testOwnerDestroyRemovesEventsFromCalendar(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$result = (new Calendar())->set(['onDestroyRemoveEvents' => true, 'destroy' => [$this->calendar->id]]);

		$this->assertContains($this->calendar->id, $result['destroyed']);
		$this->assertSame(0, $this->linkCount());
		$this->calendar = null;
	}

	/**
	 * The events go with the database cascade, so the calendar deletes their search records itself #38444
	 */
	public function testDestroyDeletesSearchOfEvents(): void
	{
		$search = ['entityTypeId' => EventModel::entityType()->getId(), 'entityId' => $this->calendarEventId];
		$searchCount = fn() => (int)go()->getDbConnection()->selectSingleValue('count(*)')->from('core_search')->where($search)->single();
		$this->assertSame(1, $searchCount());

		$this->assertTrue(CalendarModel::delete(['id' => $this->calendar->id]));
		$this->calendar = null;

		$this->assertSame(0, $searchCount(), 'The search record of the event is deleted with the calendar');
	}
}
