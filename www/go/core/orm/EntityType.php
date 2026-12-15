<?php

namespace go\core\orm;

use DateTime;
use Exception;
use GO\Base\Db\ActiveRecord;
use go\core\acl\model\AclEntity;
use go\core\acl\model\AclOwnerEntity;
use go\core\App;
use go\core\auth\Method;
use go\core\data\ArrayableInterface;
use go\core\db\DbException;
use go\core\db\Expression;
use go\core\db\Query;
use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\model\Client;
use go\core\model\Module;
use go\core\jmap;
use go\core\model\Acl;
use go\core\model\PushDispatcher;
use go\core\model\Search;
use go\core\orm\exception\SaveException;
use go\core\util\Lock;
use GO\Files\Model\Folder;
use InvalidArgumentException;
use PDO;
use PDOException;
use Throwable;

/**
 * The EntityType class
 *
 * This holds information about the entity.
 *
 * id: The ID in the database used for foreign keys
 * className: The PHP class name used in the PHP API
 * name: The name of the entity for the JMAP client API
 * moduleId: The module ID this entity belongs to
 *
 * It's also used for routing short routes like "Note/get" instead of "community/notes/Note/get"
 *
 */
class EntityType implements ArrayableInterface, \ArrayAccess {

	private string $className;
	private int $id;
	private string $name;
	private int $moduleId;
	private string $clientName;
	private ?int $defaultAclId;

	/**
	 * The highest mod sequence used for JMAP data sync
	 */
	protected ?int $highestModSeq;

	private ?int $highestUserModSeq;

	/**
	 * When true the highest modseqs are cached in APCu and shared between requests. Only used by the SSE
	 * {@see PushDispatcher} so that it doesn't need DB queries for each connection on each change.
	 */
	public static bool $sharedModSeqCache = false;

	/**
	 * Number of modseq DB queries done. Used by the PushDispatcher to find out if the DB was used.
	 */
	public static int $modSeqQueries = 0;

	/**
	 * Keys of the user modseq cache entries modified in this request. They are invalidated after the commit in {@see push()}
	 *
	 * @var string[]
	 */
	private static array $dirtyUserModSeqs = [];

	private bool $enabled;


	/**
	 * The name of the entity for the JMAP client API
	 *
	 * eg. "note"
	 * @return string
	 */
	public function getName(): string
	{
		return $this->clientName;
	}

	/**
	 * The PHP class name used in the PHP API
	 *
	 * @return class-string<Entity>
	 */
	public function getClassName(): string
	{
		return $this->className;
	}

	/**
	 * If the module is disabled this will return false
	 * @return bool
	 */
	public function isEnabled() : bool {
		return $this->enabled;
	}

	/**
	 * The ID in the database used for foreign keys
	 *
	 * @return int
	 */
	public function getId(): int
	{
		return $this->id;
	}

	/**
	 * The module ID this entity belongs to
	 *
	 * @return int
	 */
	public function getModuleId(): int
	{
		return $this->moduleId;
	}

	/**
	 * Get the module this type belongs to.
	 *
	 * @param array $props
	 * @return Module
	 * @throws Exception
	 */
	public function getModule(array $props = []): Module
	{
		return Module::findById($this->moduleId, $props);
	}

	/**
	 * Find by PHP API class name
	 *
	 * @param class-string<Entity> $className
	 * @return EntityType
	 * @throws Exception
	 */
	public static function findByClassName(string $className) : EntityType {
		$clientName = $className::getClientName();
		$c = self::getCache();


		if(!isset($c['name'][$clientName])) {
			$module = Module::findByClass($className, ['id']);

			$record = [];
			$record['moduleId'] = $module->id;
			$record['name'] = self::classNameToShortName($className);
			$record['clientName'] = $clientName;
			try {
				go()->getDbConnection()->insert('core_entity', $record)->execute();
			} catch(DbException $e) {
				// maybe cache is out of date. Delete it for next attempt.
				go()->getCache()->delete('entity-types');
				ErrorHandler::logException($e, "Failed to register new entity type for class '$className'.");
				throw $e;
			}
			$record['id'] = go()->getDbConnection()->getPDO()->lastInsertId();

			$e = new static;
			$e->className = $className;
			$e->id = $record['id'];
			$e->moduleId = $record['moduleId'];
			$e->clientName = $record['clientName'];
			$e->name = $record['name'];

			// Add it to the cache instead of deleting the cache. Rebuilding it would create new objects for all entity
			// types, while entities keep using the old ones in Entity::entityType(), so their mod sequences would differ.
			$i = count($c['models']);
			$c['models'][] = $e;
			$c['id'][$e->getId()] = $i;
			$c['name'][$e->getName()] = $i;
			if(!go()->getInstaller()->isInProgress()) {
				go()->getCache()->set('entity-types', $c);
			}

			return $e;
		}

		if(go()->getDebugger()->enabled && !in_array($className, self::$checkedClasses)) {
			//do extra check if entity type belongs to the module
			$module = Module::findByClass($className, ['id'], true);
			if($c['models'][$c['name'][$clientName]]->moduleId != $module->id) {
				throw new Exception("Entity $className conflicts with : " .$c['models'][$c['name'][$clientName]]->getClassName() .". Please return unique client name with getClientName()");
			}

			self::$checkedClasses[] = $className;
		}

		if(!isset($c['models'][$c['name'][$clientName]])) {
			throw new Exception("Entity type with name $clientName not found");
		}

		return $c['models'][$c['name'][$clientName]];
	}


	private static $checkedClasses = [];

