<?php
namespace go\modules\community\calendar\model;

use go\core\acl\model\AclOwnerEntity;
use go\core\App;
use go\core\db\Criteria;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\http;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Principal;
use go\core\model\User;
use go\core\orm\CustomFieldsTrait;
use go\core\orm\exception\SaveException;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\PrincipalTrait;
use go\core\orm\Query;
use go\core\orm\Relation;
use go\core\util\Color;
use go\core\validate\ErrorCode;

/**
 * Calendar entity
 *
 */
class Calendar extends AclOwnerEntity {

	use CustomFieldsTrait {
		customFieldsModelId as traitCustomFieldModelId;
	}

	use PrincipalTrait {
		queryMissingPrincipals as protected traitMissingPrincipals;
	}

	/**
	 * Permission level to see the free / busy information of a calendar. Below Acl::LEVEL_READ.
	 */
	const LEVEL_FREEBUSY = 5;

	/* Include In Availability */
	const All = 'all';
	const Attending = 'attending';
	const None = 'none';

	const UserProperties = ['color', 'sortOrder', 'isVisible', 'isSubscribed', 'syncToDevice', 'includeInAvailability', 'useCreatorAlerts'];

	public ?string $id;
	/** @var string The user-visible name of the calendar */
	public string $name;
	/** Free text about the calendar */
	public ?string $description;
	/** @var ?string Any valid CSS color value. The color to be used when displaying events associated with the calendar */
	public ?string $color = null;
	/** @var ?int uint32 Defines the sort order of calendars when presented in the client’s UI, so it is consistent between devices */
	public ?int $sortOrder = 0;
	/** @var bool Has the user indicated they wish to see this Calendar in their client */
	public ?bool $isSubscribed = null;
	/** @var bool Should the calendar’s events be displayed to the user at the moment? */
	public ?bool $isVisible = null; // per user
	/**
	 * @var string (default: all) Should the calendar’s events be used as part of availability calculation?
	 * This MUST be one of:
	 *	- all: all events are considered.
	 *	- attending: events the user is a confirmed or tentative participant of are considered.
	 *	- none: all events are ignored (but may be considered if also in another calendar).
	 */
	public ?string $includeInAvailability = null;

	/** @var ?string default for event. If NULL client will use the Users default timeZone  */
	public ?string $timeZone = null;

	/** Whether the calendar is synchronized to the user's devices, like phones with CalDAV or ActiveSync */
	public ?bool $syncToDevice = false;

	/**
	 * Per user, null when the user didn't choose. {@see getUseCreatorAlerts()}
	 */
	protected ?bool $useCreatorAlerts = null;

	protected ?string $defaultColor = null;


	/**
	 * @var DefaultAlert[]
	 */
	public ?array $defaultAlertsWithTime;

	/**
	 * @var DefaultAlertWT[]
	 */
	public ?array $defaultAlertsWithoutTime;


	/**
	 * Calendar owner id
	 *
	 * Is null for shared calendars and resources. {@see getOwnerId()}
	 * @var int|null
	 */
	protected ?int $ownerId = null;
	public ?string $createdBy;
	/** URL of an external iCalendar feed the calendar is read from. Null for a normal calendar. */
	public ?string $webcalUri = null;
	protected ?string $webcalHash = null;

	/** ID of the resource group when the calendar is a resource, like a meeting room. Null for other calendars. */
	public ?string $groupId;

