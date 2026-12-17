<?php
namespace go\core\acl\model;

use go\core\db\Criteria;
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

	protected static function getEntityChangesQuery($sinceModSeq): Query
	{
		$query = parent::getEntityChangesQuery($sinceModSeq);

		Acl::applyToQuery($query, 'change.aclId', static::getChangesAclLevel());

		return $query;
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
