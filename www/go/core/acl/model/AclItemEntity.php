<?php /** @noinspection PhpPossiblePolymorphicInvocationInspection */

namespace go\core\acl\model;

use Exception;
use GO\Base\Db\ActiveRecord;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\Query;
use go\core\db\Query as DbQuery;
use go\core\jmap\EntityController;
use go\core\jmap\Entity;
use go\core\validate\ErrorCode;

/**
 * The AclItemEntity class
 * 
 * Is used for items that belong to an entity which is an {@see AclEntity}.
 * For examples a Note is an AclItemEntity because it belongs to the NoteBook AclEntity.
 * 
 * It's main purpose is to provide the {@see applyAclToQuery()} function so you 
 * can easily query items which a user has read permissions for.
 * 
 * You can also specify another AclItemEntity so it will recurse.
 * 
 * @see AclOwnerEntity
 */
abstract class AclItemEntity extends AclEntity {

	/**
	 * Fires when the ACL has changed.
	 *
	 * Not when changes were made to the acl but when the complete list has been replaced when for example
	 * a contact has been moved to another address book.	 *
	 */
	const EVENT_ACL_CHANGED = 'aclchanged';

	/**
	 * Get the {@see AclOwnerEntity} or {@see AclItemEntity} class name that it 
	 * depends on.
	 * 
	 * @return string 
	 */
	abstract protected static function aclEntityClass(): string;

	/**
	 * Get the keys for joining the aclEntityClass table.
	 * 
	 * @return array eg. ['folderId' => 'id']
	 */
	abstract protected static function aclEntityKeys(): array;

	/**
	 * Applies conditions to the query so that only entities with the given permission level are fetched.
	 *
	 * @param Query $query
	 * @param int $level
	 * @param int|null $userId Defaults to current user ID
	 * @param int[]|null $groups Supply user groups to check. $userId must be null when usoing this. Leave to null for the current user
	 * @return Query
	 * @throws Exception
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{

		if(User::isAdminById($userId ?? go()->getAuthState()->getUserId())) {
			return $query;
		}
		/**
		 * SELECT SQL_CALC_FOUND_ROWS SQL_NO_CACHE c.id
		FROM `addressbook_contact` `c`
		where exists (select id from `addressbook_addressbook` `a`
		INNER JOIN `core_acl_group` `acl_g` ON
		acl_g.aclId = a.aclId
		INNER JOIN `core_user_group` `acl_u` ON
		acl_u.groupId = acl_g.groupId AND acl_u.userId=1
		where a.id=c.addressBookId
		)
		ORDER BY `c`.`modifiedAt` DESC

		LIMIT 200,40
		 *
		 * 1.6s
		 *
		 *
		 *
		 * SELECT SQL_CALC_FOUND_ROWS SQL_NO_CACHE c.id
		FROM `addressbook_contact` `c`
		where addressBookId in (select id from `addressbook_addressbook` `a`
		INNER JOIN `core_acl_group` `acl_g` ON
		acl_g.aclId = a.aclId
		INNER JOIN `core_user_group` `acl_u` ON
		acl_u.groupId = acl_g.groupId AND acl_u.userId=1)
		ORDER BY `c`.`modifiedAt` DESC

		LIMIT 200,40
		 *
		 * 1.5s
		 *
		 *
		 *
		 * SELECT SQL_CALC_FOUND_ROWS SQL_NO_CACHE c.id
		FROM `addressbook_contact` `c`
		INNER JOIN `addressbook_addressbook` `a` ON
		c.addressBookId = a . id
		INNER JOIN `core_acl_group` `acl_g` ON
		acl_g.aclId = a.aclId
		INNER JOIN `core_user_group` `acl_u` ON
		acl_u.groupId = acl_g.groupId AND acl_u.userId=1
		GROUP BY `c`.`id`

		ORDER BY `c`.`modifiedAt` DESC
		LIMIT 200,40
		 *
		 * 2.6s
		 */


		//Old way (3rd query above)
//		$alias = self::joinAclEntity($query);
//		Acl::applyToQuery($query, $alias, $level, $userId, $groups);

		//using where exists
		$cls = static::aclEntityClass();

		/* @var $cls Entity */

		$subQuery = $cls::find();


		if(!isset($fromAlias)) {
			$fromAlias = $query->getTableAlias();
		}

		//Exists
//		$subQuery->selectSingleValue($subQuery->getTableAlias() . '.id');
//		foreach (static::aclEntityKeys() as $from => $to) {
//			$column = $cls::getMapping()->getColumn($to);
//
//			$subQuery->where($fromAlias . '.' . $from . ' = ' . $column->table->getAlias() . ' . '. $to);
//			$subQuery->filter(['permissionLevel' => Acl::LEVEL_READ]);
//			$subQuery->groupBy([])->select('id');
//		}
//
//		$query->whereExists($subQuery);