	/** When set, the calendar is published read only on a public URL with this key */
	public ?string $publishKey;
	protected ?string $highestItemModSeq;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("calendar_calendar")
			->addUserTable('calendar_calendar_user', 'caluser',['id' => 'id'], self::UserProperties)
			->add('defaultAlertsWithTime', Relation::map(DefaultAlert::class)->keys(['id'=>'fk']))
			->add('defaultAlertsWithoutTime', Relation::map(DefaultAlertWT::class)->keys(['id'=>'fk']));
	}

	protected static function textFilterColumns(): array
	{
		return ['name'];
	}

	protected function canCreate(): bool
	{
		return \go\modules\community\calendar\Module::get()->getModel()->getUserRights()->mayChangeCalendars;
	}

	private function generateSecret() {
		$bits = openssl_random_pseudo_bytes(15); // 6bits per char, 120bits = 20 chars
		return strtr(base64_encode($bits), '+/', '-_'); // translate to make url-safe
	}

	public function setPublish($val) {
		$this->publishKey = $val ? $this->generateSecret() : null;
	}

	public function setOwnerId($v) { // nosemgrep: go-ownership-setter - checked in controller\Calendar::canUpdate()
		$this->ownerId = $v;
	}

	/**
	 * The calendar owner is a principal:
	 *
	 * 1. A user if it's a private calendar
	 * 2. "Calendar::$id" if it's a resource
	 * 3. null if it's a shared calendar where any user with permission can be the organizer.
	 *
	 * @return int|string|null
	 */
	public function getOwnerId() {
		return $this->ownerId; //!empty($this->groupId) ? ('Calendar:'.$this->id) : $this->ownerId;
	}


	public static function fetchPersonal($userId) {
		$user = User::findById($userId, ['id','displayName','email', 'calendarPreferences']);
		if(!empty($user)) {
			/** @var Preferences $pref */
			$pref = $user->calendarPreferences;
			if (!empty($pref->personalCalendarId)) {
				return $pref->personalCalendarId;
			}
		}
		// If default preference is empty use the first owned calendar
		$firstId = self::find()->selectSingleValue('calendar_calendar.id')
			->where(['calendar_calendar.ownerId' => $userId])
			->andWhere(['groupId'=>null])
			->orderBy(['sortOrder'=>'ASC'])
			->single();

		if($firstId) {
			return $firstId;
		}

		// create default
		if(!empty($user)) {
			$cal = Calendar::createDefault($user);
			if($cal)
				return $cal->id;
		}
		return null;

	}

	public function getColor() {
		return $this->color ?? $this->defaultColor;
	}

	public function setColor($value) {
		$this->color = $value;
	}

//	protected function getDefaultCreatedBy(): ?int
//	{
//		if(!empty($this->ownerId)) {
//			return $this->ownerId;
//		}
//		return parent::getDefaultCreatedBy();
//	}


	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('isSubscribedFor', function(Criteria $criteria, $value, Query $query) {
				$query->join("calendar_calendar_user", "for", "for.id = calendar_calendar.id and for.userId = :forUserId")->bind(":forUserId", $value);
				$criteria->where('for.isSubscribed', '=', true);
			})
			->add('isSubscribed', function(Criteria $criteria, $value, Query $query) {
			$criteria->where('isSubscribed','=', $value);
				if($value === false) {
					$criteria->orWhere('isSubscribed', 'IS', null);
				}
			})->add('isResource', function(Criteria $criteria, $value, Query $query) {
				$criteria->where('groupId',$value?'IS NOT':'IS', null);
			})->add('ownerId', function(Criteria $criteria, $value, Query $query) {
				$criteria->where('ownerId','=', $value);
			})->add('groupId', function(Criteria $criteria, $value, Query $query) {
				$criteria->where('groupId','=', $value);
			})->add('davaccountId', function(Criteria $criteria, $value, Query $query) {
				//$criteria->where('davc.davaccountId','=', $value);
			});
	}

	/**
	 * @return int highest mod
	 */
	public function highestItemModSeq() {
		return $this->highestItemModSeq;
	}

	static function updateHighestModSeq(\go\core\db\Query|int|array $calendarId) {
		go()->getDbConnection()
			->update(self::getMapping()->getPrimaryTable()->getName(),
				['highestItemModSeq' => CalendarEvent::getGlobalState()],
				['id' => $calendarId]
			)->execute();
	}

	/**
	 *  per-user OR default = true ONLY IF current user is the owner
	 * @return bool
	 */
