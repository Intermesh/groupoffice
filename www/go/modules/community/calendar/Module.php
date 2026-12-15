<?php
namespace go\modules\community\calendar;

use DateInterval;
use Faker\Generator;
use go\core;
use go\core\cron\GarbageCollection;
use go\core\db\Criteria;
use go\core\exception\Forbidden;
use go\core\http\PostResponseProcessor;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Link;
use go\core\demo\Scenario;
use go\core\model\Module as GoModule;
use go\core\model\Permission;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Property;
use go\core\orm\Query;
use go\core\model\Module as CoreModule;
use go\core\util\DateTime;
use go\modules\community\calendar\model\Calendar;
use go\modules\community\calendar\model\Participant;
use go\modules\community\calendar\model\Preferences;
use go\modules\community\calendar\model\BusyPeriod;
use go\modules\community\calendar\model\CalendarEvent;
use go\modules\community\calendar\model\ICalendarHelper;
use go\modules\community\calendar\model\Scheduler;
use go\modules\community\calendar\model\Settings;

class Module extends core\Module
{
	public static function getCategory(): string
	{
		return go()->t("Calendar", static::getPackage(), static::getName());
	}
	public function autoInstall(): bool
	{
		return true;
	}

	public function getStatus() : string {
		return self::STATUS_STABLE;
	}

	/**
	 * The system settings of the calendar module
	 *
	 * @return Settings
	 */
	public function getSettings()
	{
		return Settings::get();
	}

	/**
	 * Default sort order when installing. If null it will be auto generated.
	 * @return int|null
	 */
	public static function getDefaultSortOrder() : ?int{
		return 20;
	}


	public function getAuthor(): string
	{
		return "Intermesh BV <mdhart@intermesh.nl>";
	}

	public function getDocumentationURL(): ?string
	{
		return "https://www.group-office.com/docs/latest/using/calendar.html";
	}

	protected function rights(): array
	{
		return [
			'mayChangeCalendars', // allows Calendar/set (hide ui elements that use this)
			'mayChangeCategories', // allows creating global categories for everyone. Personal cats can always be created.
			'mayChangeResources',
			'mayChangeViews',
			'mayChangeOrganizer'
		];
	}

	/**
	 * Retrieves the availability for a given ID within the specified time range if the user has permissions.
	 *
	 * @param string $id The principal ID to check availability for.
	 * @param mixed $start The start time of the availability range.
	 * @param mixed $end The end time of the availability range.
	 * @return mixed The availability information for the specified parameters.
	 */
	public static function getAvailability($id, $start, $end) {
		return BusyPeriod::fetch($id, $start, $end);
	}

	public function defineListeners()
	{
		User::on(Property::EVENT_MAPPING, static::class, 'onMap');
		User::on(User::EVENT_AFTER_SAVE, static::class, 'onUserSave');
		Link::on(Entity::EVENT_FILTER, static::class, 'onLinkFilter');
		User::on(User::EVENT_ARCHIVE, static::class, 'onUserArchive');
		GarbageCollection::on(GarbageCollection::EVENT_RUN, static::class, 'onGarbageCollection');
	}

	public static function onLinkFilter(Filters $filters) {
		$filters->add('eventsBefore', function(Criteria $criteria, $value, \go\core\db\Query $query, array $filter){
			$query->join('calendar_calendar_event', 'ce', 'search.entityId = ce.id')
				->join('calendar_event', 'e', 'e.eventId = ce.eventId');
			$criteria
				->where('search.entityTypeId', '=', CalendarEvent::entityType()->getId())
				->andWhere('e.start','<', date('Y-m-d'));
		});

		$filters->add('eventsAfter', function(Criteria $criteria, $value, Query $query, array $filter){
			$query->join('calendar_calendar_event', 'ce', 'search.entityId = ce.id')
				->join('calendar_event', 'e', 'e.eventId = ce.eventId');
			$criteria
				->where('search.entityTypeId', '=', CalendarEvent::entityType()->getId())
				->andWhere('e.start','>=', date('Y-m-d'));
		});
		return true;
	}

	static function onUserSave(User $user, bool $wasNew) {
		if($wasNew) {
			if(core\model\Module::isAvailableFor("community", "calendar", $user->id)) {
				Calendar::createDefault($user);
			}
		}else if (!$user->isNew() && $user->isModified('email')) {
			$pIds = go()->getDbConnection()->selectSingleValue('CONCAT("Calendar:",id)')->from('calendar_calendar')
				->where('groupId', 'IS NOT', null)
				->andWhere('ownerId', '=', $user->id)->all();

			if(!empty($pIds)) {
				go()->getDbConnection()
					->update('core_principal', ['email' => $user->email], ['id' => $pIds])
					->execute();
			}
		}

	}