	/**
	 * The highest mod sequence used for JMAP data sync
	 *
	 * @return int
	 * @throws Exception
	 */
	public function getHighestModSeq(): int{

		if(isset($this->highestModSeq)) {
			return $this->highestModSeq;
		}

		// The state counter is incremented after each commit of changes to this entity type. By including it in the
		// key the cached value is never older than the counter.
		$cacheKey = null;
		if(self::$sharedModSeqCache) {
			$cacheKey = go()->getConfig()['db_name'] . '_sse_modseq_' . $this->id . '_' . PushDispatcher::getStateCounter($this->getName());
			$cached = apcu_fetch($cacheKey, $success);
			if($success) {
				return $this->highestModSeq = $cached;
			}
		}

		self::$modSeqQueries++;

		$stmt = go()->getDbConnection()->getCachedStatment("highestModSeq");

		// create reusable statement
		if(!$stmt) {
			$stmt = (new Query())
				->selectSingleValue("highestModSeq")
				->from("core_entity")
				->where('id = :id')
				->createStatement();

			go()->getDbConnection()->cacheStatement("highestModSeq", $stmt);
		}

		$stmt->bindValue(':id' , $this->id);
		$stmt->execute();
		$this->highestModSeq = $stmt->fetch();

		$stmt->closeCursor();

		if($cacheKey !== null) {
			apcu_store($cacheKey, $this->highestModSeq ?? 0, 3600);
		}

		return $this->highestModSeq ?? 0;
	}

	/**
	 * Highest modSeq per user, with the global modSeq it was calculated for
	 *
	 * @var array<int, array{int, int}> userId => [global modSeq, modSeq of the user]
	 */
	private array $highestModSeqForUser = [];

	/**
	 * The user to calculate a per user JMAP state for. Null when the state is global: without a user (CLI) and for admins,
	 * who see all changes.
	 *
	 * @return int|null
	 */
	public static function getUserIdForUserState(): ?int
	{
		$authState = go()->getAuthState();
		$userId = $authState?->getUserId();
		if(!$userId || $authState->isAdmin()) {
			return null;
		}

		return (int) $userId;
	}

	/**
	 * The highest modSeq of the changes that the current user can see. It only changes when something changed in an ACL
	 * the user has read access to, so clients don't fetch changes that aren't there for them.
	 *
	 * It uses the same ACL filter as {@see \go\core\acl\model\AclEntity::getEntityChangesQuery()}. Without a user and for
	 * admins it returns {@see getHighestModSeq()}.
	 *
	 * Every SSE connection checks the state after a change, and so does every JMAP request, so this runs often for every
	 * connected user. A user can read many ACLs, for example 20,000 calendars. To keep it cheap:
	 *
	 * - The result is kept in the process and in APCu, so all processes of the user share it.
	 * - After a push it only looks at the ACLs that changed since the global modSeq of the previous result.
	 * - Without a previous result it walks the changed ACLs from new to old until it finds one the user can read.
	 *
	 * @return int
	 */
	public function getHighestModSeqForUser(): int
	{
		$userId = self::getUserIdForUserState();
		if($userId === null) {
			return $this->getHighestModSeq();
		}

		// Nothing changed for anyone while the global modSeq is the same. This also clears the value after a push and
		// after clearCache().
		$global = $this->getHighestModSeq();
		$previous = $this->highestModSeqForUser[$userId] ?? null;
		if(isset($previous) && $previous[0] === $global) {
			return $previous[1];
		}

		// Another process of the user may have a newer result
		$cacheKey = self::userStateCacheEnabled() ? $this->userStateCacheKey($userId) : null;
		if(isset($cacheKey)) {
			$cached = apcu_fetch($cacheKey, $success);
			if($success && (!isset($previous) || $cached[0] > $previous[0])) {
				$previous = $cached;
			}
		}

		if(isset($previous) && $previous[0] === $global) {
			$this->highestModSeqForUser[$userId] = $previous;
			return $previous[1];
		}

		self::$modSeqQueries++;

		// A lower global modSeq means the sync state was reset, so the previous result is no longer valid
		$modSeq = isset($previous) && $previous[0] < $global
			? $this->getChangedModSeqForUser($userId, $previous[0], $global)
			: null;

		if(isset($modSeq)) {
			// Losing access to an ACL doesn't lower the state. The state is a point up to which the client has all changes
			// it can see, so a higher value up to the global modSeq is valid too.
			$modSeq = max($previous[1], $modSeq);
		} else {
			$modSeq = $this->findLatestModSeqForUser($userId, $global) ?? $this->getAllAclsModSeqForUser($global);
		}

		$this->highestModSeqForUser[$userId] = [$global, $modSeq];
		if(isset($cacheKey)) {
			apcu_store($cacheKey, [$global, $modSeq], 3600);
		}

		return $modSeq;
	}

	/**
	 * The per user state can be shared between processes. CLI processes have their own APCu cache, if it's enabled.
	 */
	private static function userStateCacheEnabled(): bool
	{
		return function_exists('apcu_enabled') && apcu_enabled();
	}

	/**
	 * APCu key for the result of {@see getHighestModSeqForUser()}: [global modSeq, modSeq of the user]
	 */
	private function userStateCacheKey(int $userId): string
	{
		return go()->getConfig()['db_name'] . '_acl_user_modseq_' . $this->id . '_' . $userId;
	}

	/**
	 * Above this number of changed ACLs {@see getChangedModSeqForUser()} gives up and the state is calculated without the
	 * previous result.
	 */
	const MAX_CHANGED_ACLS = 1000;

	/**
	 * Number of ACLs per query of {@see findLatestModSeqForUser()}
	 */
	private static int $aclWalkBatchSize = 500;

	/**
	 * Maximum number of queries of {@see findLatestModSeqForUser()} before it gives up
	 */
	const MAX_ACL_WALK_BATCHES = 4;

