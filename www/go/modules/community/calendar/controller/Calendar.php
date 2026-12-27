<?php

namespace go\modules\community\calendar\controller;

use go\core\exception\Forbidden;
use go\core\jmap\Entity;
use go\core\jmap\EntityController;
use go\core\model\Acl;
use go\modules\community\calendar\model;


/**
 * @extends EntityController<\go\modules\community\calendar\model\Calendar>
 */
class Calendar extends EntityController {

	protected function entityClass(): string {
		return model\Calendar::class;
	}	

	public function query($params) {
		return $this->defaultQuery($params);
	}

	public function get($params) {
		return $this->defaultGet($params);
	}
	
	/**
	 * Destroying a calendar always removes its events from it, whether or not "onDestroyRemoveEvents" is given: the
	 * foreign key on calendar_calendar_event cascades, and only for the calendars that {@see canDestroy()} allows.
	 * Events that are in no other calendar anymore are deleted by {@see \go\modules\community\calendar\Module::onGarbageCollection()}.
	 *
	 * @param array $params
	 */
	public function set($params) {
		return $this->defaultSet($params);
	}

	/**
	 * Get the default calendar of the user and create it when it doesn't exist
	 *
	 * @apiNoParams
	 * @apiResponse {success: bool, calendarId: string, calendar: Calendar}
	 * @apiPermission Module access: returns or creates the default calendar owned by the user.
	 * @param $params
	 * @return array
	 * @throws \go\core\db\DbException
	 */
	public function first($params)
	{
		$user = go()->getAuthState()->getUser(['id', 'displayName', 'calendarPreferences']);
		$calendar = model\Calendar::createDefault($user);

		return [
			'success'=> true,
			'calendarId'=>$calendar->id,
			'calendar'=> $calendar->toArray()
		];

	}

	/**
	 * Import the events of a webcal subscription again, replacing the events in the calendar
	 *
	 * @apiParam string calendarId Required. ID of the calendar. Requires write permission.
	 * @apiPermission Write permission on the calendar.
	 * @param array $params
	 * @throws Forbidden
	 */
	public function reload($params) {
		$cal = model\Calendar::findById($params['calendarId']);
		if($cal) {

			if(!$cal->hasPermissionLevel(Acl::LEVEL_WRITE)) {
				throw new Forbidden("You do not have permission to read this calendar");
			}

			return $cal->importWebcal();
		}
		return ['success' => false];
	}

	public function changes($params) {
		return $this->defaultChanges($params);
	}

	protected function canCreate(Entity $entity): bool
	{
		return $this->rights->mayChangeCalendars;
	}

	/**
	 * Users with free / busy permission may get the calendar, to subscribe to it and see its busy events. The query
	 * still returns readable calendars only, unless the client asks for the free / busy level with the
	 * "permissionLevel" filter. {@see model\Calendar::toArray()} leaves out what they may not see.
	 */
	protected function canRead(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(model\Calendar::LEVEL_FREEBUSY);
	}

	/**
	 * Only a manager of the calendar may change its owner. The owner sees the private events in it, and the calendar
	 * counts for the availability and the invitations of the owner.
	 */
	protected function canUpdate(Entity $entity): bool
	{
		if($entity->isModified('ownerId') && !$entity->hasPermissionLevel(Acl::LEVEL_MANAGE)) {
			return false;
		}

		return parent::canUpdate($entity);
	}

	protected function canDestroy(Entity $entity): bool
	{
		return $this->rights->mayChangeCalendars && $entity->hasPermissionLevel(Acl::LEVEL_DELETE);
	}
}
