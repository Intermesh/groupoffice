<?php

namespace go\modules\community\calendar\model;

use Exception;
use go\core\ErrorHandler;
use go\core\exception\JsonPointerException;
use go\core\http\PostResponseProcessor;
use go\core\mail\Address;
use go\core\mail\Attachment;
use go\core\db\Criteria;
use go\core\db\Expression;
use go\core\model\User;
use go\core\orm\exception\SaveException;
use go\core\util\DateTime;
use GO\Email\Model\ImapMessage;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VEvent;

/**
 * Handles imip scheduling
 */
class Scheduler {

	const EssentialScheduleProps = ['start', 'duration', 'location', 'title', 'description', 'showWithoutTime', 'recurrenceRule'];

	/**
	 * Send all the needed imip schedule messages
	 *
	 * @param CalendarEvent $event
	 * @param bool $willDelete
	 * @throws JsonPointerException
	 * @throws \PHPMailer\PHPMailer\Exception
	 * @parma bool $delete if the event is about to be deleted
	 */
	static public function handle(CalendarEvent $event, bool $willDelete = false): void
	{

		$current = $event->calendarParticipant();
		if(!empty($current) && ($willDelete || $event->isModified('participants') || $event->isModified(self::EssentialScheduleProps))) {
			if ($current->isOwner()) {
				$newOnly = !$willDelete && $event->isModified('participants') && !$event->isModified(self::EssentialScheduleProps);
				$method = $willDelete ? 'CANCEL' : 'REQUEST';
				self::organizeImip($event, $current, $method, $newOnly);

				if(!$willDelete && $event->isModified('participants')) {
					$removed = $event->removedParticipants();
					if(!empty($removed)) {
						self::organizeImip($event, $current, 'CANCEL', false, $removed);
					}
				}
			} else if (!empty($event->replyTo) && ($willDelete || $current->isModified('participationStatus'))) {

				if($willDelete) {
					// Deleting the event from your own (or resource) calendar declines it
					$current->participationStatus  = Participant::Declined;
				}
				self::replyImip($event, $current);
			}
		}

		foreach ($event->overrides(true) as $exception) {
			self::handle($exception, $willDelete || $exception->excluded);
		}

	}

	/**
	 * Sends a status reply to the organizer
	 *
	 * @param CalendarEvent $event
	 * @param $participant
	 * @throws \PHPMailer\PHPMailer\Exception
	 */
	public static function replyImip(CalendarEvent $event, $participant): void
	{

		$organizer = $event->organizer();
		if(!empty($participant->language)) {
			$old = go()->getLanguage()->setLanguage($participant->language);
		}


		// needed so organizer can find last response
		$event->modifiedAt = new DateTime();
		$ics = ICalendarHelper::toInvite('REPLY', $event);

		// filter our other participants
		foreach($ics->vevent as $vevent) {
			if(isset($vevent->attendee)) {
				foreach($vevent->attendee as $a) {
					// The same email can be used by an individual and a resource, so match on the type too
					if('mailto:'.strtolower($participant->email) !== (string) $a || self::attendeeKind($a) !== $participant->kind) {
						$vevent->remove($a);
					}
				}
			}
		}

		$subject = go()->t('Reply').': '.$event->title;
		$lang = go()->t('replyImipBody', 'community', 'calendar');

		$body = strtr($lang[$participant->participationStatus], [
			'{name}' => $participant->name??'',
			'{title}' => $event->title,
			'{date}' => implode(' ',$event->humanReadableDate()),
		]);

		$icsStr = $ics->serialize();

		$mailer = go()->getMailer($participant->email, $participant->name);
		$mailer->compose()
			->setSubject($subject)
			->setTo(new Address($event->replyTo, !empty($organizer) ? $organizer->name : null))
			->attach(Attachment::fromString($icsStr,'reply.ics', 'text/calendar;method=REPLY;charset=utf-8',Attachment::ENCODING_8BIT))
			->setBody(nl2br($body), 'text/html')
			->setAlternateBody($body)
			->setIcalendar($icsStr)
			->send();

		if(isset($old)) {
			go()->getLanguage()->setLanguage($old);
			unset($old);
		}

	}

