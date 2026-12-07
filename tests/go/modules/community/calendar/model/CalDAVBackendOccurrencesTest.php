<?php

namespace go\modules\community\calendar\model;

use go\core\acl\model\AclItemEntity;
use go\core\auth\TemporaryState;
use go\core\dav\davacl\PrincipalBackend;
use go\core\dav\davacl\PrincipalCollection;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\calendar\Module;
use PHPUnit\Framework\TestCase;
use Sabre\CalDAV;
use Sabre\DAV;
use Sabre\DAVACL;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\VObject;

/**
 * Invitations to single occurrences of a series, without the series, are saved as an event per occurrence with the
 * same UID and so the same URI. CalDAV must serve them as one resource with all occurrences, otherwise clients only
 * get one of them (#38417).
 */
class CalDAVBackendOccurrencesTest extends TestCase
{
	private static ?User $user = null;
	private static int $calendarId;
	private static bool $sendMessages;

	private string $uid;

	public static function setUpBeforeClass(): void
	{
		self::$sendMessages = CalendarEvent::$sendSchedulingMessages;
		CalendarEvent::$sendSchedulingMessages = false;

		// The user is reused and never deleted so other tests that rely on low user ids keep working.
		$user = User::find()->where(['username' => 'davoccurrences'])->single();
		if (!$user) {
			$user = new User();
			$user->username = 'davoccurrences';
			$user->displayName = 'Occurrences';
			$user->email = $user->recoveryEmail = 'davoccurrences@intermesh.localhost';
			$user->setPassword('sdfTgs-Dfgg-$#ddg');
			if (!$user->save()) {
				throw new \RuntimeException(json_encode($user->getValidationErrors()));
			}
		}
		self::$user = $user;
		self::actAs($user->id);
		self::$calendarId = (int) Calendar::fetchPersonal($user->id);
		$calendar = Calendar::findById(self::$calendarId);
		$calendar->isSubscribed = true;
		$calendar->syncToDevice = true;
		if (!$calendar->save()) {
			throw new \RuntimeException(json_encode($calendar->getValidationErrors()));
		}
	}

	public static function tearDownAfterClass(): void
	{
		CalendarEvent::$sendSchedulingMessages = self::$sendMessages;
		go()->setAuthState(new TemporaryState(1));
	}