	static function onUserArchive(User $user, core\util\ArrayObject $aclIds) {
		if (($calendarId = $user->calendarPreferences->defaultCalendarId) && ($calendar = Calendar::findById($calendarId))) {
			$aclIds[] = $calendar->findAclId();
		}
	}

	public static function onGarbageCollection() {

		// Delete event_data that is not in any calendar anymore.
		$stmt = go()->getDbConnection()->delete('calendar_event', (new Query)
			->tableAlias('e')
			->join("calendar_calendar_event", "ce", 'e.eventId = ce.eventId', 'LEFT')
			->where('ce.eventId', 'IS', null)
		);
//		 echo $stmt;
		$stmt->execute();

		go()->debug("Cleaned up " . $stmt->rowCount() ." events without any calendar entries.");
	}
	public static function onMap(core\orm\Mapping $mapping)
	{
		$mapping->addHasOne('calendarPreferences', Preferences::class, ['id' => 'userId'], true);
	}

	// https://uri/path/api/download.php?blob=community/calendar/calendar/1
	public function downloadCalendar($id) {

		$calendar = Calendar::findById($id);
		if(!$calendar || $calendar->getPermissionLevel() < Acl::LEVEL_MANAGE) {
			throw new Forbidden('You need manage permission to export this calendar');
		}
		$this->outputIcs($calendar);
	}

	private function outputIcs(Calendar $calendar, $after = null) {
		set_time_limit(0);

		header('Content-Type: text/calendar; charset=UTF-8; component=vcalendar');
		header('Content-Disposition: ' . \go\core\http\Response::contentDisposition('attachment', $calendar->name.' ('.$calendar->id.') '.date('Y-m-d').'.ics'));

		$ics = self::ics($calendar, $after);
		// the header throws an exception for an invalid time zone, before the output buffers are closed
		echo $ics->current();
		while(ob_get_level() > 0) {
			ob_end_flush();
		}

		for($ics->next(); $ics->valid(); $ics->next()) {
			echo $ics->current();
			flush();
		}
	}

	/**
	 * The iCalendar export of a calendar in parts: the header, each event and the end
	 *
	 * The events are read one by one, so a large calendar can be streamed.
	 *
	 * @param Calendar $calendar
	 * @param string|null $after Only events after this date (Y-m-d)
	 * @return \Generator<string>
	 */
	private static function ics(Calendar $calendar, ?string $after = null): \Generator
	{
		yield self::icsHeader($calendar);

		$events = CalendarEvent::find()->filter(['inCalendars' => $calendar->id]);
		if($after !== null) {
			$events->filter(['after' => $after]);
		}
		foreach($events as $ev) {
			$vcal = ICalendarHelper::toVObject($ev);
			$part = '';
			foreach($vcal->VEVENT as $vevent) {
				$part .= $vevent->serialize();
			}
			yield $part;
		}
		yield "END:VCALENDAR\r\n";
	}

	/**
	 * The start of an iCalendar export of a calendar, up to the events
	 *
	 * The properties are escaped by VObject, so a description with a line break or ";" can't add properties or events.
	 *
	 * @param Calendar $calendar
	 * @return string
	 */
	private static function icsHeader(Calendar $calendar): string
	{
		$vcalendar = new \Sabre\VObject\Component\VCalendar();

		$ics = "BEGIN:VCALENDAR\r\n";
		$ics .= "VERSION:2.0\r\n";
		$ics .= "PRODID:".str_replace('{VERSION}', go()->getVersion(),CalendarEvent::PROD)."\r\n";
		$ics .= "METHOD:PUBLISH\r\n";

		if ($calendar->timeZone) {
			// throws an exception for an invalid time zone
			$tz = new model\VTimezone($calendar->timeZone);
			$ics .= $vcalendar->createProperty("X-WR-TIMEZONE", $calendar->timeZone)->serialize();
			$ics .= $tz->serialize();
		}

		if($calendar->description) {
			$ics .= $vcalendar->createProperty("X-WR-CALDESC", $calendar->description)->serialize();
		}

		return $ics;
	}