	/**
	 * The "REQUEST" method in a "VEVENT" component provides the following
	 * scheduling functions:
	 *
	 * o  Invite "Attendees" to an event.
	 * o  Reschedule an existing event.
	 * o  Response to a "REFRESH" request.
	 * o  Update the details of an existing event, without rescheduling it.
	 * o  Update the status of "Attendees" of an existing event, without rescheduling it.
	 * o  Reconfirm an existing event, without rescheduling it.
	 * o  Forward a "VEVENT" to another uninvited CU.
	 * o  For an existing "VEVENT" calendar component, delegate the role of "Attendee" to another CU.
	 * o  For an existing "VEVENT" calendar component, change the role of "Organizer" to another CU.
	 *
	 * @param $event CalendarEvent an instance that needs scheduling
	 * @param $method string 'REQUEST' or 'CANCEL' depending on what is happing to the event
	 * @param $newOnly boolean Only send if participant was added
	 * @param Participant[]|null $participants Only send to (and list in the ics) these participants instead of all
	 * @return boolean
	 */
	private static function organizeImip(CalendarEvent $event, $organizer, $method, $newOnly = false, ?array $participants = null): bool
	{
		$success=true;

		// allow lots of time for sending invites
		go()->getEnvironment()->setMaxExecutionTime(300);

		// This does not only build the ics file but also changes event to an occurence if an occurence was modified. A
		// participant could have been added as well.
		// toInvite() replaces $event by a patched copy of the modified occurrence for the mail body. That copy has no id
		// and its participants are never saved, so everything that is persisted must use the original event.
		$origin = $event;
		$ics = ICalendarHelper::toInvite($method,$event);

		if($participants !== null) {
			// Only addressed participants may be listed (RFC 5546 3.2.5), e.g. the removed ones in a CANCEL
			foreach($ics->vevent as $vevent) {
				$vevent->remove('ATTENDEE');
				foreach($participants as $participant) {
					$vevent->add(...ICalendarHelper::toAttendee($participant));
				}
			}
		}

		$mailer = go()->getMailer($organizer->email, $organizer->name);

		foreach($participants ?? $origin->participants as $participant) {
			/** @var $participant Participant */
			if(($newOnly && !$participant->isNew()) || $participant->isOwner())
				continue;

			if(!empty($participant->language)) {
				$old = go()->getLanguage()->setLanguage($participant->language);
			}

			$subject = go()->t($method=='REQUEST' ? ($participant->kind == 'resource' ? 'Resource request' : 'Invitation') : 'Cancellation', 'community', 'calendar');
			// A new participant can already have accepted, like an auto-accepted resource. That is no update.
			if($method==='REQUEST' && !$participant->isNew() && $participant->participationStatus !== Participant::NeedsAction) {
				$subject .= ' ('.go()->t('updated', 'community', 'calendar').')';
			}

			// An occurrence is a copy that is not saved, so it keeps the secret of the saved participant.
			if($method === 'REQUEST' && !$origin->isInstance()) {
				$participant->expectReply(true);
			}

			try {
				$msg = $mailer->compose();

				if($participant->kind !== 'resource') {
					$msg->attach(Attachment::fromString($ics->serialize(),
						'invite.ics',
						'text/calendar;method=' . $method . ';charset=utf-8', Attachment::ENCODING_8BIT)
					);
				}

				$participant->scheduleStatus = "1.0";

				// Message will be sent after closing client connection to avoid timeouts.
				$msg->setSubject($subject . ': ' . $event->title)
						->setTo(new Address($participant->email, $participant->name))
						->setBody(self::mailBody($event, $method, $participant, $subject), 'text/html')
						->sendAfterResponse(
							function($message) use ($participant, $event) {

								go()->getDbConnection()
									->update("calendar_participant",
										['scheduleStatus' => '1.1;Successfully sent'],
										$participant->primaryKeyValues()
									)
									->execute();
							},
							function($message, $exception) use ($participant,$event) {

								go()->getDbConnection()
									->update("calendar_participant",
										['scheduleStatus' => "3.7;".$exception->getMessage()],
										$participant->primaryKeyValues()
									)
									->execute();
								ErrorHandler::logException($exception);
							}
						);
			} catch(\Exception $e) {
				go()->log($e->getMessage());
				$success = false;
			}
			if(isset($old)) {
				go()->getLanguage()->setLanguage($old);
				unset($old);
			}
		}

		// register a change because the participants have been updated
		// An occurrence is a copy without an id. The saved event registers the change.
		if($origin->id()) {
			PostResponseProcessor::get()->addTask(function() use ($origin) {
				CalendarEvent::entityType()->change($origin);
			});
		}

		return $success;
	}