//	public function getIsSubscribed() {
//		return ($this->isSubscribed === NULL) ? $this->isOwner() :  $this->isSubscribed;
//	}

	public function isOwner() {
		// ownerId is an int, go()->getUserId() a string
		return isset($this->ownerId) && (string) $this->ownerId === go()->getUserId();
	}

	public function isOwned() {
		return !empty($this->ownerId);
	}

	/**
	 * Use the alerts that the creator of an event set on it instead of the default alerts. In a calendar with an owner
	 * these are the alerts of the owner, because the alerts that someone sets when creating an event go to the owner.
	 *
	 * Per user. When the user didn't choose, it's on for a calendar without an owner, like a team calendar, and off for
	 * a personal calendar and a resource.
	 *
	 * @return bool
	 */
	public function getUseCreatorAlerts(): bool {
		return $this->useCreatorAlerts ?? (!$this->isOwned() && empty($this->groupId));
	}

	public function setUseCreatorAlerts(?bool $value): void {
		$this->useCreatorAlerts = $value;
	}

	protected function internalValidate()
	{
		if($this->isNew()) {
			if(isset($this->webcalUri) && !$this->fetchWebcalBlob()) {
				$this->setValidationError('webcalUri', 404, 'Could not download webcal file');
			}
		}
		if($this->isModified('color') && !empty($this->color) && !Color::isHex($this->color)) {
			$this->setValidationError('color', ErrorCode::MALFORMED, 'Color must be a hexadecimal value');
		}
		parent::internalValidate();
	}

	protected function internalSave(): bool
	{
		if(!isset($this->defaultColor) && !isset($this->color)) {
			$this->color = $this->defaultColor = self::randomColor($this->name);
		}
		if($this->isNew()) {
			$this->isSubscribed = true; // auto subscribe the creator.
			$this->syncToDevice = true;
			$this->isVisible = true;
			$this->defaultColor = $this->color;

			if(!empty($this->groupId)) {
				// Make sure resource owner can manage resource calendars.
				// This doesn't handle permissions when the resource calendar admin changes though.
				$adminId = ResourceGroup::find()
					->selectSingleValue('defaultOwnerId')
					->where('id', '=', $this->groupId)
					->single();
				$groupId = Group::findPersonalGroupID($adminId);
				if($groupId) {
					$this->createAcl();
					$this->findAcl()->addGroup($groupId, 35); // Write all
				}
			}

		} else if($this->ownerId === go()->getUserId() && !empty($this->color)) {
			$this->defaultColor = $this->color;
		}
		if(empty($this->color)) {
			$this->color = $this->defaultColor;
		}

		$defaultAlertsModified = [
			0 => $this->isModified('defaultAlertsWithTime'),
			1 => $this->isModified('defaultAlertsWithoutTime')
		];
		$useCreatorAlertsModified = !$this->isNew() && $this->isModified('useCreatorAlerts');
		if(!$this->isNew() && $this->id === go()->getAuthState()->getUser(['calendarPreferences'])->calendarPreferences->personalCalendarId) {
			$this->isSubscribed = true; // do not let users unsubscribe there personal calendar
		}
		if(empty($this->includeInAvailability) && !$this->isPrincipal()) {
			// set sane default
			$this->includeInAvailability = $this->ownerId == go()->getUserId() ? 'all' :
				(empty($this->ownerId) ? 'attending' : 'none');
		}
		$wasNew = $this->isNew();
		$success = parent::internalSave();

		if($success) {
			if($useCreatorAlertsModified) {
				$this->updateEventAlerts();
			} else {
				foreach ($defaultAlertsModified as $showWithoutTime => $modified) {
					if ($modified) {
						$this->updateEventAlerts((bool)$showWithoutTime);
					}
				}
			}
		}

		if($wasNew && !empty($this->webcalBlob)) {
			ICalendarHelper::import([$this->webcalBlob], $this->id, 'ignore');
		}

		return $success;
	}

	static function randomColor(string $seed): string
	{
		srand(crc32($seed));
		$nb = rand(0,8);
		return substr('#E91E63#FF9800#FFEB3B#CDDC39#2ECC71#009BC9#E1BEE7#7E5627#BDBDBD',
			($nb*7)+1,6);
	}

	/**
	 * Schedule the alerts of the current user again for the future events in this calendar that use the default alerts.
	 *
	 * @param bool|null $showWithoutTime true for the full-day events, false for the events with a time, null for both
	 * @throws \Exception
	 */
	private function updateEventAlerts(?bool $showWithoutTime = null): void {
		if(!\go\core\model\Alert::$enabled) {
			return;
		}
		// Users without per-user data for an event use the default alerts.
		$events = CalendarEvent::find()->filter(['inCalendars' => $this->id, 'after' => date('Y-m-d\TH:i:s')])
			->andWhere((new Criteria())->where('useDefaultAlerts', '=', 1)->orWhere('useDefaultAlerts', 'IS', null));
		if(isset($showWithoutTime)) {
			$events->andWhere('showWithoutTime', '=', $showWithoutTime ? 1 : 0);
		}
		foreach($events as $event) {
			$event->rescheduleAlertsFor(go()->getUserId());
			// The VALARMs for CalDAV are generated again on the next request
			$event->resetICalBlobOf(go()->getUserId());
		}
	}

	/**
	 * Users that may only read the free / busy information don't get the public URL or the webcal URL, which give the
	 * details of the events, nor who the calendar is shared with
	 */
	public function toArray(array|null $properties = null): array
	{
		$arr = parent::toArray($properties);
		if($this->getPermissionLevel() < Acl::LEVEL_READ) {
			foreach(['publishKey', 'webcalUri', 'acl'] as $prop) {
				if(array_key_exists($prop, $arr)) {
					$arr[$prop] = null;
				}
			}
		}
		return $arr;
	}

	public function getMyRights() {
		$lvl = $this->getPermissionLevel();
		return [
			'mayReadFreeBusy' => $lvl >= 5,
			'mayReadItems' => $lvl >= 10,
			'mayUpdatePrivate' => $lvl >= 20, // per-user properties only
			'mayRSVP' => $lvl >= 25 && !$this->webcalUri, // only own principal status
			'mayWriteOwn' => $lvl >= 30 && !$this->webcalUri, // write only owned events
			'mayWriteAll' => $lvl >= 35 && !$this->webcalUri,
			'mayAdmin' => $lvl >= 50,
			'mayDelete' => $lvl >= 35 && $this->isOwner() && !$this->webcalUri, // calendar itself
		];
	}

	protected function principalAttrs(): array {
		// isPrinicpal() dictates an owner exists
		$resourceGroupOwner = Principal::find(['name','email'])
			->join('calendar_resource_group', 'rg', 'rg.defaultOwnerId = principal.id')
			->where('rg.id', '=', $this->groupId)->single();
		return [
			'name'=>$this->name,
			'description' => $this->description ?? $resourceGroupOwner->name ?? '',
			'timeZone' => $this->timeZone,
			'email' => $resourceGroupOwner->email
		];
	}

	private $webcalBlob;

	private function fetchWebcalBlob() {
		if(!$this->webcalUri) {
			return false;
		}
		$httpClient = new http\Client();
		$httpClient->globalRangeOnly = true;

		$tmpFile = File::tempFile('ics');
		$httpClient->download($this->webcalUri, $tmpFile);

		if ($tmpFile->isFile()) {
			$blob = Blob::fromTmp($tmpFile);
			if ($blob->save()) {
				$this->webcalBlob = $blob->id;
				return true;
			}
		}
		return false;
	}

	private function webcalFingerprint($path){

		$events = [];
		foreach(ICalendarHelper::veventSplitter($path) as $uid => $block) {

			preg_match('/RECURRENCE-ID[^:]*:(.+)/', $block, $rid);
			preg_match('/LAST-MODIFIED:(.+)/', $block, $lm);
			preg_match('/DTSTART[^:]*:(.+)/', $block, $dtstart);
			preg_match('/DTEND[^:]*:(.+)/', $block, $dtend);
			preg_match('/SUMMARY:(.+)/', $block, $summary);
			preg_match('/SEQUENCE:(.+)/', $block, $seq);

			$key = trim($uid);
			if (!empty($rid[1])) {
				$key .= '|' . trim($rid[1]);
			}

			$events[$key] =
				($dtstart[1] ?? '') . '|' .
				($dtend[1] ?? '') . '|' .
				($summary[1] ?? ''). '|'.
				($seq[1] ?? '').'|'.
				($lm[1] ?? '');
		}

		ksort($events);

		return hash('sha1', implode("\n", $events));
	}

	public function importWebcal() {

		if(!$this->webcalUri) {
			return false;
		}
		if(empty($this->webcalBlob)) {
			if(!$this->fetchWebcalBlob()){
				return false;
			}
		}
		$path = Blob::buildPath($this->webcalBlob);
		if(!file_exists($path)) {
			go()->log("File not found: ".$path);
			return false;
		}

		$hash = $this->webcalFingerprint($path);
		if(($hash === $this->webcalHash)) {
			go()->log("Webcal not imported, no changes.");
			return false;
		}
		$this->webcalHash = $hash;
		// truncate
		CalendarEvent::delete((new Query)->where(['calendarId'=>$this->id]));
		// then insert
		$response =  ICalendarHelper::import([$this->webcalBlob], $this->id, 'ignore');
		$this->save();
		return $response;
	}

	protected function isPrincipal() : bool
	{
		if(!isset($this->groupId)) {
			return false;
		}

		$group = ResourceGroup::findById($this->groupId);
		return !empty($group->defaultOwnerId);
	}

	protected static function queryMissingPrincipals(int $offset = 0): Query {
		return self::traitMissingPrincipals($offset)->andWhere('groupId', 'IS NOT', NULL);
	}

	private bool $forcePrincipalUpdate = false;

	/**
	 * Rebuild the principal from the current resource group. Needed when the group's admin
	 * (defaultOwnerId) changes as the principal's email and description are derived from it.
	 */
	public function refreshPrincipal(): void
	{
		$this->forcePrincipalUpdate = true;
		try {
			$this->savePrincipal();
		} finally {
			$this->forcePrincipalUpdate = false;
		}
	}

	protected function isPrincipalModified() : bool
	{
		if($this->forcePrincipalUpdate) {
			return true;
		}
		return $this->isModified(['name', 'description', 'timeZone', 'ownerId','groupId']);
	}

	protected function principalType(): string {
		return Principal::Resource;
	}

	public static function createDefault(User $user) : Calendar {

		$calendar = Calendar::findFor($user->id)
			->where(['ownerId' => $user->id])
//			->filter(['permissionLevel' => Acl::LEVEL_MANAGE]) // can't be used when not logged in
			->single();

		if (empty($calendar)) {
			$calendar = Calendar::createFor($user->id);
			$calendar->forUserId();
			$calendar->createdBy = $user->id;
			$calendar->setValues([
				'name' => $user->displayName,
				'ownerId' => $user->id,
				'color' => Calendar::randomColor($user->displayName),
				'isSubscribed' => true,
				'syncToDevice' => true,
				'includeInAvailability' => 'all'
			]);
		} else {
			$calendar->isSubscribed = true;
		}

		if(!$calendar->save()) {
			throw new SaveException($calendar);
		}

		$user->calendarPreferences->personalCalendarId = $calendar->id;
		$user->calendarPreferences->defaultCalendarId = $calendar->id;

		if(!$user->save()) {
			throw new SaveException($user);
		}

		return $calendar;
	}

	/**
	 * Deletes the search records and links of the events in the calendar. The events themselves go with the database
	 * cascade, not with CalendarEvent::delete(): that is for a user who deletes an event, and removes it from the
	 * calendars of the participants too, or declines it.
	 */
	protected static function internalDelete(Query $query): bool
	{
		$events = (new Query())
			->select('cce.id')
			->from('calendar_calendar_event', 'cce')
			->where('cce.calendarId', 'IN', $query);

		if (!CalendarEvent::deleteSearchAndLinks($events)) {
			return false;
		}

		return parent::internalDelete($query);
	}
}