	// https://uri/path/api/page.php/community/calendar/ics/key
	public function pageIcs(string $key) {
		// No auth needed but publishKey most be known to read
		$calendar = Calendar::find()->where(['publishKey' => $key])->single();
		if($calendar) {
			$this->outputIcs($calendar, date('Y-m-d', strtotime('first day of last month')));
		} else {
			throw new Forbidden("Unauthorized");
		}
	}

	public function downloadIcs($key) {
		$ev = CalendarEvent::findById($key);
		if (!$ev || !$ev->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new Forbidden();
		}

		header('Content-Type: text/calendar; charset=UTF-8; component=vevent');
		echo $ev->toVObject();
	}

	/**
	 * The calendars of the logged in user that are shown in the calendar. For the print pages, which are loaded
	 * directly by the browser through api/page.php, so nothing has checked the login before they run.
	 *
	 * @return string[]
	 * @throws Forbidden when not logged in
	 */
	private function visibleCalendarIds(): array
	{
		go()->setAuthState(new core\jmap\State());
		if(!go()->getAuthState()->isAuthenticated()) {
			throw new Forbidden();
		}

		$calendars = Calendar::find()->selectSingleValue('calendar_calendar.id')
			//->join('calendar_calendar_user', 'cu','cu.userId = '.go()->getUserId().' AND cu.calendarId = t.id')
			->where('caluser.isVisible', '=',1)->andWhere('caluser.isSubscribed','=', true);
		// Users may subscribe to calendars with free / busy permission only. Those aren't printed, because the reports
		// print the details of the events.
		Calendar::applyAclToQuery($calendars, Acl::LEVEL_READ);
		return $calendars->all();
	}

	public function pagePrint($type,$date) {
		$calendarIds = $this->visibleCalendarIds();
		//$calendarIds = json_decode($calendars);
		switch($type) {
			case 'day': $this->printDay(new \DateTime($date), $calendarIds); break;
			case 'days': $this->printWeek($date, $calendarIds, 5);break;
			case 'week' : $this->printWeek($date, $calendarIds, 7);break;
			case 'month' : $this->printMonth(new \DateTime($date), $calendarIds);break;
			//case 'list' : $this->printList(new \DateTime($date), new DateTime($end), $calendarIds);break;
		}
	}

	public function pagePrintRange($type,$days, $date) {
		$calendarIds = $this->visibleCalendarIds();

		$days = (int) $days;
		if($days < 1 || $days > 366) {
			throw new core\http\Exception(400, "Invalid number of days");
		}

		$this->printWeeks(new \DateTime($date),$days, $calendarIds);
	}

	public function pagePrintList($start, $end) {

		$calendarIds = $this->visibleCalendarIds();

		$report = new reports\ListView();
		$report->day = new DateTime($start);;
		$report->end = new DateTime($end);
		$report->calendarIds = $calendarIds;
		$report->render();

		$report->Output('calendar_list_'.$start.'_'.$end.'.pdf');
	}

	private function printDay($start, $calendarIds){

		$end = (clone $start)->modify('+1 days');

		$report = new reports\Day();
		$report->day = $start;
		$report->end = $end;
		foreach($calendarIds as $id) {
			$events = CalendarEvent::find()->filter([
				'before'=>$end->format('Y-m-d'),
				'after'=>$start->format('Y-m-d'),
				'inCalendars'=>[$id]
			])->all();


			$report->setEvents($events);
			$report->render();
			$report->calendarName = Calendar::find(['name'])->selectSingleValue('name')->where(['id'=>$id])->single();
		}
		$report->Output('calendar_day_'.$start->format('Y-m-d').'.pdf');
	}

	private function printWeek($date, $calendarIds, $span){

		$report = new reports\Week();

		$date = (new \DateTime($date));
		$dayDiff = (int) $date->format('w') - $report->firstWeekday;

		$start = $date->sub(new DateInterval("P" . $dayDiff . "D"));
		$end = (clone $start)->modify('+'.$span.' days');


		$report->dayCount = $span;
		$report->day = $start;
		$report->end = $end;
		foreach($calendarIds as $id) {
			$events = CalendarEvent::find()->filter([
				'before'=>$end->format('Y-m-d'),
				'after'=>$start->format('Y-m-d'),
				'inCalendars'=>[$id]
			])->all();


			$report->setEvents($events);
			$report->render();
			$report->calendarName = Calendar::find(['name'])->selectSingleValue('name')->where(['id'=>$id])->single();
		}
		$report->Output('calendar_week_'.$start->format('Y-m-d').'_'.$end->format('Y-m-d').'.pdf');
	}

