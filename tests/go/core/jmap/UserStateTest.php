<?php

namespace go\core\jmap;

use go\core\auth\TemporaryState;
use go\core\cron\GarbageCollection;
use go\core\db\Query;
use go\core\jmap\exception\CannotCalculateChanges;
use go\core\model\Acl;
use go\core\model\PushDispatcher;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The JMAP state of ACL entities is per user. It only changes when something changed that the user can see.
 */
class UserStateTest extends TestCase
{
	private static User $user1;
	private static User $user2;

	private $authState;

	/** @var int[] */
	private array $noteBookIds = [];

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$user1 = self::newUser();
			self::$user2 = self::newUser();
		} catch (Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$ids = [];
		foreach (['user1', 'user2'] as $prop) {
			if (isset(self::$$prop)) {
				$ids[] = self::$$prop->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
		go()->setAuthState($authState);
	}

	private static function newUser(): User
	{
		$name = uniqid('stateuser');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));

		return $user;
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		// the entity type instance is shared by all tests in this process: don't leave a previous check of a test behind
		$this->forgetPreviousChecks();
		(new \ReflectionProperty(EntityType::class, 'aclWalkBatchSize'))->setValue(null, 500);
		$this->actAs(User::ID_SUPER_ADMIN);
		if ($this->noteBookIds) {
			NoteBook::delete(['id' => $this->noteBookIds]);
			EntityType::push();
		}
		go()->setAuthState($this->authState);
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/**
	 * A note book that only the given user may read and write
	 */
	private function noteBookFor(User $user): NoteBook
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$noteBook = new NoteBook();
		$noteBook->name = uniqid('statebook');
		$noteBook->setAcl([$user->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
		$this->assertTrue($noteBook->save());
		EntityType::push();
		$this->noteBookIds[] = $noteBook->id;

		return $noteBook;
	}

	private function addNote(NoteBook $noteBook): int
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$note = new Note();
		$note->noteBookId = $noteBook->id;
		$note->name = uniqid('note');
		$note->content = '<p>state</p>';
		$this->assertTrue($note->save());
		EntityType::push();

		return $note->id;
	}

	/**
	 * Replaces the entity modSeq in a state
	 */
	private function withModSeq(string $state, int $modSeq): string
	{
		$parts = explode(':', $state);
		$parts[1] = $modSeq;
		return implode(':', $parts);
	}

	private function entityModSeq(string $state): int
	{
		return (int) explode(':', $state)[1];
	}

	/**
	 * The state of a user, like a new request: the in memory modSeqs are cleared
	 */
	private function stateOf(User|int $user): string
	{
		$this->actAs(is_int($user) ? $user : $user->id);
		Note::entityType()->clearCache();
		Acl::entityType()->clearCache();

		return Note::getState();
	}

	/**
	 * Removes the results of previous checks in this process and in APCu, which other processes share
	 */
	private function forgetPreviousChecks(): void
	{
		$type = Note::entityType();
		(new \ReflectionProperty(EntityType::class, 'highestModSeqForUser'))->setValue($type, []);
		(new \ReflectionProperty(Acl::class, 'highestModSeqForUser'))->setValue(null, []);
		if(function_exists('apcu_enabled') && apcu_enabled()) {
			$key = new \ReflectionMethod(EntityType::class, 'userStateCacheKey');
			foreach([self::$user1, self::$user2] as $user) {
				apcu_delete($key->invoke($type, $user->id));
				apcu_delete(go()->getConfig()['db_name'] . '_acl_user_state_' . $user->id);
			}
		}
	}

	/**
	 * The ACL part of the state of a user, calculated without the result of a previous check
	 */
	private function freshAclPartOf(User $user): int
	{
		$this->forgetPreviousChecks();
		$this->actAs($user->id);
		Acl::entityType()->clearCache();

		return Acl::getHighestModSeqForUser();
	}

	/**
	 * The ACL part as the join over all permission changes of the groups of the user calculates it
	 */
	private function aclPartFromAllChanges(User $user): int
	{
		return (int) (new Query())
			->selectSingleValue('MAX(agc.modSeq)')
			->from('core_acl_group_changes', 'agc')
			->join('core_user_group', 'ugc', 'agc.groupId = ugc.groupId')
			->where('ugc.userId', '=', $user->id)
			->single();
	}

	private function shareWith(NoteBook $book, User ...$users): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$book = NoteBook::findById($book->id);
		$acl = [];
		foreach($users as $user) {
			$acl[$user->getPersonalGroup()->id] = Acl::LEVEL_READ;
		}
		$book->setAcl($acl);
		$this->assertTrue($book->save());
		EntityType::push();
	}

	public function testAclPartIsTheLastPermissionChangeOfTheGroupsOfTheUser(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$this->shareWith($book, self::$user1, self::$user2);

		foreach([self::$user1, self::$user2] as $user) {
			$this->assertSame($this->aclPartFromAllChanges($user), $this->freshAclPartOf($user));
		}
		$this->assertSame(Acl::entityType()->getHighestModSeq(), $this->freshAclPartOf(self::$user2));
	}

	public function testOtherProcessUsesTheSharedAclPart(): void
	{
		if(!function_exists('apcu_enabled') || !apcu_enabled()) {
			$this->markTestSkipped('APCu is not enabled for the CLI, run with -d apc.enable_cli=1');
		}

		$this->shareWith($this->noteBookFor(self::$user1), self::$user1, self::$user2);
		$aclPart = $this->freshAclPartOf(self::$user2);

		// a new process of the same user: the global modSeq is queried, but not the ACL part of the user
		(new \ReflectionProperty(Acl::class, 'highestModSeqForUser'))->setValue(null, []);
		Acl::entityType()->clearCache();
		Acl::entityType()->getHighestModSeq();
		$queries = EntityType::$modSeqQueries;
		$this->assertSame($aclPart, Acl::getHighestModSeqForUser());
		$this->assertSame($queries, EntityType::$modSeqQueries, 'The ACL part of the other process wasn\'t used');

		// a permission change of user 2 changes the global modSeq, so the shared value isn't used anymore
		$book = $this->noteBookFor(self::$user1);
		$this->shareWith($book, self::$user1, self::$user2);
		(new \ReflectionProperty(Acl::class, 'highestModSeqForUser'))->setValue(null, []);
		$this->actAs(self::$user2->id);
		Acl::entityType()->clearCache();
		$this->assertGreaterThan($aclPart, Acl::getHighestModSeqForUser());
	}

	public function testLegacyPermissionChangeIsCommittedWithItsModSeq(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$aclPart = $this->freshAclPartOf(self::$user2);

		$this->actAs(User::ID_SUPER_ADMIN);
		$acl = \GO\Base\Model\Acl::model()->findByPk($book->findAclId());
		$this->assertTrue($acl->addGroup(self::$user2->getPersonalGroup()->id, \GO\Base\Model\Acl::READ_PERMISSION));
		$this->assertFalse(go()->getDbConnection()->inTransaction(), 'The transaction of the change log wasn\'t closed');

		$afterGrant = $this->freshAclPartOf(self::$user2);
		$this->assertGreaterThan($aclPart, $afterGrant);
		$this->assertSame(Acl::entityType()->getHighestModSeq(), $afterGrant);

		$this->actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue($acl->removeGroup(self::$user2->getPersonalGroup()->id));
		$this->assertFalse(go()->getDbConnection()->inTransaction());
		$this->assertGreaterThan($afterGrant, $this->freshAclPartOf(self::$user2));
	}

	/**
	 * The state of a user calculated without the result of a previous check
	 */
	private function fullStateOf(User $user): string
	{
		$this->forgetPreviousChecks();

		return $this->stateOf($user);
	}

	/**
	 * Sets the result of a previous check in this process, as [global modSeq, modSeq of the user]
	 */
	private function setPreviousCheck(User $user, int $global, int $modSeq): void
	{
		$this->forgetPreviousChecks();
		(new \ReflectionProperty(EntityType::class, 'highestModSeqForUser'))
			->setValue(Note::entityType(), [$user->id => [$global, $modSeq]]);
	}

	/**
	 * The highest modSeq of the ACLs the user can read, with the query on all ACLs of the user
	 */
	private function modSeqOfAllAcls(User $user): int
	{
		$this->actAs($user->id);
		$type = Note::entityType();
		return (new \ReflectionMethod(EntityType::class, 'getAllAclsModSeqForUser'))->invoke($type, $type->getHighestModSeq());
	}

	public function testOtherProcessUsesTheSharedState(): void
	{
		if(!function_exists('apcu_enabled') || !apcu_enabled()) {
			$this->markTestSkipped('APCu is not enabled for the CLI, run with -d apc.enable_cli=1');
		}

		$book = $this->noteBookFor(self::$user1);
		$this->addNote($book);
		$state = $this->fullStateOf(self::$user1);

		// The same process: only the global modSeqs are queried
		$queries = EntityType::$modSeqQueries;
		$this->stateOf(self::$user1);
		$sameProcess = EntityType::$modSeqQueries - $queries;

		// a new process of the same user, like another browser tab, doesn't query the state of the user either
		(new \ReflectionProperty(EntityType::class, 'highestModSeqForUser'))->setValue(Note::entityType(), []);
		$queries = EntityType::$modSeqQueries;
		$this->assertSame($state, $this->stateOf(self::$user1));
		$this->assertSame($sameProcess, EntityType::$modSeqQueries - $queries, 'The state of the other process wasn\'t used');

		// after a push it continues from the shared state
		$this->addNote($book);
		(new \ReflectionProperty(EntityType::class, 'highestModSeqForUser'))->setValue(Note::entityType(), []);
		$incremental = $this->stateOf(self::$user1);
		$this->assertNotSame($state, $incremental);
		$this->assertSame($this->fullStateOf(self::$user1), $incremental);
	}

	public function testFirstStateWalksPastAclsTheUserCantRead(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$this->addNote($book1);
		$expected = Note::entityType()->getHighestModSeq();

		// newer changes in two ACLs user 1 can't read, with one ACL per batch
		$this->addNote($this->noteBookFor(self::$user2));
		$this->addNote($this->noteBookFor(self::$user2));
		(new \ReflectionProperty(EntityType::class, 'aclWalkBatchSize'))->setValue(null, 1);

		$this->assertSame($expected, $this->entityModSeq($this->fullStateOf(self::$user1)));
		$this->assertSame($expected, $this->modSeqOfAllAcls(self::$user1));
	}

	public function testFirstStateUsesAllAclsWhenTheWalkGivesUp(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$this->addNote($book1);
		$expected = Note::entityType()->getHighestModSeq();

		// more newer ACLs that user 1 can't read than the walk looks at
		for($i = 0; $i <= EntityType::MAX_ACL_WALK_BATCHES; $i++) {
			$this->addNote($this->noteBookFor(self::$user2));
		}
		(new \ReflectionProperty(EntityType::class, 'aclWalkBatchSize'))->setValue(null, 1);

		$this->assertSame($expected, $this->entityModSeq($this->fullStateOf(self::$user1)));
	}

	public function testFirstStateIgnoresTheLastChangesWhenTheUserCantReadThem(): void
	{
		$this->addNote($this->noteBookFor(self::$user2));
		$global = Note::entityType()->getHighestModSeq();

		$modSeq = $this->entityModSeq($this->fullStateOf(self::$user1));
		$this->assertLessThan($global, $modSeq);
		$this->assertSame($this->modSeqOfAllAcls(self::$user1), $modSeq);
	}

	public function testIncrementalStateIsTheSameAsTheFullState(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$book2 = $this->noteBookFor(self::$user2);

		// like an SSE connection: the process keeps the result of the previous check
		$this->stateOf(self::$user1);
		$queries = EntityType::$modSeqQueries;
		$this->addNote($book2);
		$incremental = $this->stateOf(self::$user1);
		$this->assertGreaterThan($queries, EntityType::$modSeqQueries, 'The state wasn\'t checked again after a push');
		$this->assertSame($this->fullStateOf(self::$user1), $incremental);

		$this->stateOf(self::$user1);
		$this->addNote($book1);
		$this->addNote($book2);
		$incremental = $this->stateOf(self::$user1);
		$this->assertSame($this->fullStateOf(self::$user1), $incremental);
	}

	public function testIncrementalStateOnlyReadsAclsChangedSinceThePreviousCheck(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$this->addNote($book1);
		$global = Note::entityType()->getHighestModSeq();
		$this->addNote($this->noteBookFor(self::$user2));

		// A previous check at the current global modSeq with a lower value than the change in book 1. The incremental
		// query doesn't read the ACL of book 1, which didn't change since, so it keeps that value.
		$this->setPreviousCheck(self::$user1, $global, 1);
		$this->assertSame(1, $this->entityModSeq($this->stateOf(self::$user1)));
	}

	public function testStateAfterResetOfTheSyncStateIsCalculatedFromAllAcls(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$this->addNote($book);
		$full = $this->fullStateOf(self::$user1);

		// a previous check at a higher global modSeq than the current one: the sync state was reset since
		$global = Note::entityType()->getHighestModSeq();
		$this->setPreviousCheck(self::$user1, $global + 1000, $global + 1000);
		$this->assertSame($full, $this->stateOf(self::$user1));
	}

	public function testStateIgnoresAclChangesNewerThanTheGlobalModSeq(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$this->addNote($book);
		$type = Note::entityType();
		$global = $type->getHighestModSeq();
		$where = ['entityTypeId' => $type->getId(), 'aclId' => $book->findAclId()];

		// a push that committed after this process read the global modSeq
		go()->getDbConnection()->update('core_acl_modseq', ['modSeq' => $global + 5], $where)->execute();
		try {
			$this->assertLessThanOrEqual($global, $this->entityModSeq($this->fullStateOf(self::$user1)));
		} finally {
			go()->getDbConnection()->update('core_acl_modseq', ['modSeq' => $global], $where)->execute();
		}
	}

	public function testChangeOnlyChangesStateOfUsersThatCanSeeIt(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$book2 = $this->noteBookFor(self::$user2);

		$user1Before = $this->stateOf(self::$user1);
		$user2Before = $this->stateOf(self::$user2);

		$this->addNote($book2);

		$this->assertSame($user1Before, $this->stateOf(self::$user1), 'A change user 1 can\'t see changed the state');
		$this->assertNotSame($user2Before, $this->stateOf(self::$user2));

		$this->addNote($book1);
		$this->assertNotSame($user1Before, $this->stateOf(self::$user1));
	}

	public function testAdminGetsGlobalState(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$this->addNote($book);

		$this->assertSame(Note::getGlobalState(), $this->stateOf(User::ID_SUPER_ADMIN));
	}

	public function testGlobalStateIsTheSameForEveryUser(): void
	{
		$book = $this->noteBookFor(self::$user2);
		$this->addNote($book);

		$this->stateOf(User::ID_SUPER_ADMIN);
		$admin = Note::getGlobalState();
		$this->stateOf(self::$user1);
		$this->assertSame($admin, Note::getGlobalState());
	}

	public function testStateIsQueriedOncePerGlobalChange(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$before = $this->stateOf(self::$user1);

		$queriesOf = function(): int {
			Note::entityType()->clearCache();
			Acl::entityType()->clearCache();
			$queries = EntityType::$modSeqQueries;
			Note::getState();
			Note::getState();
			return EntityType::$modSeqQueries - $queries;
		};

		// The global modSeqs didn't change, so after clearCache(), as SSE does before every check, the per user state
		// must not query more than the global state of the admin does
		$perUser = $queriesOf();
		$this->stateOf(User::ID_SUPER_ADMIN);
		$global = $queriesOf();
		$this->assertSame($global, $perUser);

		// a change makes the user state stale in the same process, like in an SSE connection
		$this->addNote($book);
		$this->actAs(self::$user1->id);
		Note::entityType()->clearCache();
		$this->assertNotSame($before, Note::getState());
	}

	public function testPermissionChangeOnlyChangesAclPartOfUsersInTheGroup(): void
	{
		$book = $this->noteBookFor(self::$user1);

		$aclPart = fn(User $user) => explode(':', $this->stateOf($user))[3];
		$user1Before = $aclPart(self::$user1);
		$user2Before = $aclPart(self::$user2);

		// give user 2 access too
		$this->actAs(User::ID_SUPER_ADMIN);
		$book = NoteBook::findById($book->id);
		$book->setAcl([
			self::$user1->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$user2->getPersonalGroup()->id => Acl::LEVEL_READ
		]);
		$this->assertTrue($book->save());
		EntityType::push();

		$this->assertSame($user1Before, $aclPart(self::$user1), 'A permission change for another group changed the state');
		$this->assertNotSame($user2Before, $aclPart(self::$user2));
	}

	public function testChangesForUserOnlyContainVisibleItems(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$book2 = $this->noteBookFor(self::$user2);
		$state = $this->stateOf(self::$user1);

		$this->addNote($book2);
		$this->addNote($book1);

		$this->stateOf(self::$user1);
		$changes = Note::getChanges($state, 100);

		$this->assertCount(1, $changes['changed']);
		$this->assertSame(Note::getState(), $changes['newState']);
		$this->assertFalse($changes['hasMoreChanges']);
	}

	/**
	 * The changes query only reads the ACLs that changed since the state, from core_acl_modseq. It must return the same
	 * entities as a filter on all ACLs the user can read, also for an ACL that was shared after its change, and none of
	 * an ACL the user can't read.
	 */
	public function testChangesQueryReturnsTheSameAsAFilterOnAllReadableAcls(): void
	{
		$startModSeq = Note::entityType()->getHighestModSeq();
		$bookStartModSeq = NoteBook::entityType()->getHighestModSeq();

		$ownBook = $this->noteBookFor(self::$user1);
		$otherBook = $this->noteBookFor(self::$user2);
		$sharedLaterBook = $this->noteBookFor(self::$user2);

		$ownNote = $this->addNote($ownBook);
		$otherNote = $this->addNote($otherBook);
		$sharedNote = $this->addNote($sharedLaterBook);
		$this->shareWith($sharedLaterBook, self::$user1, self::$user2);
		$ownNote2 = $this->addNote($ownBook);
		$this->addNote($otherBook);
		$this->actAs(User::ID_SUPER_ADMIN);
		Note::delete(['id' => $ownNote]);
		EntityType::push();

		$this->actAs(self::$user1->id);
		$notes = $this->assertChangesQueryMatchesTheAclFilter(Note::class, $startModSeq);
		$this->assertEquals([$ownNote => 1, $sharedNote => 0, $ownNote2 => 0], $notes);
		$this->assertArrayNotHasKey($otherNote, $notes);

		$books = $this->assertChangesQueryMatchesTheAclFilter(NoteBook::class, $bookStartModSeq);
		$this->assertEquals([$ownBook->id => 0, $sharedLaterBook->id => 0], $books);
	}

	/**
	 * Compares the changes query of an entity with a filter on all readable ACLs for every modSeq since the given one
	 *
	 * @param class-string<\go\core\acl\model\AclEntity> $cls
	 * @return array<int, int> The destroyed flag by entity ID of all changes since the given modSeq
	 */
	private function assertChangesQueryMatchesTheAclFilter(string $cls, int $startModSeq): array
	{
		$endModSeq = $cls::entityType()->getHighestModSeq();
		$this->assertGreaterThan($startModSeq, $endModSeq);

		$changesQuery = \Closure::bind(fn(int $since) => static::getEntityChangesQuery($since), null, $cls);
		for ($since = $startModSeq; $since <= $endModSeq; $since++) {
			$expected = (new Query)
				->select('entityId, max(destroyed) AS destroyed')
				->from('core_change', 'change')
				->groupBy(['entityId'])
				->where(['entityTypeId' => $cls::entityType()->getId()])
				->andWhere('modSeq', '>', $since);
			Acl::applyToQuery($expected, 'change.aclId', $cls::getChangesAclLevel());

			$this->assertEquals(
				$this->changeRows($expected),
				$this->changeRows($changesQuery($since)),
				"Changes of $cls since modSeq $since"
			);
		}

		return array_column($this->changeRows($changesQuery($startModSeq)), 'destroyed', 'entityId');
	}

	/**
	 * The rows of a changes query, sorted by entity ID
	 *
	 * @return array<array{entityId: int, destroyed: int}>
	 */
	private function changeRows(Query $query): array
	{
		$rows = array_map(fn($r) => ['entityId' => (int) $r['entityId'], 'destroyed' => (int) $r['destroyed']], $query->fetchMode(\PDO::FETCH_ASSOC)->all());
		usort($rows, fn($a, $b) => $a['entityId'] <=> $b['entityId']);

		return $rows;
	}

	public function testNextPageOfChangesUsesTheIntermediateState(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$state = $this->stateOf(self::$user1);

		$ids = [$this->addNote($book), $this->addNote($book), $this->addNote($book)];

		$this->stateOf(self::$user1);
		$page1 = Note::getChanges($state, 2);
		$this->assertCount(2, $page1['changed']);
		$this->assertTrue($page1['hasMoreChanges']);

		// the intermediate state needs the cache cleared prefix, or parseState() throws CannotCalculateChanges
		$page2 = Note::getChanges($page1['newState'], 2);
		$this->assertCount(1, $page2['changed']);
		$this->assertFalse($page2['hasMoreChanges']);
		$this->assertEqualsCanonicalizing($ids, array_merge($page1['changed'], $page2['changed']));
	}

	public function testNextPageOfPermissionChangesContinuesAfterAFullPageOfChanges(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$otherBook = $this->noteBookFor(self::$user2);
		$sharedId = $this->addNote($otherBook);
		// the state of user 1 is newer than the change of the shared note, so only the permission change brings it
		$this->addNote($book);
		$state = $this->stateOf(self::$user1);

		$ids = [$this->addNote($book), $this->addNote($book)];

		// user 1 gets access to the note that already was in the other book
		$this->actAs(User::ID_SUPER_ADMIN);
		$otherBook = NoteBook::findById($otherBook->id);
		$otherBook->setAcl([
			self::$user1->getPersonalGroup()->id => Acl::LEVEL_READ,
			self::$user2->getPersonalGroup()->id => Acl::LEVEL_WRITE
		]);
		$this->assertTrue($otherBook->save());
		EntityType::push();

		$this->stateOf(self::$user1);
		// the two notes fill the page, the permission change comes on the next page
		$page1 = Note::getChanges($state, 2);
		$this->assertEqualsCanonicalizing($ids, $page1['changed']);
		$this->assertTrue($page1['hasMoreChanges']);

		$page2 = Note::getChanges($page1['newState'], 2);
		$this->assertEquals([$sharedId], $page2['changed']);
		$this->assertFalse($page2['hasMoreChanges']);
	}

	public function testPagesOfEntityAndPermissionChangesEndWithEveryItem(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$otherBook = $this->noteBookFor(self::$user2);
		$ids = [$this->addNote($otherBook), $this->addNote($otherBook)];
		$this->addNote($book);
		$state = $this->stateOf(self::$user1);

		// user 1 gets access to both notes, and one of them changes too, so it is in the entity and the permission changes
		$this->actAs(User::ID_SUPER_ADMIN);
		$otherBook = NoteBook::findById($otherBook->id);
		$otherBook->setAcl([
			self::$user1->getPersonalGroup()->id => Acl::LEVEL_READ,
			self::$user2->getPersonalGroup()->id => Acl::LEVEL_WRITE
		]);
		$this->assertTrue($otherBook->save());
		$note = Note::findById($ids[0]);
		$note->name = 'changed';
		$this->assertTrue($note->save());
		EntityType::push();

		$this->stateOf(self::$user1);
		$changed = [];
		$newState = $state;
		for ($page = 0; $page < 5; $page++) {
			$changes = Note::getChanges($newState, 2);
			$changed = array_merge($changed, $changes['changed']);
			$newState = $changes['newState'];
			if (!$changes['hasMoreChanges']) {
				break;
			}
		}

		$this->assertFalse($changes['hasMoreChanges']);
		// Entity and permission changes both return the ids as strings
		$this->assertContainsOnlyString($changed);
		// The permission changes have no fixed order, so a note may come twice: check that the pages end with every note
		$this->assertEqualsCanonicalizing(array_map('strval', $ids), array_values(array_unique($changed)));
		$this->assertLessThanOrEqual(3, count($changed));
	}

	public function testStateNewerThanEntityTypeIsRejected(): void
	{
		$book = $this->noteBookFor(self::$user1);
		$this->addNote($book);
		$state = $this->stateOf(self::$user1);

		// for example a state from before resetSyncState(), which sets the modSeq of the entity type to 0
		$this->expectException(CannotCalculateChanges::class);
		Note::getChanges($this->withModSeq($state, Note::entityType()->getHighestModSeq() + 1000), 100);
	}

	public function testGarbageCollectedStateOfUser(): void
	{
		$type = Note::entityType();
		// the garbage collector can raise it for every entity type with old changes
		$gcModSeqsBefore = (new Query())->select('id, changesGcModSeq')->from('core_entity')
			->fetchMode(\PDO::FETCH_KEY_PAIR)->all();

		$book1 = $this->noteBookFor(self::$user1);
		$book2 = $this->noteBookFor(self::$user2);

		// A change before the one of user 1, so the older state below isn't 0 when this test runs first on a new
		// database. getChanges() doesn't check a state of 0: it is the state of a client that never saw a change.
		$this->addNote($book2);
		$this->addNote($book1);
		$state = $this->stateOf(self::$user1);
		$userModSeq = $this->entityModSeq($state);
		$this->assertGreaterThan(1, $userModSeq);

		// changes user 1 can't see come after it, so the state of user 1 stays at its last change
		$this->addNote($book2);
		$this->assertSame($state, $this->stateOf(self::$user1));

		try {
			// The garbage collector removes the change of the state of user 1, and the ones before it
			go()->getDbConnection()->update('core_change', ['createdAt' => new \DateTime('2000-01-01')],
				(new Query())->where('entityTypeId', '=', $type->getId())->andWhere('modSeq', '<=', $userModSeq))->execute();
			$gc = new GarbageCollection();
			(new \ReflectionMethod($gc, 'change'))->invoke($gc);

			// The changes after it are still there, so the state of the user is still valid
			$this->addNote($book1);
			$this->stateOf(self::$user1);
			$changes = Note::getChanges($state, 100);
			$this->assertCount(1, $changes['changed']);

			// an older state may have missed removed changes
			$this->expectException(CannotCalculateChanges::class);
			Note::getChanges($this->withModSeq($state, $userModSeq - 1), 100);
		} finally {
			foreach ($gcModSeqsBefore as $id => $gcModSeq) {
				go()->getDbConnection()->update('core_entity', ['changesGcModSeq' => $gcModSeq], ['id' => $id])->execute();
			}
		}
	}

	public function testStateOfUserWithoutRecentChangesIsValidAfterGarbageCollection(): void
	{
		$type = Note::entityType();
		$gcModSeqsBefore = (new Query())->select('id, changesGcModSeq')->from('core_entity')
			->fetchMode(\PDO::FETCH_KEY_PAIR)->all();

		$book1 = $this->noteBookFor(self::$user1);
		$book2 = $this->noteBookFor(self::$user2);

		$this->addNote($book2);
		$state = $this->stateOf(self::$user2);
		// changes user 2 can't see come after it
		$this->addNote($book1);
		$this->assertSame($state, $this->stateOf(self::$user2));

		try {
			// The garbage collector removes all changes, also the ones after the state of user 2
			go()->getDbConnection()->update('core_change', ['createdAt' => new \DateTime('2000-01-01')],
				(new Query())->where('entityTypeId', '=', $type->getId()))->execute();
			$gc = new GarbageCollection();
			(new \ReflectionMethod($gc, 'change'))->invoke($gc);
			$this->assertGreaterThan($this->entityModSeq($state), (int) (new Query())->selectSingleValue('changesGcModSeq')
				->from('core_entity')->where('id', '=', $type->getId())->single());

			// Another part of the state changed, so the client asks for changes. Nothing user 2 can see was removed.
			$parts = explode(':', $state);
			$parts[3] = 0;
			$this->stateOf(self::$user2);
			$changes = Note::getChanges(implode(':', $parts), 100);
			$this->assertSame($state, $changes['newState']);

			// After a change user 2 can see, removed changes may have been missed
			$this->addNote($book2);
			$this->stateOf(self::$user2);
			$this->expectException(CannotCalculateChanges::class);
			Note::getChanges($state, 100);
		} finally {
			foreach ($gcModSeqsBefore as $id => $gcModSeq) {
				go()->getDbConnection()->update('core_entity', ['changesGcModSeq' => $gcModSeq], ['id' => $id])->execute();
			}
		}
	}

	public function testSseOnlyPushesChangesTheUserCanSee(): void
	{
		$book1 = $this->noteBookFor(self::$user1);
		$book2 = $this->noteBookFor(self::$user2);

		$this->actAs(self::$user1->id);
		$dispatcher = new PushDispatcher(['Note']);
		// check the state on every call. The debounce with APCu is tested in PushDispatcherTest.
		(new \ReflectionProperty($dispatcher, 'apcuEnabled'))->setValue($dispatcher, false);
		EntityType::$sharedModSeqCache = false;
		$check = new \ReflectionMethod($dispatcher, 'checkChanges');
		$first = $check->invoke($dispatcher);

		$this->addNote($book2);
		$this->actAs(self::$user1->id);
		$this->assertSame($first, $check->invoke($dispatcher), 'SSE would push a change user 1 can\'t see');

		$this->addNote($book1);
		$this->actAs(self::$user1->id);
		$this->assertNotSame($first['Note'], $check->invoke($dispatcher)['Note']);
	}

	public function testSetAsUserReturnsNewStateWithItsOwnChange(): void
	{
		$book = $this->noteBookFor(self::$user1);

		// one process, like a JMAP request, without clearCache()
		$this->actAs(self::$user1->id);
		$controller = new \go\modules\community\notes\controller\Note();
		$result = $controller->set(['create' => ['new' => [
			'noteBookId' => $book->id,
			'name' => uniqid('note'),
			'content' => '<p>set</p>'
		]]])->getArray();

		$this->assertArrayHasKey('new', $result['created'] ?? [], json_encode($result['notCreated'] ?? null));
		$noteId = (string) $result['created']['new']['id'];
		$this->assertNotSame($result['oldState'], $result['newState']);

		$fromNew = $controller->changes(['sinceState' => $result['newState']])->getArray();
		$this->assertSame([], $fromNew['changed']);

		$fromOld = $controller->changes(['sinceState' => $result['oldState']])->getArray();
		$this->assertContains($noteId, array_map('strval', $fromOld['changed']));
	}
}