	private static function mailBody($event, $method, Participant $participant, $title) {
		if(!$event) {
			return false;
		}
		ob_start();
		$url = '';
		// Marks the current answer, like an auto-accepted resource, as on the invitation page (Module::pageInvite())
		$status = [$participant->participationStatus => 'active'];
		if($method ==='REQUEST') {
			$url = go()->getAuthState()->getPageUrl().'/community/calendar/invite/'.$event->uid.'/'.$participant->scheduleSecret();
		}
		include __DIR__.'/../views/imip.php';
		return ob_get_clean();
	}


	/**
	 * Process the invitation, cancellation or reply of a message of the old e-mail module, see {@see handleItip()}
	 *
	 * The message is processed for the owner of its account.
	 *
	 * @param ImapMessage $imapMessage
	 * @param null $ifMethod
	 * @return array{method: string, feedback?: string, event?: CalendarEvent, scheduleId?: string, status?: string, alreadyProcessed?: bool, recurrenceId?: ?string}|false
	 * @throws SaveException
	 * @throws JsonPointerException
	 * @throws \go\core\http\Exception
	 */
	static function handleIMIP(ImapMessage $imapMessage, $ifMethod=null): bool|array
	{
		// old framework sets user timezone :(
		date_default_timezone_set("UTC");

		$vcalendar = $imapMessage->getInvitationVcalendar();
		if(!$vcalendar) {
			return false;
		}
		$from = $imapMessage->from->getAddress();
		return self::handleItip($vcalendar, $imapMessage->account->user_id, (object)[
			'email' => $from['email'],
			'name' => $from['personal']
		], $ifMethod);
	}

