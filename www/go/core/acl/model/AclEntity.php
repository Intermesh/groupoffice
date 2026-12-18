<?php
namespace go\core\acl\model;

use go\core\db\Criteria;
use go\core\db\Query as DbQuery;
use go\core\exception\Forbidden;
use go\core\jmap\Entity;
use go\core\orm\Filters;
use go\core\orm\Query;
use PDO;
use function GO;
use go\core\model\Acl;

abstract class AclEntity extends Entity {


	/**
	 * Fires when the ACL has changed.
	 *
	 * Not when changes were made to the acl but when the complete list has been replaced when for example
	 * a contact has been moved to another address book.	 *
	 */
	const EVENT_ACL_CHANGED = 'aclchanged';


	protected ?int $permissionLevel = null;

	/**
	 * Get the current state of this entity for the current user
	 *
	 * The entity and ACL parts only change when something changed that the user can see, so clients don't fetch changes
	 * that aren't there for them. See {@see EntityType::getHighestModSeqForUser()} and
	 * {@see Acl::getHighestModSeqForUser()}.
	 *
	 * @param int|null $entityState
	 * @return string
	 */
	public static function getState($entityState = null): string
	{
		return parent::getState($entityState ?? static::getStateModSeq())
			. ':' . Acl::getHighestModSeqForUser();
	}

	protected static function getStateModSeq(): int
	{
		return static::entityType()->getHighestModSeqForUser();
	}

	/**
	 * The state of all changes, the same for every user. Use it for a value that must change on every change, for
	 * example a CalDAV ctag that is stored for other users too.
	 *
	 * @return string
	 */
	public static function getGlobalState(): string
	{
		return parent::getState() . ':' . Acl::entityType()->getHighestModSeq();
	}

	/**
	 * The permission level a user needs on the ACL to get the changes of an entity, in /changes and in the JMAP state
	 * of the user ({@see getState()}). It must match the level at which /query and /get return the entity.
	 *
	 * @return int
	 */
	public static function getChangesAclLevel(): int
	{
		return Acl::LEVEL_READ;
	}

	/**
	 * Whether an entity may be without an ACL. Override it to return true for an entity whose ACL is only needed for some
	 * of them, like the e-mail templates of one module.
	 *
	 * An entity without an ACL gives its permission level itself ({@see internalGetPermissionLevel()}), every user gets
	 * its changes, and the queries that {@see applyAclToQuery()} filters return it.
	 *
	 * @return bool
	 */
	protected static function aclIsOptional(): bool
	{
		return false;
	}

	/**
	 * The changes since a modSeq of the entities the user can read
	 *
	 * Only the ACLs with a change since the modSeq are checked, from core_acl_modseq, not all ACLs the user can read.
	 *
	 * Before 2026-12 this filtered core_change.aclId on all ACLs the user can read ({@see Acl::applyToQuery()}). MariaDB
	 * then often starts the plan at the level index of core_acl_group and reads every ACL in the system, also for a short
	 * sync, and the plan flips between good and bad with the statistics. With 5 million changes and a user that can read
	 * 20,000 ACLs, measured on MariaDB 11.8:
	 *
	 *   since       ACLs changed   all readable ACLs   changed readable ACLs, 2 queries   changed readable ACLs, subquery
	 *   1 minute              62            2,843 ms                             7 ms                              6 ms
	 *   1 hour             3,242            3,339 ms                           118 ms                            171 ms
	 *   1 day             19,699            3,092 ms                         1,429 ms                          1,371 ms
	 *
	 * With a user that can read 1,000 ACLs the subquery takes 1 to 2 ms. The old filter took 2 to 8 ms there, or 1.8 to
	 * 2.4 s for 16 rows when the plan flipped.
	 *
	 * There is no index hint. Forcing the primary key of core_acl_group made MariaDB read the whole table, and a
	 * STRAIGHT_JOIN from core_acl_modseq gained little (182 instead of 186 ms after 1 hour): with thousands of changed
	 * ACLs the time goes to reading the changes themselves.
	 *
	 * The changed readable ACLs are a subquery of this statement, not a first query with a list of IDs for the second one:
	 * a push that commits between two queries would be missed, and a client never gets it, because its next state is
	 * past it. It is as fast as the two queries, and doesn't run into the limits of a long IN list (MariaDB turns 1000
	 * values or more into a derived table, and a statement can have 65,535 placeholders).
	 *
	 * This relies on core_acl_modseq having a row with a modSeq at least as high as that of every core_change row of an
	 * ACL entity, for the same entity type and ACL. That holds because {@see EntityType::push()} is the only writer of
	 * core_change and writes both, with the modSeq of the entity type, and because resetting the sync state empties
	 * both together. Code that writes core_change in another way must write core_acl_modseq as well, or users that
	 * aren't admins miss those changes without an error.
	 *
	 * @param int $sinceModSeq
	 * @return Query
	 * @throws Forbidden When nobody is logged in
	 */
	protected static function getEntityChangesQuery($sinceModSeq): Query
	{
		$query = parent::getEntityChangesQuery($sinceModSeq);

		// no ACL for admins, like Acl::applyToQuery()
		if(go()->getAuthState()->isAdmin()) {
			return $query;
		}

		$userId = go()->getAuthState()->getUserId();
		if(!$userId) {
			throw new Forbidden("Authorization required");
		}

		$groupIds = Acl::getUserGroupIds($userId);
		if(empty($groupIds)) {
			return static::aclIsOptional() ? $query->andWhere('change.aclId', '=', null) : $query->andWhere('0 = 1');
		}

		$changedAcls = (new DbQuery())
			->select('am.aclId')
			->from('core_acl_modseq', 'am')
			->join('core_acl_group', 'ag', 'ag.aclId = am.aclId')
			->where('am.entityTypeId', '=', static::entityType()->getId())
			->andWhere('am.modSeq', '>', (int) $sinceModSeq)
			->andWhere('ag.groupId', 'IN', $groupIds)
			->andWhere('ag.level', '>=', static::getChangesAclLevel());

		if(static::aclIsOptional()) {
			return $query->andWhere(
				(new Criteria())->where('change.aclId', '=', null)->orWhere('change.aclId', 'IN', $changedAcls)
			);
		}

		return $query->andWhere('change.aclId', 'IN', $changedAcls);
	}

