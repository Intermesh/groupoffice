<?php

namespace go\modules\community\calendar\model;

use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\model\Module;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\Color;
use go\core\validate\ErrorCode;

/**
 * Category model
 */
class Category extends Entity {

	public ?string $id;

	/** @var string */
	public string $name;

	/** @var ?int could be NULL for global categories */
	protected ?int $ownerId = null;

	public ?string $color;

	/** @var ?string When not null this category is only visible when the tasklist is selected and the user may read the calendar  */
	public ?string $calendarId = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("calendar_category", "category");
	}

	public function setOwnerId($id) {
		if(go()->getAuthState()->isAdmin())
			$this->ownerId = $id; // only admin may create global categories
	}

	public function getOwnerId() {
		return $this->ownerId;
	}

	protected function init()
	{
		parent::init();

		if($this->isNew() )  {
			$this->ownerId = go()->getUserId();
		}
	}

	protected function internalValidate()
	{
		if($this->isModified('color') && !empty($this->color) && !Color::isHex($this->color)) {
			$this->setValidationError('color', ErrorCode::MALFORMED, 'Color must be a hexadecimal value');
		}
		parent::internalValidate();
	}

	protected function internalGetPermissionLevel(): int
	{
		if(empty($this->calendarId) && empty($this->ownerId)) {
			return go()->getAuthState()->isAdmin() ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ;
		}

		if(isset($this->calendarId)) {
			$calendar = Calendar::findById($this->calendarId);

			if($calendar->getPermissionLevel() >= Acl::LEVEL_MANAGE) {
				return Acl::LEVEL_MANAGE;
			}
			return $calendar->hasPermissionLevel(Acl::LEVEL_READ) || $this->isUsedOnReadableItem() ? Acl::LEVEL_READ : 0;
		} else {
			if($this->ownerId == go()->getUserId()) {
				return Acl::LEVEL_MANAGE;
			}
			return go()->getAuthState()?->isAdmin() || $this->isUsedOnReadableItem() ? Acl::LEVEL_READ : 0;
		}
	}

	public function getMyRights() {
		$lvl = $this->getPermissionLevel();
		return [
			'mayRead' => $lvl >= 10,
			'mayAdmin' => $lvl >= 50
		];
	}

	public static function getClientName(): string
	{
		return "CalendarCategory";
	}

	protected static function textFilterColumns(): array
	{
		return ['name'];
	}

	/**
	 * Is it on an item the user may read? Someone can put a personal category on a shared item, and others see its name
	 * there.
	 */
	private function isUsedOnReadableItem(): bool
	{
		if($this->isNew()) {
			return false;
		}

		$query = CalendarEvent::find(['id'])
			->join('calendar_event_category', 'usedCategory', 'usedCategory.eventId = cce.eventId')
			->where('usedCategory.categoryId', '=', $this->id)
			// the category of a private event is hidden too
			->andWhere((new Criteria())
				->where('eventdata.privacy', '=', 'public')
				->orWhere('cal.ownerId', '=', go()->getUserId()))
			->limit(1);

		return CalendarEvent::applyAclToQuery($query)->single() !== null;
	}

	/**
	 * Lists have the global categories, those of the user and those of the calendars the user may read
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$userId = (int) ($userId ?? go()->getUserId());
		if(User::isAdminById($userId)) {
			return $query;
		}
		$alias = $query->getTableAlias();

		return $query->andWhere((new Criteria())
			->where((new Criteria())
				->where($alias . '.calendarId', 'IS', null)
				->andWhere((new Criteria())
					->where($alias . '.ownerId', 'IS', null)
					->orWhere($alias . '.ownerId', '=', $userId)))
			->orWhere($alias . '.calendarId', 'IN', Calendar::applyAclToQuery(Calendar::find(['id'])->selectSingleValue(Calendar::find()->getTableAlias() . '.id'), Acl::LEVEL_READ, $userId)));
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('inCalendars', function(Criteria $criteria, $value, Query $query) {
				if($value === 'visibleOnly') {
					$query->join('calendar_calendar_user', 'ucal', 'ucal.id = category.calendarId AND ucal.userId = '.go()->getAuthState()->getUserId(), 'LEFT');
						$criteria
						->where(['ucal.isVisible' => true]);
				} else if(!empty($value)) {
					// explicit calendar ids (the client knows the unsaved visibility). Global categories are always included.
					$criteria->where(['category.calendarId' => $value]);
				}
			}, 'visibleOnly')
			->add('ownerId', function(Criteria $criteria, $value) {
				$criteria->where('ownerId', '=', $value)
					->andWhere('calendarId' , '=', null);
			})->add('name', function(Criteria $criteria, $value) {
				$criteria->where('name', 'LIKE', '%'.$value.'%');
			})
			->add('mine', function(Criteria $criteria, $value) {

				//mine is a bit of a misleading name. Because this returns categories owned by the user plus the global ones.
				//only not the calendar specific categories.

				$criteria->where('calendarId', 'IS', null)
					->andWhere((new Criteria())
						->where('ownerId', 'IS', null)
						->orWhere('ownerId','=', go()->getUserId())
					);
			});
	}

}