	/**
	 * Process the invitation, cancellation or reply (iTIP) that a user received by e-mail
	 *
	 * When the user is one of the attendees of an invitation or cancellation, or the organizer of the event of a reply,
	 * the event in the user's calendar is added or updated, see {@see processMessage()}. Otherwise the event is only
	 * parsed, with feedback why it wasn't processed.
	 *
	 * @param VCalendar $vcalendar The VCALENDAR of the message
	 * @param int $userId The user who received it
	 * @param object{email: string, name: ?string} $sender The sender of the message
	 * @param string|null $ifMethod Only process it with this method, eg. "REPLY"
	 * @return array{method: string, feedback?: string, event?: CalendarEvent, scheduleId?: string, status?: string, alreadyProcessed?: bool, recurrenceId?: ?string}|false False
	 *   when it has no event or another method than $ifMethod
	 * @throws SaveException
	 * @throws JsonPointerException
	 * @throws \go\core\http\Exception
	 */
	public static function handleItip(VCalendar $vcalendar, int $userId, object $sender, ?string $ifMethod = null): bool|array
	{
		if(!isset($vcalendar->VEVENT[0])) {
			return false;
		}
		$method = $vcalendar->method ? $vcalendar->method->getValue() : "NONE";
		if($ifMethod !== null && $ifMethod != $method) {
			return false;
		}
		$vevent = $vcalendar->VEVENT[0];

		$alreadyProcessed = false;
		$accountEmail = false;
		if($method ==='REPLY') {
			$uid =(string) $vevent->UID;
			// Find event data's replyTo by UID, we don't trust the organizer in the VEVENT
			$replyTo = go()->getDbConnection()->selectSingleValue('replyTo')->from('calendar_event')->where('uid', '=', $uid)->single();

			go()->debug("Reply to:  ".$replyTo);
			if($replyTo) {
				$userIds = User::findIdsByEmail($replyTo);

				go()->debug(implode(', ', $userIds) . ' == '. $userId);

				if (in_array($userId, $userIds)) {
					$accountEmail = $replyTo;
				}
			}
		} else {
			if (isset($vevent->attendee)) {
				foreach ($vevent->attendee as $vattendee) {
					// todo, it could bne te that more than 1 user has this email...
					$attendeeEmail = str_replace('mailto:', '', strtolower((string)$vattendee));
					$userIds = User::findIdsByEmail($attendeeEmail);

					go()->debug("Find user for " . $attendeeEmail ." : " . implode(', ', $userIds) . ' == '. $userId);

					if (in_array($userId, $userIds)) {
						$accountEmail = $attendeeEmail;
					}
				}
			}
		}

		if (!$accountEmail || $method === 'NONE') {
			return [
				'method' => $method,
				'feedback' => $accountEmail ? "" : ($method ==='REPLY' ? go()->t('Event not found', 'community', 'calendar') : go()->t('You are not invited to this event', 'community', 'calendar')),
				'event' => ICalendarHelper::parseVObject($vcalendar, new CalendarEvent())
			];
		} else {
			try {
				$event = Scheduler::processMessage($vcalendar, $userId, $sender, $alreadyProcessed);
			}catch(Exception $e) {
				ErrorHandler::logException($e, "Failed to process invitation");
				return ['method' => $method,
					'feedback' => $e->getMessage()];
			}
		}

		$itip = [
			'alreadyProcessed' => $alreadyProcessed,
			'method' => $method,
			'scheduleId' => $accountEmail,
			'event' => $event,
			'recurrenceId' => empty($vevent->{"RECURRENCE-ID"}) ? null : $vevent->{'RECURRENCE-ID'}->getDateTime()->format('Y-m-d\TH:i:s')
		];
		if($method === 'REPLY' && isset($event)) {

			if (!empty($itip['recurrenceId'])) {
				$event = $event->patchedInstance($itip['recurrenceId']);
			}

			$p = $event->participantByScheduleId($sender->email);
			if ($p) {
				$lang = go()->t('replyImipBody', 'community', 'calendar');
				$itip['status'] = $p->participationStatus;
				$itip['feedback'] = strtr($lang[$p->participationStatus], [
					'{name}' => $p->name ?? '',
					'{title}' => $event->title,
					'{date}' => implode(' ', $event->humanReadableDate()),
				]);
			}

		}
		return $itip;
	}

	/**
	 * The event of an invitation (method REQUEST) that a user received by e-mail, from the user's calendars
	 *
	 * Like {@see handleIMIP()} the event is put in the user's calendar when it isn't there yet, or updated when the
	 * invitation is newer. For a client that has the message only, like a phone that responds to the invitation in its
	 * inbox.
	 *
	 * @param object{email: string, name: ?string} $sender
	 * @return CalendarEvent|null Null when it isn't an invitation or the user isn't one of its attendees
	 * @throws SaveException
	 */
	public static function eventOfInvitation(VCalendar $vcalendar, int $userId, object $sender): ?CalendarEvent
	{
		if(!isset($vcalendar->method) || strtoupper($vcalendar->method->getValue()) !== 'REQUEST' || !isset($vcalendar->VEVENT[0])) {
			return null;
		}
		$aliases = User::findEmailAliases($userId);
		$invited = false;
		foreach($vcalendar->VEVENT[0]->attendee ?? [] as $vattendee) {
			if(in_array(strtolower(str_ireplace('mailto:', '', (string) $vattendee)), $aliases, true)) {
				$invited = true;
				break;
			}
		}
		if(!$invited) {
			return null;
		}
		$alreadyProcessed = false;
		return self::processMessage($vcalendar, $userId, $sender, $alreadyProcessed);
	}

