<?php

namespace go\core\jmap;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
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
	private $config;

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
		$this->config = go()->getConfig()['perUserJmapState'];
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		if ($this->noteBookIds) {
			NoteBook::delete(['id' => $this->noteBookIds]);
			EntityType::push();
		}
		$this->setPerUserState($this->config);
		go()->setAuthState($this->authState);
	}

	private function setPerUserState(bool $on): void
	{
		$c = go()->getConfig();
		$c['perUserJmapState'] = $on;
		go()->setConfig($c);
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

	private function addNote(NoteBook $noteBook): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$note = new Note();
		$note->noteBookId = $noteBook->id;
		$note->name = uniqid('note');
		$note->content = '<p>state</p>';
		$this->assertTrue($note->save());
		EntityType::push();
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

	public function testSwitchOffGivesGlobalState(): void
	{
		$book = $this->noteBookFor(self::$user2);
		$this->addNote($book);

		$this->setPerUserState(false);
		$this->stateOf(self::$user1);

		$this->assertSame(Note::getGlobalState(), Note::getState());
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
		// must not query more than the global state does
		$perUser = $queriesOf();
		$this->setPerUserState(false);
		$global = $queriesOf();
		$this->setPerUserState(true);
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
}