	/**
	 * The highest modSeq of the ACLs that changed after $since that the user can read.
	 *
	 * @param int $userId
	 * @param int $since The global modSeq of the previous check
	 * @param int $global The current global modSeq
	 * @return int|null 0 when the user can't see any of the changes, null when too many ACLs changed
	 */
	private function getChangedModSeqForUser(int $userId, int $since, int $global): ?int
	{
		// Uses the index on entityTypeId and modSeq
		$changed = (new Query())
			->select('aclId, modSeq')
			->from('core_acl_modseq')
			->where('entityTypeId', '=', $this->id)
			->andWhere('modSeq', '>', $since)
			->andWhere('modSeq', '<=', $global)
			->limit(self::MAX_CHANGED_ACLS + 1)
			->fetchMode(PDO::FETCH_KEY_PAIR)
			->all();

		if(count($changed) > self::MAX_CHANGED_ACLS) {
			return null;
		}

		return $this->getHighestVisibleModSeq($userId, $changed);
	}

	/**
	 * Walks the ACLs from the last change back and returns the modSeq of the first one the user can read.
	 *
	 * A user that can read many ACLs, like everyone's calendars, usually finds one in the first batch. A user that can
	 * read only a few ACLs may not, then it gives up after {@see MAX_ACL_WALK_BATCHES}.
	 *
	 * @param int $userId
	 * @param int $global The current global modSeq
	 * @return int|null null when it gave up
	 */
	private function findLatestModSeqForUser(int $userId, int $global): ?int
	{
		for($batch = 0; $batch < self::MAX_ACL_WALK_BATCHES; $batch++) {
			// Uses the index on entityTypeId and modSeq backwards. Rows newer than the global modSeq are from a push that
			// committed after it was read. Leave them for the next check, which looks at the rows after this global modSeq.
			$acls = (new Query())
				->select('aclId, modSeq')
				->from('core_acl_modseq')
				->where('entityTypeId', '=', $this->id)
				->andWhere('modSeq', '<=', $global)
				// aclId makes the order the same in every batch, for ACLs with the same modSeq
				->orderBy(['modSeq' => 'DESC', 'aclId' => 'DESC'])
				->limit(self::$aclWalkBatchSize)
				->offset($batch * self::$aclWalkBatchSize)
				->fetchMode(PDO::FETCH_KEY_PAIR)
				->all();

			// The batches are in order of modSeq, so the first one the user can read has the highest
			$modSeq = $this->getHighestVisibleModSeq($userId, $acls);
			if($modSeq > 0 || count($acls) < self::$aclWalkBatchSize) {
				return $modSeq;
			}
		}

		return null;
	}

	/**
	 * The highest modSeq of all ACLs the user can read. The cost of this query grows with the number of ACLs of the
	 * user, so it's only used when {@see findLatestModSeqForUser()} gives up, which is for users with few ACLs.
	 *
	 * @param int $global The current global modSeq
	 * @return int
	 */
	private function getAllAclsModSeqForUser(int $global): int
	{
		// Rows newer than the global modSeq are from a push that committed after it was read. Leave them for the next
		// check, which looks at the rows after this global modSeq.
		$query = (new Query())
			->selectSingleValue('MAX(am.modSeq)')
			->from('core_acl_modseq', 'am')
			->where('am.entityTypeId', '=', $this->id)
			->andWhere('am.modSeq', '<=', $global);
		Acl::applyToQuery($query, 'am.aclId', $this->getStateAclLevel());

		return (int) $query->single();
	}

	/**
	 * The permission level a user needs on an ACL for its changes, see {@see AclEntity::getChangesAclLevel()}
	 *
	 * @return int
	 */
	private function getStateAclLevel(): int
	{
		return is_a($this->className, AclEntity::class, true)
			? $this->className::getChangesAclLevel()
			: Acl::LEVEL_READ;
	}

	/**
	 * The highest modSeq of the given ACLs that the user can read.
	 *
	 * It doesn't join the ACLs of the user in one query. The optimizer estimates the number of ACLs of a user from index
	 * statistics, which can be far too low, and would then look up every ACL of the user instead of the given ones. With
	 * constant lists it counts the rows in the index.
	 *
	 * @param int $userId
	 * @param array<int, int> $aclModSeqs aclId => modSeq
	 * @return int 0 when the user can't read any of them
	 */
	private function getHighestVisibleModSeq(int $userId, array $aclModSeqs): int
	{
		if(empty($aclModSeqs)) {
			return 0;
		}

		$groupIds = (new Query())
			->selectSingleValue('groupId')
			->from('core_user_group')
			->where('userId', '=', $userId)
			->all();

		if(empty($groupIds)) {
			return 0;
		}

		// The same rule as Acl::applyToQuery(), but on core_acl_group itself with both lists, so it looks up the primary key
		// (aclId, groupId). In a subquery the optimizer may scan the index on level, which matches almost every row.
		$visible = (new Query())
			->selectSingleValue('aclId')
			->distinct()
			->from('core_acl_group')
			->where('aclId', 'IN', array_keys($aclModSeqs))
			->andWhere('groupId', 'IN', $groupIds)
			->andWhere('level', '>=', $this->getStateAclLevel())
			->all();

		$modSeq = 0;
		foreach($visible as $aclId) {
			$modSeq = max($modSeq, (int) $aclModSeqs[$aclId]);
		}

		return $modSeq;
	}

	/**
	 * Clear cached modseqs.
	 *
	 * Calling this function is needed when the request is running for a long time and multiple increments are possible.
	 * For example when sending newsletters on a CLI script.
	 *
	 * @return $this
	 */
	public function clearCache(): EntityType
	{
		$this->highestModSeq = null;
		$this->highestUserModSeq = null;

		return $this;
	}


