<?php

namespace go\modules\community\calendar\model;

use go\core\db\Criteria;
use go\core\orm\Mapping;
use go\core\orm\Property;

// User.calendarPreferences
// go.User.calendarPreferences

class Preferences extends Property
{
	use \go\core\orm\DeferredSettersTrait;

	public int $userId;

	/** @var bool  If true, enables multiple time zone support. */
	public bool $useTimeZones = false;

	/** @var bool If true, shows week number in calendar. */
	public bool $showWeekNumbers = true;

	/** If true, show tool tip popup when the mouse hovers over events and tasks. */
	public bool $showTooltips = true;

	/** @var bool If true, show events that you have RSVPed "no" to */
	public bool $showDeclined = false;

	/** @var bool Show birthdays on the calendar */
	public bool $birthdaysAreVisible = false;

	public bool $multiLine = false;

	/** @var bool Show an event in the color of its category when one calendar is visible and the event has one category */
	public bool $showCategoryColor = false;

	/** @var bool Print the week and workweek in a grid with hours (print/week, print/days) instead of a list per day (printRange) */
	public bool $printWeekInGrid = false;

	/** @var bool Show birthdays on the calendar */
	public bool $tasksAreVisible = false;
	/** @var bool Show birthdays on the calendar */
	public bool $holidaysAreVisible = false;

	/** @var ?string The id of the user's default calendar. */
	public ?string $defaultCalendarId = null;

	/** @var ?string The id of the calendar where the user's invite go into  */
	public ?string $personalCalendarId = null;

	/**
	 * If true, whenever an event invitation is received, add the event to the
	 * user's calendar with the id given in *autoAddCalendarId*.
	 * @var bool
	 */
	public bool $autoAddInvitations = true;


	/**
	 * If true, for emails where the event is auto-added to the calendar, mark
	 * the email as read and file in the folder specified by *autoAddFileIn*.
	 * @var bool
	 */
	public bool $markReadAndFileAutoAdd = false;

	/**
	 * If true, whenever an update to an event already in the user's calendar
	 * is received, update the event in the user's calendar, or delete it if
	 * the event is cancelled.
	 * @var bool
	 */
	public bool $autoUpdateInvitations = false;

	/**
	 * If true, for emails where the event is auto-updated, mark the email
	 * as read and file in the folder specified by *autoUpdateFileIn*.
	 * @var boolean
	 */
	public bool $markReadAndFileAutoUpdate = false;

	/** @var ?string date last scan was performed in internal_date format eg: "1-Mar-2019" */
	public ?string $lastProcessed = null;
	/** @var ?int UID of the last processed email */
	public ?int $lastProcessedUid = null;


	/** @var int the amount of minutes the event should snap to when dragged over the weekview. */
	public int $weekViewGridSnap = 15;

	/** @var int a percentage of view height a single hour should be */
	public int $weekViewGridSize = 7; //vh

	/** @var ?string Which view to show first when the user opens the calendar. */
	public ?string $startView = null;

	/** @var ?string ISO signed duration for a new event or null for full day. */
	public ?string $defaultDuration = null;

	protected static function defineMapping(): Mapping {
		return parent::defineMapping()->addTable("calendar_preferences", "ccs");
	}

	public function getSyncCalendarIds() {
		return Calendar::findFor($this->userId)
			->where('syncToDevice', '=', true)
			->selectSingleValue('calendar_calendar.id')
			->all();
	}

	public function setSyncCalendarIds(array $calendarIds) {
		// Not here: the setter runs before the permission check of the update. See DeferredSettersTrait.
		$this->defer('syncCalendarIds', fn() => $this->saveSyncCalendarIds($calendarIds));
	}

	private function saveSyncCalendarIds(array $calendarIds): void {

		$calendars = Calendar::findFor($this->userId)
			->where('syncToDevice', '=', true);
		if(!empty($calendarIds)) {
			$calendars->andWhere('calendar_calendar.id', '!=', $calendarIds);
		}
		foreach($calendars as $calendar) {
			$calendar->syncToDevice = false;
			$calendar->save();
		}

		if(!empty($calendarIds)) {
			$calendars = Calendar::findFor($this->userId)
				->where(
					(new Criteria())
						->where('syncToDevice', '=', false)
						->orWhere('syncToDevice', '=', null)
				)->andWhere('calendar_calendar.id', '=', $calendarIds);


			foreach ($calendars as $calendar) {
				$calendar->syncToDevice = true;
				$calendar->save();
			}
		}

	}


	public function getSubscribedCalendarIds() {
		return Calendar::findFor($this->userId)
			->where('isSubscribed', '=', true)
			->selectSingleValue('CAST(calendar_calendar.id as CHAR)')
			->all();
	}

	public function setSubscribedCalendarIds(array $calendarIds) {
		// Not here: the setter runs before the permission check of the update. See DeferredSettersTrait.
		$this->defer('subscribedCalendarIds', fn() => $this->saveSubscribedCalendarIds($calendarIds));
	}

	private function saveSubscribedCalendarIds(array $calendarIds): void {

		$calendars = Calendar::findFor($this->userId)
			->where('isSubscribed', '=', true);

		if(!empty($calendarIds)) {
			$calendars->andWhere('calendar_calendar.id', '!=', $calendarIds);
		}

		$test = (string) $calendars;


		foreach($calendars as $calendar) {
			$calendar->isSubscribed = false;
			$calendar->save();
		}

		if(!empty($calendarIds)) {
			$calendars = Calendar::findFor($this->userId)
				->where(
					(new Criteria())
						->where('isSubscribed', '=', false)
						->orWhere('isSubscribed', '=', null)
				)->andWhere('calendar_calendar.id', '=', $calendarIds);

			foreach ($calendars as $calendar) {
				$calendar->isSubscribed = true;
				$calendar->save();
			}
		}

	}

}