	/**
	 * Will save the event to the calendar and return the calendar event.
	 *
	 * If it's a series it will return the occurrence where this message is about
	 *
	 * @param VCalendar $vcalendar
	 * @param int $userId
	 * @param object $sender
	 * @param bool $alreadyProcessed
	 * @return CalendarEvent|null
	 * @throws SaveException
	 */
	private static function processMessage(VCalendar $vcalendar, int $userId, object $sender, bool &$alreadyProcessed) : ?CalendarEvent{

		if(!isset($vcalendar->method)) {
			return null;
		}

		$parts = self::splitByUid($vcalendar);
		if(count($parts) > 1) {
			// Return the event of the first UID, the one handleIMIP() shows. Processed when all were processed.
			$first = null;
			$allProcessed = true;
			foreach($parts as $part) {
				$processed = false;
				$event = self::processMessage($part, $userId, $sender, $processed);
				$first ??= $event;
				$allProcessed = $allProcessed && $processed;
			}
			$alreadyProcessed = $allProcessed;
			return $first;
		}

		$method = $vcalendar->method->getValue();
		// A CANCEL for an event that's not in the user's calendar (anymore) must not pull in and cancel someone else's copy
		$event = self::eventByVEvent($vcalendar, $userId, $method === 'REQUEST');

		if(!$event || ($event->isNew() && $method !== 'REQUEST'))
			return null;
		switch($method){
			case 'REQUEST': return self::processRequest($vcalendar,$event, $alreadyProcessed);
			case 'CANCEL': return self::processCancel($vcalendar,$event, $alreadyProcessed);
			case 'REPLY': return self::processReply($vcalendar,$event, $sender, $alreadyProcessed);
		}
		go()->debug("invalid method " . $method);
		return null;
	}

	private static function eventByVEvent($vcalendar, $userId, bool $addIfMissing = true) {
		$vevent = $vcalendar->VEVENT[0];
		$uid = (string)$vevent->uid;
		$recurId = !empty($vevent->{'RECURRENCE-ID'}) ? $vevent->{'RECURRENCE-ID'}->getDateTime()->format('Y-m-d\TH:i:s') : null;

		// Invitations go into this calendar. The user doesn't have to own it, see Preferences::$personalCalendarId.
		// Read the preference here: Calendar::fetchPersonal() creates a calendar when there is none.
		$user = User::findById($userId, ['id', 'calendarPreferences']);
		$preferredCalendarId = $user?->calendarPreferences->personalCalendarId ?? null;

		$existingEvent = self::findInCalendarsOf($uid, null, $userId, $preferredCalendarId);

		// if the current user doesn't have the main event of a recurrence we might have it saved for a single recurrence ID
		if(!$existingEvent && $recurId !== null) {
			$existingEvent = self::findInCalendarsOf($uid, $recurId, $userId, $preferredCalendarId);
		}

		if($existingEvent) {
			go()->debug("Found event ID" . $existingEvent->id);
			return $existingEvent;
		}

		go()->debug("NOT Found");
		if(!$addIfMissing) {
			return null;
		}

		$calendarId = Calendar::fetchPersonal($userId);
		if(!$calendarId) {
			throw new Exception("No personal calendar yet");
		}

		// still not found. See if an event with the same UID exists in someone else its calendar and add it to ours
		$eventId = self::eventIdByUid($uid, null);
		if(!$eventId && $recurId !== null) {
			// this happens when multiple users are invites to the same instance of a recurrence (but not too the series)
			// we are then reusing the single instance eventdata for multiple calendars.
			$eventId = self::eventIdByUid($uid, $recurId);
		}

		if($eventId) {
			// add it to the current receivers personal calendar
			go()->getDbConnection()->insertIgnore('calendar_calendar_event', [
				['calendarId'=>$calendarId, 'eventId'=>$eventId, 'uri' => CalendarEvent::defaultUri($uid)]
			])->execute();
			// Not lastInsertId(): when the row exists, the insert is ignored and that returns the ID of an earlier insert
			$event = CalendarEvent::find()->where(['cce.calendarId' => $calendarId, 'cce.eventId' => $eventId])->single();
			if($event) {
				return $event;
			}
		}

		$event = new CalendarEvent();
		$event->calendarId = $calendarId;
		$event->isOrigin = false;
		$event->replyTo = str_replace('mailto:', '', strtolower((string)$vcalendar->VEVENT[0]->{'ORGANIZER'}));

		return $event;
	}