	/**
	 * Creates a short name based on the class name.
	 *
	 * This is used to generate response name.
	 *
	 * eg. class go\modules\community\notes\model\Note becomes just "note"
	 *
	 * @param $cls
	 * @return string
	 */
	private static function classNameToShortName($cls): string
	{
		return substr($cls, strrpos($cls, '\\') + 1);
	}
	public function __wakeup()
	{
		$this->clearCache();
		// a value from the cache is from another process and user, and would be the base of the incremental query
		$this->highestModSeqForUser = [];
	}

	/**
	 * Find all registered.
	 *
	 * @return static[]
	 * @throws Exception
	 */
	public static function findAll(Query|null $query = null): array
	{
		if(!isset($query)) {
			return array_values(static::getCache()['models']);
		}

		$records = $query
			->select('e.id')
			->from('core_entity', 'e')
			->join('core_module', 'm', 'm.id = e.moduleId')
			->all();

		$i = [];
		foreach($records as $record) {
			try {
				$et = self::findById($record['id']);
				$i[] = $et;
			}
			catch(Exception $e) {
				go()->debug("Invalid entity in db with id ". $record['id']);
				go()->debug($e);
			}
		}

		return $i;
	}

	private static function findFromDb(): array
	{
		$records = go()->getDbConnection()
			->select('e.*, m.name AS moduleName, m.package AS modulePackage, m.enabled')
			->from('core_entity', 'e')
			->join('core_module', 'm', 'm.id = e.moduleId')
//						->where(['m.enabled' => true])
			->all();

		$i = [];
		foreach($records as $record) {
			$type = static::fromRecord($record);
			$cls = $type->getClassName();
			try {
				if (!class_exists($cls) || (!is_a($cls, Entity::class, true) && !is_a($cls, ActiveRecord::class, true))) {
					go()->warn('Entity class "' . $cls . '" in database but it is not found on disk!');
					continue;
				}
			} catch(Exception $e) {
				go()->warn('Entity class "' . $cls . '" in database but there was an error loading it: ' . $e->getMessage());
				continue;
			}
			$i[] = $type;
		}

		return $i;
	}


//	/**
//	 * Keep this in a private var for SSE.
//	 * We disable the memory in the go()->getCache() to keep memory low. But we do need tne EntityType instances to
//	 * remain singletons.
//	 * @var array|null
//	 */
//	private static array|null $cache = null;

	/**
	 * @return array
	 */
	private static function getCache() :array {

		$cache = go()->getCache()->get('entity-types');

		if($cache === null) {
			$cache = [
				'id' => [],
				'name' => [],
				'models' => self::findFromDb()
			];

			for($i = 0, $c = count($cache['models']); $i < $c; $i++) {
				/** @var self $t */
				$t = $cache['models'][$i];
				$cache['id'][$t->getId()] = $i;
				$cache['name'][$t->getName()] = $i;
			}
			if(!go()->getInstaller()->isInProgress()) {
				go()->getCache()->set('entity-types', $cache);
			}
		}

		return $cache;
	}


	/**
	 * Find by db id
	 *
	 * @param int $id
	 * @return static
	 * @throws Exception
	 */
	public static function findById(int $id) : static {

		$c = self::getCache();
		if(!isset($c['id'][$id]) || !isset($c['models'][$c['id'][$id]])) {
			throw new Exception("Entity type with id $id not found");
		}
		return $c['models'][$c['id'][$id]];
	}

	/**
	 * Find by client API name
	 *
	 * @param string $name
	 * @return static
	 * @throws Exception
	 */
	public static function findByName(string $name) : static {

		$c = self::getCache();
		if(!isset($c['name'][$name]) || !isset($c['models'][$c['name'][$name]])) {
			throw new Exception("Entity type with name $name not found");
		}
		return $c['models'][$c['name'][$name]];
	}

	/**
	 * Check if entity exists
	 *
	 * @param string $name
	 * @return bool
	 */
	public static function existsByName(string $name) : bool {
		$c = self::getCache();

		return isset($c['name'][$name]) && isset($c['models'][$c['name'][$name]]);
	}

	/**
	 * Convert array of entity names to ids
	 *
	 * @param string[] $names eg ['Contact', 'Note']
	 * @return int[] eg. [1,2]
	 * @throws Exception
	 */
	public static function namesToIds(array $names): array
	{
		return array_map(function($name) {
			$e = static::findByName($name);
			if(!$e) {
				throw new Exception("Entity '$name'  not found");
			}
			return $e->getId();
		}, $names);
	}


	private static function fromRecord($record): EntityType
	{
		$e = new static;
		$e->id = $record['id'];
		$e->name = $record['name'];
		$e->clientName = $record['clientName'];
		$e->moduleId = $record['moduleId'];
		$e->highestModSeq = (int) $record['highestModSeq'];
		$e->defaultAclId = $record['defaultAclId'] ?? null; // in the upgrade situation this column is not there yet.
		$e->enabled = $record['enabled'];

		if (isset($record['modulePackage'])) {
			if($record['modulePackage'] == 'core') {

				switch($e->name) {
					case "Blob":
						$e->className = Blob::class;
						Break;

					case "Method":
						$e->className = Method::class;
						Break;

					default:
						$e->className = 'go\\core\\model\\' . ucfirst($e->name);
						if (!class_exists($e->className) || !is_a($e->className, Entity::class, true)) {
							$e->className = 'GO\\Base\\Model\\' . ucfirst($e->name);
						}
				}
			} else {
				$e->className = 'go\\modules\\' . $record['modulePackage'] . '\\' . $record['moduleName'] . '\\model\\' . ucfirst($e->name);
			}
		} else {
			$e->className = 'GO\\' . ucfirst($record['moduleName']) . '\\Model\\' . ucfirst($e->name);
		}

		return $e;
	}

