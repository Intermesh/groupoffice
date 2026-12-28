<?php
/**
 * @copyright (c) 2019, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
namespace go\modules\community\tasks\model;
						
use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\model\Module;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\validate\ErrorCode;

/**
 * Category model
 */
class Category extends Entity {
	
	/** @var int */
	public $id;

	/** @var string */
	public $name;

	/** @var int could be NULL for global categories */
	public $ownerId;

	/** @var int when not null this category is only visible when the tasklist is selected and the user may read the list  */
	public $tasklistId;

	protected int $role = TaskList::List;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("tasks_category", "category");
	}

	protected function init()
	{
		parent::init();

		if($this->isNew())  {
			$this->ownerId = go()->getUserId();
		}
	}

	protected function internalGetPermissionLevel(): int
	{
		//global category mayb only be created by admins
		if(empty($this->tasklistId) && empty($this->ownerId)) {
			return Module::findByName('community', 'tasks')
				->getUserRights()
				->mayChangeCategories ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ;
		}

		if(isset($this->tasklistId)) {
			$tasklist = TaskList::findById($this->tasklistId);

			// Manage, like the owner of a personal category: making a category of the list personal may not be a gain
			if($tasklist->getPermissionLevel() >= Acl::LEVEL_MANAGE) {
				return Acl::LEVEL_MANAGE;
			}
			return $tasklist->hasPermissionLevel(Acl::LEVEL_READ) || $this->isUsedOnReadableItem() ? Acl::LEVEL_READ : 0;
		} else {
			if($this->ownerId == go()->getUserId()) {
				return Acl::LEVEL_MANAGE;
			}
			return go()->getAuthState()?->isAdmin() || $this->isUsedOnReadableItem() ? Acl::LEVEL_READ : 0;
		}
	}

	protected function canCreate(): bool
	{
		return $this->internalGetPermissionLevel() > Acl::LEVEL_READ;
	}


	public static function getClientName(): string
	{
		return "TaskCategory";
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

		$query = Task::find(['id'])
			->join('tasks_task_category', 'usedCategory', 'usedCategory.taskId = task.id')
			->where('usedCategory.categoryId', '=', $this->id)
			->limit(1);

		return Task::applyAclToQuery($query)->single() !== null;
	}

	/**
	 * Lists have the global categories, those of the user and those of the tasklists the user may read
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
				->where($alias . '.tasklistId', 'IS', null)
				->andWhere((new Criteria())
					->where($alias . '.ownerId', 'IS', null)
					->orWhere($alias . '.ownerId', '=', $userId)))
			->orWhere($alias . '.tasklistId', 'IN', TaskList::applyAclToQuery(TaskList::find(['id'])->selectSingleValue(TaskList::find()->getTableAlias() . '.id'), Acl::LEVEL_READ, $userId)));
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('role', function(Criteria $criteria, $value) {
				$roleID = array_search($value, TaskList::Roles, true);
				$criteria->where('role', '=', $roleID);
			}, 'list')
			->add('ownerId', function(Criteria $criteria, $value) {
				$criteria->where('ownerId', '=', $value)
					->andWhere('tasklistId' , '=', null);
			})
			->add('tasklistId', function(Criteria $criteria, $value) {
				$criteria->where('tasklistId', '=', $value);
			})
			->add('global', function(Criteria $criteria, $value) {
				$op = $value ? '=' : '!=';
				$criteria->where('tasklistId', $op, null)
					->andWhere('ownerId', $op, null);
			});
	}

	/** @var string What kind of list: 'list', 'board' */
	public function getRole() : string {
		return TaskList::Roles[$this->role] ?? 'list';
	}

	/**
	 *
	 * @param string $value ['list'|'board'|'project']
	 */
	public function setRole(string $value) {
		$key = array_search($value, TaskList::Roles, true);
		if($key === false) {
			$this->setValidationError('role', 10, 'Incorrect role value for tasklist');
		} else
			$this->role = $key;
	}

}