	protected function setUp(): void
	{
		$this->uid = uniqid('davoccurrences');
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(1));
		$eventIds = go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_event')
			->where(['uid' => $this->uid])
			->all();
		if ($eventIds) {
			go()->getDbConnection()->delete('calendar_calendar_event', ['eventId' => $eventIds])->execute();
		}
		Module::onGarbageCollection();
	}

	/**
	 * Permission levels are cached per process, which is one user in a real DAV request
	 */
	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		(new \ReflectionProperty(AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);
		(new \ReflectionProperty(Acl::class, 'permissionLevelCache'))->setValue(null, []);
	}

	private function request(string $method, string $file = '', ?string $body = null, array $headers = [], ?Response &$response = null): int
	{
		self::actAs(self::$user->id);
		$principalBackend = new PrincipalBackend();
		$server = new DAV\Server([
			new PrincipalCollection($principalBackend),
			new CalDAV\CalendarRoot($principalBackend, new CalDAVBackend())
		]);
		$server->setBaseUri('/dav/');
		$server->addPlugin(new DAV\Auth\Plugin(new class(self::$user->username) implements DAV\Auth\Backend\BackendInterface {
			public function __construct(private string $username) {}

			public function check(\Sabre\HTTP\RequestInterface $request, \Sabre\HTTP\ResponseInterface $response): array
			{
				return [true, 'principals/' . $this->username];
			}

			public function challenge(\Sabre\HTTP\RequestInterface $request, \Sabre\HTTP\ResponseInterface $response): void
			{
			}
		}));
		$server->addPlugin(new CalDAV\Plugin());
		$server->addPlugin(new DAVACL\Plugin());

		$request = new Request($method, $this->collectionUrl() . $file, $headers, $body);
		$request->setBaseUrl('/dav/');
		$response = new Response();
		$server->httpRequest = $request;
		$server->httpResponse = $response;
		try {
			$server->invokeMethod($request, $response, false);
		} catch (DAV\Exception $e) {
			return $e->getHTTPCode();
		}
		return $response->getStatus();
	}

	private function collectionUrl(): string
	{
		return '/dav/calendars/' . self::$user->username . '/c-' . self::$calendarId . '/';
	}

	private function uri(): string
	{
		return CalendarEvent::defaultUri($this->uid);
	}

	/**
	 * A VEVENT of an invitation to one occurrence of a series by an organizer outside GroupOffice
	 */
	private function vevent(string $recurrenceId, string $start, string $partStat = 'NEEDS-ACTION'): string
	{
		return "BEGIN:VEVENT\r\n" .
			"UID:{$this->uid}\r\nDTSTAMP:20261201T100000Z\r\nSEQUENCE:0\r\n" .
			"RECURRENCE-ID:{$recurrenceId}\r\n" .
			"DTSTART:{$start}\r\nDURATION:PT1H30M\r\nSUMMARY:Board meeting\r\n" .
			"ORGANIZER;CN=Organizer:mailto:organizer@example.com\r\n" .
			"ATTENDEE;CN=Occurrences;PARTSTAT={$partStat}:mailto:" . self::$user->email . "\r\n" .
			"END:VEVENT\r\n";
	}

	private function ics(string ...$vevents): string
	{
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n" . implode('', $vevents) . "END:VCALENDAR\r\n";
	}

	/**
	 * Save an invitation to one occurrence the way the scheduler does: as its own event with a recurrenceId
	 */
	private function invite(string $recurrenceId, string $start): void
	{
		self::actAs(self::$user->id);
		$event = new CalendarEvent();
		$event->calendarId = self::$calendarId;
		$event->isOrigin = false;
		$event->replyTo = 'organizer@example.com';
		$event = ICalendarHelper::parseVObject($this->ics($this->vevent($recurrenceId, $start)), $event);
		$this->assertTrue($event->save(), json_encode($event->getValidationErrors()));
		// like after a first sync, so the listing and GET have the same ETag
		$event->icsBlob();
	}

	private function inviteTwoOccurrences(): void
	{
		$this->invite('20270406T133000Z', '20270413T133000Z');
		$this->invite('20270504T133000Z', '20270504T133000Z');
		// The ETag has a resolution of a second. Saved earlier, so a change in this test gives another ETag.
		go()->getDbConnection()->update('calendar_event', ['modifiedAt' => '2026-01-01 00:00:00'], ['uid' => $this->uid])->execute();
	}

	/**
	 * @return array<string, array> The saved occurrences by recurrence ID with their start and participation status
	 */
	private function occurrences(): array
	{
		$rows = go()->getDbConnection()->select('e.recurrenceId, e.start, p.participationStatus')
			->from('calendar_event', 'e')
			->join('calendar_calendar_event', 'cce', 'cce.eventId = e.eventId')
			->join('calendar_participant', 'p', 'p.eventId = e.eventId AND p.email = :email')
			->bind(':email', self::$user->email)
			->where(['e.uid' => $this->uid, 'cce.calendarId' => self::$calendarId])
			->all();
		$result = [];
		foreach ($rows as $row) {
			$result[$row['recurrenceId']] = ['start' => $row['start'], 'status' => $row['participationStatus']];
		}
		ksort($result);
		return $result;
	}

	/**
	 * @return string[] The RECURRENCE-IDs in the iCalendar data
	 */
	private function recurrenceIds(string $data): array
	{
		$ids = [];
		foreach (VObject\Reader::read($data)->select('VEVENT') as $vevent) {
			$ids[] = $vevent->{'RECURRENCE-ID'}->getDateTime()->format('Y-m-d\TH:i:s');
		}
		sort($ids);
		return $ids;
	}

	private function get(?string &$etag = null): string
	{
		$this->assertSame(200, $this->request('GET', $this->uri(), null, [], $response));
		$etag = $response->getHeader('ETag');
		return $response->getBodyAsString();
	}

	public function testOccurrencesAreOneResource(): void
	{
		$this->inviteTwoOccurrences();

		$this->assertSame(207, $this->request('PROPFIND', '', '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>', ['Depth' => '1'], $response));
		$body = $response->getBodyAsString();
		$this->assertSame(1, substr_count($body, $this->uri()), 'The URI must be listed once');

		$data = $this->get($etag);
		$this->assertSame(['2027-04-06T13:30:00', '2027-05-04T13:30:00'], $this->recurrenceIds($data));
		$this->assertStringContainsString(htmlspecialchars($etag), $body, 'The listing must have the same ETag as GET');

		$multiget = '<?xml version="1.0"?><c:calendar-multiget xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">' .
			'<d:prop><d:getetag/><c:calendar-data/></d:prop><d:href>' . $this->collectionUrl() . $this->uri() . '</d:href></c:calendar-multiget>';
		$this->assertSame(207, $this->request('REPORT', '', $multiget, ['Depth' => '1'], $response));
		$this->assertSame(2, substr_count($response->getBodyAsString(), 'RECURRENCE-ID'));

		$query = '<?xml version="1.0"?><c:calendar-query xmlns:d="DAV:" xmlns:c="urn:ietf:params:xml:ns:caldav">' .
			'<d:prop><d:getetag/></d:prop><c:filter><c:comp-filter name="VCALENDAR"><c:comp-filter name="VEVENT">' .
			'<c:time-range start="20270101T000000Z" end="20280101T000000Z"/></c:comp-filter></c:comp-filter></c:filter></c:calendar-query>';
		$this->assertSame(207, $this->request('REPORT', '', $query, ['Depth' => '1'], $response));
		$this->assertSame(1, substr_count($response->getBodyAsString(), $this->uri()), 'A query must return the URI once');
	}

	public function testListingHasTheEtagOfAllOccurrences(): void
	{
		// the listing only has events of the last 6 months, GET serves all occurrences
		$this->invite('20260106T133000Z', '20260106T133000Z');
		$this->invite('20270504T133000Z', '20270504T133000Z');

		$this->assertSame(['2026-01-06T13:30:00', '2027-05-04T13:30:00'], $this->recurrenceIds($this->get($etag)));
		$this->assertSame(207, $this->request('PROPFIND', '', '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>', ['Depth' => '1'], $response));
		$this->assertStringContainsString(htmlspecialchars($etag), $response->getBodyAsString());
	}

	public function testOccurrencesWithTimeZone(): void
	{
		// like Outlook sends them: a RECURRENCE-ID in a time zone and a VTIMEZONE
		$vtimezone = "BEGIN:VTIMEZONE\r\nTZID:Europe/Berlin\r\n" .
			"BEGIN:STANDARD\r\nDTSTART:16011028T030000\r\nRRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=10\r\nTZOFFSETFROM:+0200\r\nTZOFFSETTO:+0100\r\nEND:STANDARD\r\n" .
			"BEGIN:DAYLIGHT\r\nDTSTART:16010325T020000\r\nRRULE:FREQ=YEARLY;BYDAY=-1SU;BYMONTH=3\r\nTZOFFSETFROM:+0100\r\nTZOFFSETTO:+0200\r\nEND:DAYLIGHT\r\n" .
			"END:VTIMEZONE\r\n";
		$vevent = fn(string $date, string $partStat) => str_replace(
			["RECURRENCE-ID:{$date}T153000", "DTSTART:{$date}T153000"],
			["RECURRENCE-ID;TZID=Europe/Berlin:{$date}T153000", "DTSTART;TZID=Europe/Berlin:{$date}T153000"],
			$this->vevent("{$date}T153000", "{$date}T153000", $partStat)
		);
		$ics = fn(string $partStat) => "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\n" . $vtimezone .
			$vevent('20270406', 'NEEDS-ACTION') . $vevent('20270504', $partStat) . "END:VCALENDAR\r\n";

		$this->assertSame(201, $this->request('PUT', $this->uri(), $ics('NEEDS-ACTION'), ['Content-Type' => 'text/calendar']));
		$this->assertSame(['2027-04-06T15:30:00', '2027-05-04T15:30:00'], array_keys($this->occurrences()));

		$data = VObject\Reader::read($this->get());
		$this->assertCount(1, $data->select('VTIMEZONE'), 'The time zone must be served once');
		$this->assertCount(2, $data->select('VEVENT'));

		// sending it back must change the occurrences and not add new ones
		$this->assertSame(204, $this->request('PUT', $this->uri(), $ics('ACCEPTED'), ['Content-Type' => 'text/calendar']));
		$occurrences = $this->occurrences();
		$this->assertSame(['2027-04-06T15:30:00', '2027-05-04T15:30:00'], array_keys($occurrences));
		$this->assertSame('accepted', $occurrences['2027-05-04T15:30:00']['status']);
		$this->assertCount(2, VObject\Reader::read($this->get())->select('VEVENT'));
	}

	/**
	 * Older versions could save a copy of an occurrence as an event with the same UID and without recurrenceId. The
	 * series must be served, not the copy, and the listing must have the same ETag.
	 */
	public function testCopyWithTheSameUidIsLeftOut(): void
	{
		self::actAs(self::$user->id);
		$save = function (string $title, string $start, ?object $rule) {
			$event = new CalendarEvent();
			$event->calendarId = self::$calendarId;
			$event->uid = $this->uid;
			$event->title = $title;
			$event->timeZone = 'Europe/Berlin';
			$event->start = new \go\core\util\DateTime($start);
			$event->duration = 'PT1H30M';
			if ($rule) {
				$event->setRecurrenceRule($rule);
			}
			$this->assertTrue($event->save(), json_encode($event->getValidationErrors()));
			$event->icsBlob();
			return $event;
		};
		// the copy is older than the time range of the listing and has the lower ID
		$copy = $save('Copy', '2025-07-16 14:00:00', null);
		$series = $save('Series', '2026-06-01 09:00:00', (object) ['frequency' => 'weekly']);
		$this->assertLessThan($series->id, $copy->id);
		go()->getDbConnection()->update('calendar_event', ['modifiedAt' => '2026-01-01 00:00:00'], ['uid' => $this->uid])->execute();

		$vcalendar = VObject\Reader::read($this->get($etag));
		$this->assertCount(1, $vcalendar->select('VEVENT'));
		$this->assertSame('Series', (string) $vcalendar->VEVENT->SUMMARY);
		$this->assertTrue(isset($vcalendar->VEVENT->RRULE));

		$this->assertSame(207, $this->request('PROPFIND', '', '<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:getetag/></d:prop></d:propfind>', ['Depth' => '1'], $response));
		$body = $response->getBodyAsString();
		$this->assertSame(1, substr_count($body, $this->uri()));
		$this->assertStringContainsString(htmlspecialchars($etag), $body, 'The listing must have the same ETag as GET');

		// a change from the client goes to the served series, not to the copy
		$vcalendar->VEVENT->SUMMARY = 'Series changed';
		$this->assertSame(204, $this->request('PUT', $this->uri(), $vcalendar->serialize(), ['Content-Type' => 'text/calendar']));
		$titles = go()->getDbConnection()->select('eventId, title')->from('calendar_event')->where(['uid' => $this->uid])->fetchMode(\PDO::FETCH_KEY_PAIR)->all();
		$this->assertSame('Copy', $titles[$copy->customFieldsModelId()]);
		$this->assertSame('Series changed', $titles[$series->customFieldsModelId()]);
	}

	public function testPutChangesOnlyItsOccurrence(): void
	{
		$this->inviteTwoOccurrences();
		$before = $this->occurrences();
		$this->get($etagBefore);

		// the attendee accepts the second occurrence on their device
		$ics = $this->ics(
			$this->vevent('20270406T133000Z', '20270413T133000Z'),
			$this->vevent('20270504T133000Z', '20270504T133000Z', 'ACCEPTED')
		);
		$this->assertSame(204, $this->request('PUT', $this->uri(), $ics, ['Content-Type' => 'text/calendar']));

		$after = $this->occurrences();
		$this->assertSame(array_keys($before), array_keys($after), 'Every occurrence must keep its own recurrence ID');
		$this->assertSame($before['2027-04-06T13:30:00'], $after['2027-04-06T13:30:00'], 'The other occurrence must not change');
		$this->assertSame($before['2027-05-04T13:30:00']['start'], $after['2027-05-04T13:30:00']['start']);
		$this->assertSame('accepted', $after['2027-05-04T13:30:00']['status']);

		$data = $this->get($etagAfter);
		$this->assertSame(['2027-04-06T13:30:00', '2027-05-04T13:30:00'], $this->recurrenceIds($data), 'Each occurrence must be served once');
		$this->assertNotSame($etagBefore, $etagAfter);
	}

	public function testPutWithOneOccurrenceKeepsTheOthers(): void
	{
		$this->inviteTwoOccurrences();
		$before = $this->occurrences();

		// DAVx5 keeps one occurrence of such a resource and sends only that one back
		$ics = $this->ics($this->vevent('20270504T133000Z', '20270504T133000Z', 'ACCEPTED'));
		$this->assertSame(204, $this->request('PUT', $this->uri(), $ics, ['Content-Type' => 'text/calendar']));

		$after = $this->occurrences();
		$this->assertSame($before['2027-04-06T13:30:00'], $after['2027-04-06T13:30:00']);
		$this->assertSame('accepted', $after['2027-05-04T13:30:00']['status']);
	}

	public function testCreateWithOccurrences(): void
	{
		$ics = $this->ics(
			$this->vevent('20270406T133000Z', '20270413T133000Z', 'ACCEPTED'),
			$this->vevent('20270504T133000Z', '20270504T133000Z', 'ACCEPTED')
		);
		$this->assertSame(201, $this->request('PUT', $this->uri(), $ics, ['Content-Type' => 'text/calendar']));

		$occurrences = $this->occurrences();
		$this->assertSame(['2027-04-06T13:30:00', '2027-05-04T13:30:00'], array_keys($occurrences));
		$this->assertSame(['2027-04-06T13:30:00', '2027-05-04T13:30:00'], $this->recurrenceIds($this->get()));
	}

	public function testDeleteRemovesAllOccurrences(): void
	{
		$this->inviteTwoOccurrences();

		$this->assertSame(204, $this->request('DELETE', $this->uri()));
		$this->assertSame([], $this->occurrences());
	}
}