	/**
	 * Register multiple changes for JMAP
	 *
	 * This function increments the entity type's modSeq so the JMAP sync API
	 * can detect this change for clients.
	 *
	 * It writes the changes into the 'core_change' table.
	 *
	 * @param Query|array $changedEntities A query object or an array that provides "entityId", "aclId" and "destroyed"
	 * in this order. When using an array you may also provide a list of entity ID's. In that case it's assumed that these
	 * entites have no ACL and are not destroyed but modified.
	 * @return bool
	 * @throws Exception
	 */
	public function changes($changedEntities): bool
	{
		if(!jmap\Entity::$trackChanges) {
			return true;
		}

		$maxChanges = 10000;

		if(!is_array($changedEntities)) {
			//we have to select now because later these id's are gone from the db
			$changedEntities = $changedEntities
				->limit(++$maxChanges)
				->fetchMode(PDO::FETCH_ASSOC)
				->all();
		}

		if(empty($changedEntities)) {
			return true;
		}

		if(count($changedEntities) == $maxChanges) {
			// if there are more than the max resync the entity
			$this->resetSyncState();
			return true;
		}

		if(!is_array($changedEntities[0])) {
			// array of id's. What about acl here?
			foreach($changedEntities as $entityId) {
				$this->queueChange($entityId);
			}
		} else{
			if(count($changedEntities[0]) != 3) {
				throw new InvalidArgumentException("Invalid array given");
			}

			foreach($changedEntities as $r) {
				//query results may pass associative arrays but they must be in the correct order
				$r = array_values($r);
				$this->queueChange($r[0], $r[1], $r[2]);
			}
		}


		return true;
	}

	/**
	 * Register a change for JMAP
	 *
	 * This function increments the entity type's modSeq so the JMAP sync API
	 * can detect this change for clients.
	 *
	 * It writes the changes into the 'core_change' table.
	 *
	 * It also writes user specific changes 'core_user_change' table ({@see \go\core\orm\Mapping::addUserTable()).
	 *
	 * @param Entity $entity
	 * @param bool $isDeleted
	 */
	public function change(Entity $entity, bool $isDeleted = false) {
		if(!jmap\Entity::$trackChanges) {
			return;
		}

		$this->queueChange($entity->id(), $entity->findAclId(), $isDeleted);
	}

	/**
	 *
	 * @param int|string $entityId
	 * @param int|null $aclId
	 * @param bool $destroyed
	 * @return void
	 */
	private function queueChange($entityId, ?int $aclId = null, bool $destroyed = false) {

		$id = $this->getId();

		if(!isset(self::$changes[$id])) {
			self::$changes[$id] = [];
		}

		if(!isset(self::$changes[$id][$entityId])) {
			self::$changes[$id][$entityId] = [
				'entityId' => $entityId,
				'aclId' => $aclId,
				'destroyed' => $destroyed
			];
		} else{
			if($destroyed) {
				self::$changes[$id][$entityId]['destroyed'] = true;
			}

			if($aclId) {
				self::$changes[$id][$entityId]['aclId'] = $aclId;
			}
		}
	}

	private static array $changes = [];

	private static ?array $changesSnapshot = null;


	public function undoChanges() : void {
		$id = $this->getId();
		self::$changes[$id] = [];
	}

	/**
	 * Remembers the currently queued changes so they can be restored with
	 * {@see rollbackChanges()} if the database transaction that is about to
	 * start gets rolled back.
	 *
	 * Only one snapshot is kept because {@see \go\core\db\Connection} only
	 * takes it when a top level (non-nested) transaction starts. Nested
	 * transactions don't have real savepoints so they can't roll back
	 * independently anyway.
	 *
	 * @return void
	 */
	public static function snapshotChanges() : void {
		self::$changesSnapshot = self::$changes;
	}

	/**
	 * Discards changes queued since the last {@see snapshotChanges()} call.
	 *
	 * Called when a top level database transaction is rolled back. At that
	 * point nothing that happened during that transaction is persisted, so
	 * any queued JMAP change from it (including ones queued by nested
	 * entities that appeared to "commit" at an inner transaction level) is
	 * no longer valid and must not be written to core_change.
	 *
	 * @return void
	 */
	public static function rollbackChanges() : void {
		if(self::$changesSnapshot !== null) {
			self::$changes = self::$changesSnapshot;
			self::$changesSnapshot = null;
		}
	}

	/**
	 * Discards the snapshot taken by {@see snapshotChanges()} without
	 * restoring it. Called when a top level transaction commits successfully.
	 *
	 * @return void
	 */
	public static function discardChangesSnapshot() : void {
		self::$changesSnapshot = null;
	}


	/**
	 * Push changes to the database
	 *
	 * When changes are made to entities they are queued. Calling push() will write
	 * them all to the database. When {@see App} is destructed it will also call this method.
	 * {@see EntityController} calls it in defaultSet() so it can return the new state.
	 * We do it like this so these entries are written outside of transactions. Otherwise
	 * this will lead to concurrency problems with deadlocks in mysql.
	 *
	 * @param int $minChanges Only do it if there are more changes than this number
	 * @return void
	 * @throws Exception
	 */
	public static function push(int $minChanges = 1) {

		if(count(self::$changes) < $minChanges) {
			// the user modseq was written and committed already
			self::invalidateUserModSeqs();
			return;
		}

		//db transaction caused deadlocks
		if(!Lock::exists("jmap-set-lock")) {
			$l = new Lock("jmap-set-lock");
			if (!$l->lock()) {
				throw new Exception("Could not obtain lock");
			}
		}

		go()->getDbConnection()->beginTransaction();
		$changedEntities = self::pushRecords();
		go()->getDbConnection()->commit();

		self::invalidateUserModSeqs();

		foreach($changedEntities as $changedEntity) {
			PushDispatcher::incStateCounter($changedEntity);
		}

		if(isset($l)) {
			$l->unlock();
		}
	}