	public static function getChanges(string $sinceState, int $maxChanges): array
	{
		if($sinceState == self::getState()) {
			return  [
				'oldState' => $sinceState,
				'newState' => $sinceState,
				'changed' => [],
				'removed' => []
			];
		}

		$result = parent::getChanges($sinceState, $maxChanges);

		//return is admin because ACL's don't apply to admins or when we're at the max of changes
		if(go()->getAuthState()->isAdmin() || $result['hasMoreChanges']) {
			return $result;
		}
		
		$maxChanges -= (count($result['changed']) + count($result['removed']));

		//state has entity modseq and acl modseq so we can detect permission changes
		$states = static::parseState($sinceState);
		
		//Detect permission changes for AclItemEntities. For example notes that depend on notebook permissions.		
		$acls = static::findAcls();	
		if(!$acls) {
			return $result;
		}

		$changes = Acl::changeLog(go()->getUserId(), $states[2]['modSeq'], $acls);

		//add AclItemEntity changes based on permissions
		if(empty($changes)) {
			return $result;
		}

		// All entity changes are in this result, so a next page continues from the current entity state and only
		// pages through the ACL changes. Otherwise it returns the same entity changes again.
		$nextStates = static::parseState($result['newState']);
		$nextStates[2] = $states[2];

		if($maxChanges < 1) {
			// the entity changes filled the page
			$result['hasMoreChanges'] = true;
			$result['newState'] = static::intermediateState($nextStates);
			return $result;
		}

		$changedAcls = array_keys($changes);

		$isAclItem = is_a(static::class, AclItemEntity::class, true);			

		$aclTableAlias = static::getAclEntityTableAlias();

		$query = static::find()
						->calcFoundRows()
						->fetchMode(PDO::FETCH_ASSOC)
						->select($aclTableAlias . '.' . static::getAclEntityColumnName() . ' AS aclId')
						->select(static::getPrimaryKey(true), true)
						->where($aclTableAlias . '.' . static::getAclEntityColumnName(), 'in', $changedAcls)
						->offset($states[2]['offset'])
						->limit($maxChanges + 1);


		if($isAclItem) {
			static::joinAclEntity($query);
		}
		$stmt = $query->execute();

		$result['totalChanges'] += $query->foundRows();

		//we don't need entities here. Just a list of id's.
		$i = 0;
		// rows read, including the ones skipped because they're already in the result. The next page starts after them.
		$read = 0;
		foreach($stmt as $entity) {
			$read++;
			$aclId = $entity['aclId'];
			unset($entity['aclId']);
			// JMAP ids are strings, like the ids of the entity changes from core_change
			$id = count($entity) > 1 ? implode("-", $entity) : (string) array_shift($entity);
						
			//check if already changed
			if(in_array($id, $result['changed']) || in_array($id, $result['removed'])) {
				continue;
			}

			if($changes[$aclId]) {
				$result['changed'][] = $id;
			} else
			{
				$result['removed'][] = $id;
			}

			$i++;

			if($i == $maxChanges) {
				break;
			}
		}
		
		if($stmt->rowCount() > $maxChanges) {
			$nextStates[2]['offset'] += $read;
			$result['hasMoreChanges'] = true;
			$result['newState'] = static::intermediateState($nextStates);
		}
		
		return $result;
	}



	/**
	 * Return true when the ACL of the entity changes so the EVENT_ACL_CHANGED event will fire
	 *
	 * @return boolean
	 */
	abstract protected function isAclChanged();

	protected function internalSave() : bool
	{
		if (!$this->isNew() && $this->isAclChanged()) {
			static::fireEvent(self::EVENT_ACL_CHANGED, $this);
		}

		return parent::internalSave();
	}

	/**
	 * Get the table alias holding the aclId
	 */
	abstract public static function getAclEntityTableAlias();

	/**
	 * Get the name of the ACL column in the table of {@see getAclEntityTableAlias()}
	 *
	 * @return string
	 */
	public static function getAclEntityColumnName(): string
	{
		return 'aclId';
	}
	
}
