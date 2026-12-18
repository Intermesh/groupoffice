<?php
/*
 * @copyright (c) 2016, Intermesh BV http://www.intermesh.nl
 * @author Michael de Hart <mdhart@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
namespace go\modules\community\calendar\model;

use DateTimeInterface;
use go\core\ErrorHandler;
use go\core\orm\exception\SaveException;
use go\core\orm\Mapping;
use go\core\orm\UserProperty;
use go\core\util\DateTime;

/**
 * An alarms will ring a bell on a set datum / time
 * The time depends on the object it is attached to
 *
 * @property string $individualEmail emai lof the attendee that the alarm is for
 */
class Alert extends UserProperty {

	/* relativeTo */
	const Start = 'start';
	const End = 'end';

	/* actions */
	const Email = 'email';
	const Display = 'display';

	/** @var ?int auto increment primary key */
	public ?int $id;

	/** @var ?string ISO 8061 signed duration */
	protected ?string $offset;

	/** Time to trigger the alarm. */
	protected DateTimeInterface|null $when;

	/** @var string 'start' | 'end': whether the offset is relative to the start or the end of the event */
	protected string $relativeTo = self::Start;

	/** when to user has dismissed the alert or when the server has carried out sending the email */
	public DateTimeInterface|null $acknowledged;

	/** @var string 'email' | 'display'  */
	public string $action = 'display';

	/** @var int PK of the event this alarm is set on */
	protected int $fk;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable("calendar_event_alert", "alert");
	}

	public function getTrigger() {
		return isset($this->offset) ? [
			'offset' => $this->offset,
			'relativeTo' => $this->relativeTo
		] : [
			'when' => $this->when
		];
	}

	public function setTrigger($v) {
		if(isset($v['offset'])) {
			$this->offset = $v['offset'];
			// "relatedTo" is the name that the server returned before, so a client may send it back
			$relativeTo = $v['relativeTo'] ?? $v['relatedTo'] ?? self::Start;
			$this->relativeTo = $relativeTo === self::End ? self::End : self::Start;
		} elseif(isset($v['when'])) {
			$this->when = $v['when'] instanceof DateTimeInterface ? $v['when'] : new DateTime($v['when']);
		}
	}

	public function schedule(CalendarEvent $item, ?int $userId = null) : ?\go\core\model\Alert {

		$alert = $this->buildCoreAlert($item, $userId);
		if(!$alert) {
			return null;
		}

		if (!$alert->save()) {
			throw new SaveException($alert);
		}

		return $alert;
	}

	/**
	 * Generate a Group-Office alert based on the calendar alert
	 *
	 * @param CalendarEvent|null $event
	 * @param int|null $userId
	 * @return \go\core\model\Alert|null
	 * @throws \DateMalformedStringException
	 */
	public function buildCoreAlert(?CalendarEvent $event = null, ?int $userId = null) : ?\go\core\model\Alert
	{
		if(!isset($event)) {
			$event = $this->owner;
		}
		$coreAlert = new \go\core\model\Alert();
		$coreAlert->setEntity($event);
		$coreAlert->userId = $userId ?? $event->forUserId();
		$coreAlert->tag = $this->id;
		$utcTz = new \DateTimeZone("UTC");

		if (isset($this->offset)) {
			$offset = $this->offset;
			if($event->isRecurring()) {
				list($recurrenceId, $next) = $event->upcomingOccurrence();
				if(!isset($recurrenceId) || !isset($next)) {
					return null;
				}
				$coreAlert->recurrenceId = $recurrenceId->format('Y-m-d\TH:i:s');
				$date = clone $next;
				$next->add(new \DateInterval($event->duration));
				if ($this->relativeTo === self::End) {
					// Todo: this is not finished/supported
					$date = $next;
				} else {
					$coreAlert->staleAt = (clone $next)->setTimezone($utcTz);
				}

			} else {
				$date = clone ($this->relativeTo === self::End ? $event->end() : $event->start());
				if($this->relativeTo === self::Start) // don't stale if event is set to trigger after the event
					$coreAlert->staleAt = (clone $event->end())->setTimezone($utcTz);
			}

			if($event->showWithoutTime) {
				// for now we hard code events at 9:00 in the morning
				$date->add(new \DateInterval("PT9H"));
			}

			$date->setTimezone($utcTz);

			try {
				if ($offset[0] == '-') {
					$date->sub(new \DateInterval(substr($offset, 1)));
				} else {
					if ($offset[0] == '+') {
						$offset = substr($offset, 1);
					}
					$date->add(new \DateInterval($offset));
				}
			} catch(\Exception $e) {
				ErrorHandler::logException($e, "Invalid alert offset " . $offset);
			}
			$coreAlert->triggerAt =  $date;
		} else if (isset($this->when)) {
			$coreAlert->triggerAt = $this->when;
			// Like an alert before the start, it expires when the event ends. Not for a recurring event, as the time
			// belongs to one occurrence, and not when it's set to trigger after the event.
			if(!$event->isRecurring()) {
				$end = (clone $event->end())->setTimezone($utcTz);
				if($this->when < $end) {
					$coreAlert->staleAt = $end;
				}
			}
		}

		// don't create alerts that are already stale
		if(isset($coreAlert->staleAt) && $coreAlert->staleAt < new DateTime('now', $utcTz)) {
			return null;
		}

		return $coreAlert;
	}

}