	private static function pushRecords(): array
	{

		if(empty(self::$changes)) {
			return [];
		}

		$changedEntities = [];
		$now = new DateTime();

		foreach(self::$changes as $entityTypeId => $changes) {
			if(empty($changes)) {
				continue;
			}

			// Insert per entity type, and keep everything for this type -
			// including nextModSeq() - inside the try, so a bad row (eg. an
			// aclId that no longer exists) for one entity type can't abort
			// the loop and discard the sync log of unrelated entity types
			// that are batched in the same push. This assumes a failed insert
			// (eg. a FK violation) doesn't invalidate the whole transaction,
			// which holds for InnoDB/MariaDB but not for a deadlock/lock
			// timeout, which aborts the whole transaction server side.
			try {
				$type = self::findById($entityTypeId);

				$modSeq = $type->nextModSeq();

				$typeChanges = array_values(array_map(function($change) use($modSeq, $now, $entityTypeId) {
					$change['createdAt'] = $now;
					$change['modSeq'] = $modSeq;
					$change['entityTypeId'] = $entityTypeId;
					return $change;
				}, $changes));

				go()->debug("Pushing " . count($typeChanges). " JMAP sync changes for " . $type->getName());

				foreach(self::splitRecords($typeChanges) as $chunk) {
					$stmt = go()->getDbConnection()->insert('core_change', $chunk);
					$stmt->execute();
				}

				// during an upgrade the table may not exist yet
				self::ignoreMissingSchema(fn() => $type->storeAclModSeqs(array_column($typeChanges, 'aclId'), $modSeq));

				$changedEntities[] = $type->getName();
			} catch(Throwable $e) {
				ErrorHandler::logException($e);
				go()->warn("Failed to push JMAP sync changes for entity type " . $entityTypeId . ": " . $e->getMessage());
			}

			//Notify SSE that there's a change
		}

		self::$changes = [];

		return $changedEntities;
	}

	/**
	 * Stores the modSeq of a push for every ACL that had a change. {@see getHighestModSeqForUser()} uses it to give every
	 * user a state that only changes when something changed that the user can see.
	 *
	 * Only ACL entities use it. Changes without an ACL are skipped: users that aren't admins can't see them in /changes.
	 *
	 * @param array $aclIds The aclId of each change, may contain null and duplicates
	 * @param int $modSeq The modSeq of the push
	 */
	private function storeAclModSeqs(array $aclIds, int $modSeq): void
	{
		if(!is_a($this->className, AclEntity::class, true)) {
			return;
		}

		$aclIds = array_unique(array_filter($aclIds));
		if(empty($aclIds)) {
			return;
		}
		// the same order in every push, so concurrent pushes lock the rows in the same order
		sort($aclIds);

		$records = array_map(fn($aclId) => [
			'entityTypeId' => $this->id,
			'aclId' => (int) $aclId,
			'modSeq' => $modSeq
		], $aclIds);

		foreach(array_chunk($records, 1000) as $chunk) {
			go()->getDbConnection()->insert(
				'core_acl_modseq',
				$chunk,
				[],
				// a concurrent push, for example on another database node, may have written a higher modSeq already
				['modSeq' => new Expression('GREATEST(modSeq, VALUES(modSeq))')]
			)->execute();
		}
	}

	private static function splitRecords(array $allChanges) : array {
		// mysql limit
		$maxPlaceHolders = 1000;

		if(empty($allChanges)) {
			return [];
		}

		$colCount = count($allChanges[0]);
		$maxRecords = floor($maxPlaceHolders / $colCount);

		return array_chunk($allChanges, $maxRecords);
	}

	/**
	 * Resets the sync state causing all clients to resync this entity
	 *
	 * @return void
	 */
	public function resetSyncState() : void {
		$this->clearCache();

		go()->getDbConnection()
			->update(
				"core_entity",
				['highestModSeq' => 0],
				Query::normalize(["id" => $this->id])
					->tableAlias('entity')
			)->execute(); //mod seq is a global integer that is incremented on any entity update

		go()->getDbConnection()
			->delete(
				"core_change",
				['entityTypeId' => $this->id]
			)
			->execute();

		self::resetUserStateData($this->id);

		go()->getCache()->delete('entity-types');
	}

	/**
	 * Resets the data for the per user JMAP state of one or all entity types, together with their modSeq: the modSeqs per
	 * ACL and the modSeq up to which the garbage collector removed changes. Otherwise the state of a user could be higher
	 * than the state of the entity type, or a new state could be rejected as too old.
	 *
	 * @param int|null $entityTypeId Null for all entity types
	 */
	private static function resetUserStateData(?int $entityTypeId = null): void
	{
		$where = isset($entityTypeId) ? ['entityTypeId' => $entityTypeId] : null;
		self::ignoreMissingSchema(fn() => go()->getDbConnection()->delete("core_acl_modseq", $where)->execute());

		$where = isset($entityTypeId) ? ['id' => $entityTypeId] : null;
		self::ignoreMissingSchema(fn() => go()->getDbConnection()->update("core_entity", ['changesGcModSeq' => 0], $where)->execute());
	}

	/**
	 * Runs a query that may fail during an upgrade, because an update that runs before the table or column is created can
	 * reset the sync state.
	 *
	 * @param callable $query
	 */
	private static function ignoreMissingSchema(callable $query): void
	{
		try {
			$query();
		} catch (DbException|PDOException $e) {
			$pdoException = $e instanceof DbException ? $e->getPrevious() : $e;
			// 42S02: table doesn't exist, 42S22: column doesn't exist
			if (!$pdoException instanceof PDOException || !in_array($pdoException->getCode(), ['42S02', '42S22'], true)) {
				throw $e;
			}
		}
	}