	/**
	 * Find the event of the user with this UID in the calendars they own and in the calendar their invitations go into.
	 *
	 * Older versions could save copies with the same UID. The series comes first, then the oldest, like
	 * CalDAVBackend::oneMainEvent(), so an update of the organizer changes the event that CalDAV clients get.
	 *
	 * @param string $uid
	 * @param string|null $recurrenceId
	 * @param int $userId
	 * @param int|string|null $personalCalendarId
	 * @return CalendarEvent|null
	 */
	private static function findInCalendarsOf(string $uid, ?string $recurrenceId, int $userId, int|string|null $personalCalendarId): ?CalendarEvent
	{
		$calendars = (new Criteria())->where('cal.ownerId', '=', $userId);
		if($personalCalendarId) {
			$calendars->orWhere('cce.calendarId', '=', $personalCalendarId);
		}
		return CalendarEvent::findFor($userId)
			->where('eventdata.uid', '=', $uid)
			->andWhere('recurrenceId', '=', $recurrenceId)
			->andWhere($calendars)
			->orderBy([new Expression('eventdata.recurrenceRule IS NULL'), 'cce.id' => 'ASC'])
			->single();
	}

	/**
	 * The event with this UID in any calendar. The series comes first, then the oldest, see findInCalendarsOf().
	 *
	 * @param string $uid
	 * @param string|null $recurrenceId
	 * @return int|null
	 */
	private static function eventIdByUid(string $uid, ?string $recurrenceId): ?int
	{
		$eventId = go()->getDbConnection()->selectSingleValue('eventId')
			->from('calendar_event')
			->where(['uid' => $uid, 'recurrenceId' => $recurrenceId])
			->orderBy([new Expression('recurrenceRule IS NULL'), 'eventId' => 'ASC'])
			->single();
		return $eventId ? (int) $eventId : null;
	}

	/**
	 * An iTIP message has one UID (RFC 5546 section 1.4), but some senders put several events in one message, like
	 * Zoom Events with an event per conference day. Split it into one VCALENDAR per UID, so each is processed as its
	 * own invitation.
	 *
	 * @return VCalendar[]
	 */
	private static function splitByUid(VCalendar $vcalendar): array
	{
		$uids = [];
		foreach($vcalendar->select('VEVENT') as $vevent) {
			$uids[(string)$vevent->UID] = true;
		}
		if(count($uids) < 2) {
			return [$vcalendar];
		}

		$parts = [];
		foreach(array_keys($uids) as $uid) {
			$part = clone $vcalendar;
			foreach($part->select('VEVENT') as $vevent) {
				if((string)$vevent->UID !== (string)$uid) {
					$part->remove($vevent);
				}
			}
			$parts[] = $part;
		}
		return $parts;
	}