	private function printWeeks($date, $amount, $calendarIds) {
		$start = clone $date;
		$end = (clone $start)->modify("+$amount days");

		$events = CalendarEvent::find()->filter([
			'before'=>$end->format('Y-m-d'),
			'after'=>$start->format('Y-m-d'),
			'inCalendars'=>$calendarIds
		])->all();

		$days = $start->diff($end)->days;
		$firstWd = go()->getAuthState()->getUser(['firstWeekday'])->firstWeekday;
		$dayName = $firstWd===1 ? 'Monday' : 'Sunday';
		if($days > 6 && $start->format('w') != $firstWd)
			$start->modify('last '.$dayName);

		$report = new reports\Month();
		$report->day = $start;
		$report->end = $end;
		$report->printMonth = false;


		$rows = Calendar::find()->select(['calendar_calendar.id AS id', 'name', 'COALESCE(caluser.color, calendar_calendar.defaultColor) AS color'])->where(['id' => $calendarIds])->fetchMode(\PDO::FETCH_ASSOC | \PDO::FETCH_UNIQUE)->all();
		$report->calendars = array_column($rows, null, 'id');
		$report->setEvents($events);
		$report->render();

		$report->Output('calendar_weeks_'.$start->format('Y-m-d').'_'.$end->format('Y-m-d').'.pdf');
	}

	private function printMonth($date, $calendarIds) {

		$report = new reports\Month();
		$dates = $report->getStartEndOfMonth($date->format("n"), $date->format("Y"));
		$report->day = $dates[0];
		$report->end = $dates[1];
		$rows = Calendar::find()->select(['calendar_calendar.id AS id', 'name', 'COALESCE(caluser.color, calendar_calendar.defaultColor) AS color'])->where(['id' => $calendarIds])->fetchMode(\PDO::FETCH_ASSOC | \PDO::FETCH_UNIQUE)->all();
		$report->calendars = array_column($rows, null, 'id');
		foreach($report->calendars as $id => $attr) {

			$events = CalendarEvent::find()->filter([
				'before'=>$report->end->format('Y-m-d'),
				'after'=>$report->day->format('Y-m-d'),
				'inCalendars'=>[$id]
			])->all();
			$report->setEvents($events);
			$report->render();
			$report->calendarName = $attr['name'];
		}
		$report->Output('calendar_month_'.$date->format('Y-m').'.pdf');
	}



	public function pageInvite($uid,$secret) {

		go()->setAuthState(new core\jmap\State());
		$event = CalendarEvent::find()
			->join('calendar_participant', 'p', 'p.eventId = eventdata.eventId', 'LEFT')
			->where(['p.scheduleSecret' => $secret, 'eventdata.uid'=>$uid])->single();
		if(!$event) {
			throw new Forbidden();
		}
		$title = go()->t('Event page', 'community', 'calendar');
		$method = 'PAGE'; // will show participation statusses or other participants
		$url = '';
		foreach($event->participants as $p) {
			if($p->checkSecret($secret)){
				$participant = $p;
			}
		}
		if(!$participant) {
			throw new Forbidden();
		}
		if(isset($_GET['reply']) && $participant->participationStatus !== $_GET['reply'] && in_array($_GET['reply'], ['accepted', 'tentative', 'declined'])) {
			$participant->participationStatus = $_GET['reply'];
			CalendarEvent::$sendSchedulingMessages=true;
			if(!$event->save()) {
				throw new \Exception('Could not update participation status');
			}
		}
		$status = [$participant->participationStatus => 'active'];
		require(go()->getEnvironment()->getInstallFolder() . '/views/Extjs3/themes/Paper/pageHeader.php');
		include __DIR__.'/views/imip.php'; // use same html as email because why not
		require(go()->getEnvironment()->getInstallFolder() . '/views/Extjs3/themes/Paper/pageFooter.php');
	}

	protected function beforeInstall(GoModule $model): bool
	{
		// Share module with Internal group
		$model->permissions[Group::ID_INTERNAL] = (new Permission($model))
			->setRights(['mayRead' => true]);

		return parent::beforeInstall($model);
	}

	protected function afterInstall(CoreModule $model): bool {
		cron\ScanEmailForInvites::install("*/5 * * * *");
		cron\ImportWebcalIcs::install("*/15 * * * *");

		Calendar::entityType()->setDefaultAcl([core\model\Group::ID_INTERNAL => Acl::LEVEL_READ]);

		return parent::afterInstall($model);
	}