	/**
	 * Resets all entity state so all clients must resync data.
	 */
	public static function resetAllSyncState() {
		//reset all mod seqs
		go()->getDbConnection()->update('core_entity', ['highestModSeq' => 0])->execute();

		// use delete and not truncate to keep transactions
		go()->getDbConnection()->exec("DELETE FROM core_change");
		go()->getDbConnection()->exec("DELETE FROM core_change_user");
		go()->getDbConnection()->exec("DELETE FROM core_acl_group_changes");
		self::resetUserStateData();

		go()->getCache()->delete('entity-types');
	}

	/**
	 * Checks if a saved entity needs changes for the JMAP API with change() and userChange()
	 *
	 * @param Entity $entity
	 * @param bool $force
	 * @throws SaveException
	 */
	public function checkChange(Entity $entity, bool $force = false) {

		$modifiedPropnames = array_keys($entity->getModified());
		/** @noinspection PhpPossiblePolymorphicInvocationInspection */
		$userPropNames = $entity->getUserProperties();

		$entityModified = !empty(array_diff($modifiedPropnames, $userPropNames));
		$userPropsModified = !empty(array_intersect($userPropNames, $modifiedPropnames));

		if($force || $entityModified) {
			$this->change($entity);
		}

		if($userPropsModified) {
			$this->userChange($entity);
		}
	}

	private function userChange(Entity $entity) {
		$data = [
			'modSeq' => $this->nextUserModSeq(),
			'entityTypeId' => $this->id,
			'entityId' => $entity->id(),
			'userId' => go()->getUserId()
		];

		$stmt = go()->getDbConnection()->replace('core_change_user', $data);
		$stmt->execute();
	}

	private function userModSeqCacheKey(): string
	{
		return go()->getConfig()['db_name'] . '_sse_usermodseq_' . $this->id . '_' . go()->getUserId();
	}

	private static function invalidateUserModSeqs(): void
	{
		foreach(self::$dirtyUserModSeqs as $key) {
			apcu_inc($key . '_g');
		}
		self::$dirtyUserModSeqs = [];
	}

	/**
	 * Get the modSeq for the user specific properties.
	 *
	 * @return int
	 * @throws PDOException
	 */
	public function getHighestUserModSeq() : int {
		if(!isset($this->highestUserModSeq)) {

			// Cached value is only valid when it was stored with the current generation. The generation is incremented
			// when the user modseq is changed (see nextUserModSeq() and push()).
			$valueKey = null;
			if(self::$sharedModSeqCache) {
				$base = $this->userModSeqCacheKey();
				$valueKey = $base . '_v';
				$generation = (int) apcu_fetch($base . '_g');
				$cached = apcu_fetch($valueKey, $success);
				if($success && $cached[0] === $generation) {
					return $this->highestUserModSeq = $cached[1];
				}
			}

			self::$modSeqQueries++;

			// create reusable statement
			$stmt = go()->getDbConnection()->getCachedStatment("highestUserModSeqStmt");

			if(!$stmt) {
				$stmt = (new Query())
					->selectSingleValue("highestModSeq")
					->from("core_change_user_modseq")
					->where('entityTypeId = :entityTypeId AND userId = :userId')
					->createStatement();

				go()->getDbConnection()->cacheStatement("highestUserModSeqStmt", $stmt);
			}

			$stmt->bindValue(':entityTypeId', $this->id);
			$stmt->bindValue(':userId', go()->getUserId());
			$stmt->execute();

			go()->debug("Modseqquery for ". go()->getUserId());

			$this->highestUserModSeq = $stmt->fetch() ?: 0;

			if($valueKey !== null) {
				apcu_store($valueKey, [$generation, $this->highestUserModSeq], 3600);
			}
		}
		return $this->highestUserModSeq;
	}


	/**
	 * Get the modification sequence
	 *
	 * @return int
	 * @throws PDOException
	 */
	public function nextModSeq() : int {

		$stmt = go()->getDbConnection()
			->update(
				"core_entity",
				'highestModSeq = LAST_INSERT_ID(highestModSeq  +  1)',
				Query::normalize(["id" => $this->id])->tableAlias('entity')
			);

		// on deadlocks retry 10 times
		for($i = 10; $i > -1; $i--) {
			try {
				$stmt->execute(); //mod seq is a global integer that is incremented on any entity update
				break;
			} catch (PDOException $e) {

				if($i == 0) {
					throw $e;
				}
			}
		}

		$modSeq = go()->getDbConnection()
			->query("SELECT LAST_INSERT_ID()")
			->fetch(PDO::FETCH_COLUMN, 0);

		go()->debug($this->name . " New modseq increased to $modSeq");

		$this->highestModSeq = $modSeq;

		return $modSeq;
	}

	/**
	 * Get the modification sequence
	 *
	 * @return int
	 * @throws PDOException
	 */
	public function nextUserModSeq() : int {

		// Upsert: the row may not exist yet. LAST_INSERT_ID(expr) must be evaluated on both paths,
		// otherwise LAST_INSERT_ID() returns a stale value from earlier on the connection.
		$stmt = go()->getDbConnection()->insert(
			"core_change_user_modseq",
			[
				"userId" => go()->getUserId(),
				"entityTypeId" => $this->id,
				"highestModSeq" => new Expression("LAST_INSERT_ID(1)")
			],
			[],
			["highestModSeq" => new Expression("LAST_INSERT_ID(highestModSeq + 1)")]
		);

		// on deadlocks retry 10 times
		for($i = 10; $i > -1; $i--) {
			try {
				$stmt->execute(); //mod seq is a global integer that is incremented on any entity update
				break;
			} catch (PDOException $e) {

				if($i == 0) {
					throw $e;
				}
			}
		}


		$modSeq = go()->getDbConnection()
			->query("SELECT LAST_INSERT_ID()")
			->fetch(PDO::FETCH_COLUMN, 0);

		go()->debug($this->name . " New user modseq increased to $modSeq");

		$this->highestUserModSeq = $modSeq;

		if(function_exists('apcu_inc') && apcu_enabled()) {
			// invalidate now and again after the commit in push()
			$key = $this->userModSeqCacheKey();
			self::$dirtyUserModSeqs[$key] = $key;
			apcu_inc($key . '_g');
		}

		return $modSeq;
	}