	private static function processRequest(VCalendar $vcalendar, ?CalendarEvent $event, bool &$alreadyProcessed) {
		if(!static::requestIsProcessed($vcalendar, $event)) {
			$event = ICalendarHelper::parseVObject($vcalendar, $event);
			if (!$event->save()) {
				throw new SaveException($event);
			}
		} else {
			$alreadyProcessed = true;
		}
		return $event;
	}

	/**
	 * // If the event already exists then We already processed the request. But it could be a REQUEST with an update
	 * // for a series' instance with a recurrence-id
	 *
	 * @param VCalendar $vcalendar
	 * @param CalendarEvent|null $event
	 * @return bool
	 */
	private static function requestIsProcessed(VCalendar $vcalendar, ?CalendarEvent $event) : bool {
		if($event->isNew() || $event->sequence < (isset($vcalendar->VEVENT[0]->SEQUENCE) ? (int)$vcalendar->VEVENT[0]->SEQUENCE->getValue() : 0)) {
			return false;
		}
		return true;
	}

	private static function processCancel(VCalendar $vcalendar, CalendarEvent $existingEvent, bool &$alreadyProcessed) : CalendarEvent {

		if($existingEvent->isOrigin) {
			// This is the organizer's own event shared with a local participant that was removed. Cancelling it
			// would cancel the event for everyone.
			$alreadyProcessed = true;
			return $existingEvent;
		}

		if ($existingEvent->isRecurring()) {
			foreach($vcalendar->VEVENT as $vevent) {
				if(!empty($vevent->{'RECURRENCE-ID'})) {

					self::fixRecurrenceId($existingEvent, $vevent);

					$recurId = $vevent->{'RECURRENCE-ID'}->getDateTime()->format('Y-m-d\TH:i:s');

					if(!isset($existingEvent->recurrenceOverrides[$recurId])) {
						$existingEvent->recurrenceOverrides[$recurId] = (new RecurrenceOverride($existingEvent));
					}
					$existingEvent->recurrenceOverrides[$recurId]->patchProps((object)['excluded' => true]);
				} else {
					$existingEvent->status = CalendarEvent::Cancelled;
				}
			}
		} else {
			$existingEvent->status = CalendarEvent::Cancelled;
		}
		if(isset($vcalendar->SEQUENCE)) {
			$existingEvent->sequence = (int) $vcalendar->SEQUENCE;
		}

		if(!$existingEvent->isModified())
		{
			$alreadyProcessed = true;
			return $existingEvent;
		}
		if(!$existingEvent->save()) {
			throw new SaveException($existingEvent);
		}
		return $existingEvent;
	}

	/**
	 * The message is a reply. This is for example an attendee telling an organizer he accepted the invite, or declined it.
	 */
	private static function processReply(VCalendar $vcalendar, CalendarEvent $existingEvent, $sender, bool &$alreadyProcessed) : CalendarEvent {

		foreach($vcalendar->VEVENT as $vevent) {
			if(!isset($vevent->ATTENDEE)) {
				continue;
			}
			$replyStamp = $vevent->DTSTAMP->getDateTime();

			foreach($vevent->ATTENDEE as $attendee) {
				if(!isset($attendee['PARTSTAT'])) {
					continue;
				}
				$status = strtolower($attendee['PARTSTAT']->getValue());
				$kind = self::attendeeKind($attendee);

				// MAKE PATCH
				if(isset($vevent->{'RECURRENCE-ID'})) {// occurrence

					Scheduler::fixRecurrenceId($existingEvent, $vevent);
					$recurId = $vevent->{'RECURRENCE-ID'}->getDateTime()->format('Y-m-d\TH:i:s');

					$alreadyProcessed = !self::updateRecurrenceStatus($existingEvent, $recurId, $sender->email, $status, $replyStamp, $kind);
					if($alreadyProcessed) {
						return $existingEvent;
					}

				} else {
					// APPLY EVENT
					$p = $existingEvent->participantByScheduleId($sender->email, $kind);
					if (!$p) continue; // no party crashers
					if (empty($p->scheduleUpdated) || $p->scheduleUpdated < $replyStamp) {
						$p->participationStatus = $status;
						$p->scheduleUpdated = new DateTime($replyStamp->format("Y-m-d H:i:s"), $replyStamp->getTimezone());
					} else {
						$alreadyProcessed = true;
						return $existingEvent;
					}
				}
			}
		}

		if(!$existingEvent->save()) {
			throw new SaveException($existingEvent);
		}
		return $existingEvent;
	}