	/**
	 * Creates the meetings of the demo scenario around today, in the calendar of the organizer
	 *
	 * @throws core\orm\exception\SaveException
	 * @throws \Exception
	 */
	public function demo(Generator $faker)
	{
		$first = Scenario::recurringMeetings()[0][0];
		if (CalendarEvent::find()->where('title', '=', $first)->single()) {
			return;
		}

		// The whole team joins the recurring meetings
		$team = array_keys(Scenario::team());

		foreach (Scenario::recurringMeetings() as [$title, $weekday, $time, $minutes, $location, $organizer, $interval]) {
			echo ".";
			// First occurrence on that weekday, eight weeks ago
			$start = Scenario::day(0, $time);
			$start->modify('-' . ((int)$start->format('N') - $weekday) . ' days')->modify('-8 weeks');

			$event = $this->demoEvent($title, $start, $minutes, $location, $organizer, array_diff($team, [$organizer]), []);
			$event->setRecurrenceRule(['frequency' => 'weekly', 'interval' => $interval, 'byDay' => [['day' => strtolower(substr($start->format('D'), 0, 2))]]]);
			if (!$event->save()) {
				throw new core\orm\exception\SaveException($event);
			}
		}

		// Olivia, the demo user, keeps an eye on the calendars of her project team
		foreach (['sofia', 'lucas', 'priya'] as $key) {
			Scenario::setForTeam(Calendar::class, $this->demoCalendarId(Scenario::user($key)), ['isSubscribed' => true, 'isVisible' => true], ['olivia']);
		}

		foreach (Scenario::meetings() as [$title, $day, $time, $minutes, $location, $organizer, $attendees, $contacts, $projectKey]) {
			echo ".";
			$event = $this->demoEvent($title, Scenario::day($day, $time), $minutes, $location, $organizer, $attendees, $contacts);
			if (!$event->save()) {
				throw new core\orm\exception\SaveException($event);
			}

			Scenario::link($event, Scenario::project($projectKey));
			if (!empty($contacts)) {
				$org = explode('.', $contacts[0])[0];
				Scenario::link($event, Scenario::organization($org));
			}
		}
	}

	/**
	 * @param string[] $attendees team member keys
	 * @param string[] $contacts customer contact keys "org.person"
	 * @throws core\orm\exception\SaveException
	 */
	private function demoEvent(string $title, \DateTime $start, int $minutes, string $location, string $organizer, array $attendees, array $contacts): CalendarEvent
	{
		$owner = Scenario::user($organizer);

		$event = new CalendarEvent();
		$event->calendarId = $this->demoCalendarId($owner);
		$event->timeZone = $start->getTimezone()->getName();
		$event->start = $start;
		$event->duration = 'PT' . $minutes . 'M';
		$event->title = $title;
		$event->location = $location;
		$event->createdBy = $owner->id;

		$participant = new Participant($event);
		$participant->email = $owner->email;
		$participant->name = $owner->displayName;
		$participant->setRoles(['owner' => true, 'attendee' => true]);
		$participant->participationStatus = Participant::Accepted;
		$event->participants[$owner->id] = $participant;

		foreach ($attendees as $i => $key) {
			$user = Scenario::user($key);
			$participant = new Participant($event);
			$participant->email = $user->email;
			$participant->name = $user->displayName;
			$participant->setRoles(['attendee' => true]);
			// Most colleagues have answered, some haven't yet
			$participant->participationStatus = $i % 4 == 3 ? Participant::NeedsAction : Participant::Accepted;
			$event->participants[$user->id] = $participant;
		}

		foreach ($contacts as $key) {
			$contact = Scenario::person($key);
			$participant = new Participant($event);
			$participant->email = $contact->emailAddresses[0]->email;
			$participant->name = $contact->name;
			$participant->setRoles(['attendee' => true]);
			$participant->participationStatus = Participant::Accepted;
			$event->participants[Scenario::principal($key)] = $participant;
		}

		return $event;
	}

	private function demoCalendarId(User $user): int
	{
		$id = Calendar::fetchPersonal($user->id);
		if ($id) {
			return $id;
		}

		$calendar = Calendar::createFor($user->id);
		$calendar->name = $user->displayName;
		$calendar->timeZone = $user->timezone;
		$calendar->setOwnerId($user->id);
		$calendar->createdBy = $user->id;
		$calendar->setAcl([Group::ID_INTERNAL => Acl::LEVEL_READ]);
		if (!$calendar->save()) {
			throw new core\orm\exception\SaveException($calendar);
		}
		return $calendar->id;
	}
}