	/**
	 * @return Acl
	 * @throws SaveException
	 * @throws Exception
	 */
	private function createAcl(): Acl
	{
		$acl = new Acl();
		$acl->usedIn = 'core_entity.defaultAclId';
		$acl->entityTypeId = $this->id;
		$acl->ownedBy = 1;
		if(!$acl->save()) {
			throw new SaveException($acl);
		}

		return $acl;
	}

	/**
	 * @throws SaveException|Exception
	 */
	public static function checkDatabase(): void
	{

		$all = static::findAll();

		foreach($all as $type) {

			if($type->isAclOwner()) {
				$defaultAclId = $type->getDefaultAclId();
				if (!$defaultAclId) {
					return;
				}
				$acl = Acl::findById($defaultAclId);

				$acl->usedIn = 'core_entity.defaultAclId';
				$acl->entityTypeId = $type->id;
				$acl->ownedBy = 1;
				if (!$acl->save()) {
					throw new SaveException($acl);
				}
			} else{
				if($type->defaultAclId) {
					$type->defaultAclId = null;
					go()->getDbConnection()->update('core_entity',
						['defaultAclId' => null], ['id' => $type->getId()])
						->execute();

				}
			}
		}
	}

	/**
	 * Get ACL id of ACL that holds default permissions
	 *
	 * @return int|null
	 * @throws Exception
	 */
	public function getDefaultAclId(): ?int
	{
		if(!$this->isAclOwner()) {
			return null;
		}

		if(!isset($this->defaultAclId)) {

			go()->getDbConnection()->beginTransaction();

			$acl = $this->createAcl();

			go()->getDbConnection()->update('core_entity', ['defaultAclId' => $acl->id], ['id' => $this->getId()])->execute();

			go()->getDbConnection()->commit();

			$this->defaultAclId = $acl->id;
		}

		return $this->defaultAclId;
	}

	/**
	 * Returns true when this entity type holds an ACL id for permissions.
	 *
	 * @return bool
	 */
	public function isAclOwner(): bool
	{
		$cls = $this->getClassName();
		/** @noinspection PhpPossiblePolymorphicInvocationInspection */
		return $cls != Search::class &&
			(
				is_subclass_of($cls, AclOwnerEntity::class) ||
				(is_subclass_of($cls, ActiveRecord::class) && $cls::model()->aclField() && (!$cls::model()->isJoinedAclField || $cls == Folder::class))
			);
	}

	/**
	 * Returns true if this entity supports custom fields
	 *
	 * @return bool
	 */
	public function supportsCustomFields(): bool
	{
		return method_exists($this->getClassName(), "getCustomFields");
	}

	/**
	 * Returns true if the entity supports a files folder.
	 *
	 * @return bool
	 */
	public function supportsFiles(): bool
	{
		$cls = $this->getClassName();
		return property_exists($cls, 'filesFolderId') || (is_a($cls, ActiveRecord::class, true) && $cls::model()->hasFiles());
	}

	/**
	 * Returns an array with group ID as key and permission level as value.
	 *
	 * @return array|null eg. ["2" => 50, "3" => 10]
	 * @throws Exception
	 */
	public function getDefaultAcl(): ?array
	{

		$defaultAclId = $this->getDefaultAclId();
		if(!$defaultAclId) {
			return null;
		}
		$a = Acl::findById($defaultAclId);
		$acl = [];
		foreach($a->groups as $group) {
			$acl[$group->groupId] = $group->level;
		}

		return empty($acl) ? null : $acl;
	}

	/**
	 *
	 * @param $acl
	 * @return bool
	 * @throws SaveException
	 * @throws Exception
	 * @example
	 *
	 * You can manually set the default for a group like this:
	 *
	 * ```
	 * Calendar::entityType()->setDefaultAcl([Group::ID_INTERNAL => Acl::LEVEL_WRITE]);
	 * ```
	 */
	public function setDefaultAcl($acl): bool
	{
		$defaultAclId = $this->getDefaultAclId();
		if(!$defaultAclId) {
			throw new Exception("Entity '".$this->name."' does not support a default ACL");
		}
		$a = Acl::findById($defaultAclId);
		foreach($acl as $groupId => $level) {
			$a->addGroup($groupId, $level);
		}
		return $a->save();
	}

	/**
	 * @throws Exception
	 */
	public function toArray(array|null $properties = null): array
	{
		return [
			"name" => $this->getName(),
			"isAclOwner" => $this->isAclOwner(),
			"defaultAcl" => $this->getDefaultAcl(),
			"supportsCustomFields" => $this->supportsCustomFields(),
			"supportsFiles" => $this->supportsFiles()
		];
	}

	public function offsetExists(mixed $offset): bool
	{
		// the only patchable property is the default ACL
		return $offset == 'defaultAcl';
	}

	public function offsetGet(mixed $offset): mixed
	{
		return $offset == "defaultAcl" ? $this->getDefaultAcl() : null;
	}

	public function offsetSet(mixed $offset, mixed $value): void
	{
		if($offset == "defaultAcl") {
			$this->setDefaultAcl($value);
		}
	}

	public function offsetUnset(mixed $offset): void
	{

	}
}