	/**
	 * The participant kind of an ATTENDEE property (CUTYPE)
	 */
	private static function attendeeKind($attendee): string {
		$k = isset($attendee['CUTYPE']) ? strtolower((string) $attendee['CUTYPE']) : 'individual';
		return $k == 'room' ? 'location' : $k;
	}

	public static function fixRecurrenceId(CalendarEvent $existingEvent, VEvent $vevent) {


		$recurId = $vevent->{'RECURRENCE-ID'}->getValue();

		// Microsoft Exchange Server 2010 sends a string with zero time: 20251125T000000. Attempt to fix that.
		if(!str_ends_with($recurId, "T000000")) {
			return;
		}

		// put original time in recurrence ID
		$recurId = substr($recurId, 0, -6) . $existingEvent->start()->format("His");
		$vevent->{'RECURRENCE-ID'}->setValue($recurId);

		//this code is too heavy and killed servers:

//		if(isset($existingEvent->recurrenceOverrides[$recurId])) {
//			// already present so assume it's valid
//			return $recurId;
//		}
//
//		if(RecurrenceRule::validateRecurrenceId($existingEvent, $recurId)) {
//			return $recurId;
//		}
//		$origRecurId = $recurId;
//
//		// Microsoft Exchange Server 2010 sends a string with zero time: 20251125T000000. Attempt to fix that.
//		$recurId = RecurrenceRule::fixRecurrenceId($existingEvent, $recurId);
//		if(!RecurrenceRule::validateRecurrenceId($existingEvent, $recurId)) {
//			throw new Exception("Invalid recurrence ID given $origRecurId");
//		}

//		return $recurId;
	}


	/**
	 * Update participant status in a recurring series instance
	 *
	 * @param CalendarEvent $existingEvent
	 * @param string $recurId
	 * @param string $email
	 * @param string $status
	 * @param \DateTimeInterface $replyStamp
	 * @return bool True if a modification was made. False if already up to date.
	 * @throws JsonPointerException
	 */
	public static function updateRecurrenceStatus(CalendarEvent $existingEvent, string $recurId, string $email, string $status, \DateTimeInterface $replyStamp, ?string $kind = null): bool
	{

		if(!isset($existingEvent->recurrenceOverrides[$recurId])) {
			$existingEvent->recurrenceOverrides[$recurId] = new RecurrenceOverride($existingEvent);
			$exEvent = $existingEvent->patchedInstance($recurId);
		} else {
			$exEvent = $existingEvent->patchedInstance($recurId);
		}

		$hasModification = false;
		if( isset($exEvent->participants)) {
			$modifiedParticipants = $exEvent->participants;
			$modified = false;
			foreach ($modifiedParticipants as &$p) {
				if ($p->email != $email || ($kind !== null && $p->kind !== $kind)) {
					continue;
				}
				if (empty($p->scheduleUpdated) || $p->scheduleUpdated < $replyStamp) {

					$p->scheduleUpdated = new DateTime($replyStamp->format("Y-m-d H:i:s"), $replyStamp->getTimezone());;
					$p->participationStatus = $status;

					$hasModification = true;
					$modified = true;
				}
			}
			if ($modified) {
				$existingEvent->recurrenceOverrides[$recurId]->patchProps(
					(object)['participants' => $modifiedParticipants],
					false
				);
			}
		}
		return $hasModification;
	}
}