		//where in

		foreach (static::aclEntityKeys() as $from => $to) {
			$column = $cls::getMapping()->getColumn($to);

			$subQuery->filter(['permissionLevel' => $level]);
			$subQuery->select($column->table->getAlias() . ' . '. $to);
			$subQuery->groupBy([]);
			$query->where($fromAlias . '.' . $from, 'IN', $subQuery);
			break;
		}

		
		return $query;
	}

	/**
	 * Log's deleted entities for JMAP sync
	 *
	 * @param Query $query The query to select entities in the delete statement
	 * @return boolean
	 * @throws Exception
	 */
	protected static function logDeleteChanges(Query $query): bool
	{
		$table = self::getMapping()->getPrimaryTable();
		$changes = clone $query;
		$changes->select(static::buildPrimaryKeySelect($query, static::class) . ' as entityId');

		$alias = static::joinAclEntity($changes);

		$records = $changes->select($alias . ', "1" as destroyed', true);
		return static::entityType()->changes($records);
	}

	/**
	 * Join's the ACL owner entity primary table
	 *
	 * @param DbQuery $query
	 * @param null $fromAlias
	 * @return string Alias for the acl column. For example: "addressbook.aclId"
	 * @throws Exception
	 */
	public static function joinAclEntity(DbQuery $query, $fromAlias = null): string
	{
		$cls = static::aclEntityClass();

		/* @var $cls Entity */
		
		if(!isset($fromAlias)) {
			$fromAlias = $query->getTableAlias();
		}

		$keys = [];
		foreach (static::aclEntityKeys() as $from => $to) {
			$column = $cls::getMapping()->getColumn($to);
			
			$keys[] = $fromAlias . '.' . $from . ' = ' . $column->table->getAlias() . ' . '. $to;
		}

		if(!$query->isJoined($column->table->getName(), $column->table->getAlias())) {
			$query->join($column->table->getName(), $column->table->getAlias(), implode(' AND ', $keys));
		}

		// Override didn't work because on delete it did need to be joined.
//		if($query->isJoined($column->table->getName(), $column->table->getAlias())) {
//			throw new \Exception(
//				"The ACL owner table `". $column->table->getName() .
//				"` was already joined with alias `" .  $column->table->getAlias() .
//				"` in class " . static::class . ". If you joined this table via defineMapping() then override the method joinAclEntity() and return '" . $column->table->getAlias() . '.' . $cls::$aclColumnName ."'.") ;
//		}

		//If this is another AclItemEntity then recurse
		if(is_a($cls, AclItemEntity::class, true)) {
			return $cls::joinAclEntity($query,  $column->table->getAlias());
		} else
		{
			//otherwise this must hold the aclId column
			$aclColumn = $cls::getMapping()->getColumn($cls::$aclColumnName);
			if(!$aclColumn) {
				throw new Exception("Column 'aclId' is required for AclEntity '$cls'");
			}

			return $column->table->getAlias() . '.' . $cls::$aclColumnName;
		}
	}

	/**
	 * Get the table alias holding the aclId
	 * @throws Exception
	 */
	public static function getAclEntityTableAlias() {

		$cls = static::aclEntityClass();	

		/* @var $cls Entity */
		
		//If this is another AclItemEntity then recurse
		if(is_a($cls, AclItemEntity::class, true)) {
			return $cls::getAclEntityTableAlias();
		} else
		{
			//otherwise this must hold the aclId column
			$aclColumn = $cls::getMapping()->getColumn($cls::$aclColumnName);
			if(!$aclColumn) {
				throw new Exception("Column 'aclId' is required for AclEntity '$cls'");
			}
			
			return $aclColumn->table->getAlias();
		}
	}

	public static function getAclEntityColumnName(): string
	{
		/** @var class-string<AclEntity> $cls */
		$cls = static::aclEntityClass();
		return $cls::getAclEntityColumnName();
	}

	private static $aclEntityCache = [];

	/**
	 * Get the entity that holds the acl id.
	 *
	 * Link and Search return ActivRecord.
	 * @return Entity|ActiveRecord
	 * @throws Exception
	 */
	public function findAclEntity()
	{
		$cls = static::aclEntityClass();
		$stmt = go()->getDbConnection()->getCachedStatment($cls.'.getAclEntity');
		if(!$stmt) {

			/* @var $cls Entity */
			$query =  $cls::find($cls::getMapping()->getColumnNames(), $this->readOnly);

			foreach (static::aclEntityKeys() as $from => $to) {
				$query->where($query->getTableAlias() . "." .$to . " = :" . $to)
					->bind(':' . $to, $this->{$from});
			}

			$stmt = $query->createStatement();

			go()->getDbConnection()->cacheStatement($cls . '.getAclEntity', $stmt);
		}

		// Per user: the entity keeps the permission level of the user that loaded it. A process can act as several
		// users, like a CLI script or a JMAP method that changes the auth state.
		$cacheKey = $cls . '-user-' . (go()->getAuthState() ? (int) go()->getAuthState()->getUserId() : 0);
		$keys = [];
		foreach (static::aclEntityKeys() as $from => $to) {
			if (!isset($this->{$from})) {
				throw new Exception("Required property '" . static::class . "::$from' not fetched");
			}

			$stmt->bindValue(':' . $to, $this->{$from});
			$cacheKey .= '-' . $to . '-' . $this->{$from};

			$keys[$to] = $this->{$from};
		}

		if(isset(self::$aclEntityCache[$cacheKey])) {
			return self::$aclEntityCache[$cacheKey];
		}

		go()->debug($stmt);

		$stmt->execute();

		$aclEntity = $stmt->fetch();

		$stmt->closeCursor();

		if(!$aclEntity) {
			throw new Exception(
				"Can't find related ACL entity for '" . static::class .
				"'. The keys for class '" . static::aclEntityClass() . "' must be invalid: " .
				var_export($keys, true)
			);
		}

		self::$aclEntityCache[$cacheKey] = $aclEntity;
	
		return $aclEntity;
	}

	protected static function internalRequiredProperties() : array
	{
		return array_keys(static::aclEntityKeys());
	}


	protected function isAclChanged()
	{
		return $this->isModified(array_keys(static::aclEntityKeys()));
	}

	/**
	 * @inheritDoc
	 * @throws Exception
	 */
	protected function internalGetPermissionLevel(): int
	{
		if((go()->getAuthState() && go()->getAuthState()->isAdmin())) {
			return Acl::LEVEL_MANAGE;
		}

		if(!$this->isNew() && $this->isAclChanged()) {
			// Moved to another container. The user needs permissions on both the old and the new one. Not cached
			// because the cached level may belong to the old container.
			$this->permissionLevel = null;
			return min($this->findAclEntityPermissionLevel(true), $this->findAclEntityPermissionLevel(false));
		}

		if(!isset($this->permissionLevel)) {
			$aclEntity = $this->findAclEntity();

			$this->permissionLevel = $aclEntity->getPermissionLevel();
		}

		return $this->permissionLevel;
	}

	/**
	 * Get the permission level of the current user on the ACL entity this item belongs to, or belonged to before it was
	 * modified.
	 *
	 * Returns 0 when that entity doesn't exist.
	 *
	 * @param bool $old Use the stored keys instead of the modified ones
	 * @return int
	 * @throws Exception
	 */
	private function findAclEntityPermissionLevel(bool $old): int
	{
		$cls = static::aclEntityClass();

		/* @var $cls Entity */
		$query = $cls::find($cls::getMapping()->getColumnNames(), true);
		foreach (static::aclEntityKeys() as $from => $to) {
			$value = $old ? $this->getOldValue($from) : $this->{$from};
			if(!isset($value)) {
				return 0;
			}
			$query->andWhere($query->getTableAlias() . "." . $to, '=', $value);
		}

		$aclEntity = $query->single();

		return $aclEntity ? $aclEntity->getPermissionLevel() : 0;
	}

	/**
	 * Moving an item to another container (like a contact to another address book) requires write permission on both.
	 *
	 * Checked here and not only in the controller, so other code that saves items, like imports, is covered too.
	 *
	 * @throws Exception
	 */
	protected function internalValidate()
	{
		if(!$this->isNew() && $this->isAclChanged()) {
			$state = go()->getAuthState();
			if($state && $state->isAuthenticated() && !$state->isAdmin() &&
				min($this->findAclEntityPermissionLevel(true), $this->findAclEntityPermissionLevel(false)) < Acl::LEVEL_WRITE) {
				$keys = array_keys(static::aclEntityKeys());
				$this->setValidationError($keys[0], ErrorCode::FORBIDDEN, go()->t("Permission denied"));
			}
		}

		parent::internalValidate();
	}

	/**
	 * Finds all aclId's for this entity
	 * 
	 * This query is used in the "getFooUpdates" methods of entities to determine if any of the ACL's has been changed.
	 * If so then the server will respond that it cannot calculate the updates.
	 * 
	 * @see EntityController::getUpdates()
	 * 
	 * @return Query
	 */
	public static function findAcls(): Query
	{
		$cls = static::aclEntityClass();
		/** @var Entity $cls */
		return $cls::findAcls();
	}

	/**
	 * Find the ACL id that holds the permissions for this item
	 *
	 * @return int
	 * @throws Exception
	 */
	public function findAclId(): ?int
	{
		$entity = $this->findAclEntity();

		if(!$entity) {
			throw new Exception("Entity not found for AclItemEntity " . $this->title() . ":".$this->id());
		}
		return $entity->findAclId();
	}

}
