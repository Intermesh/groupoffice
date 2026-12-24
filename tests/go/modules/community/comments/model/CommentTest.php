<?php
namespace go\modules\community\comments\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\comments\controller\Comment as CommentController;
use go\modules\community\tasks\model\Task;
use go\modules\community\tasks\model\TaskList;
use PHPUnit\Framework\TestCase;

/**
 * Comments in a section, like the private notes and drafts of a support ticket, are only for users who may change the
 * entity. A user who may only read it, like the customer of a ticket, only gets the comments without a section.
 */
class CommentTest extends TestCase
{
	private $authState;
	private static User $reader;
	private static User $writer;
	private static User $outsider;
	private static TaskList $taskList;
	private static Task $task;
	private static Comment $public;
	private static Comment $private;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$reader = self::createUser('commentreader');
			self::$writer = self::createUser('commentwriter');
			self::$outsider = self::createUser('commentoutsider');

			self::$taskList = new TaskList();
			self::$taskList->name = uniqid('comments');
			self::$taskList->setAcl([
				Group::ID_INTERNAL => null,
				Group::ID_EVERYONE => null,
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ,
				self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE
			]);
			self::assertTrue(self::$taskList->save(), self::$taskList->getValidationErrorsAsString());

			self::$task = new Task();
			self::$task->tasklistId = self::$taskList->id;
			self::$task->title = 'Task with comments';
			self::assertTrue(self::$task->save(), self::$task->getValidationErrorsAsString());

			self::$public = self::createComment(null, 'Public reply');
			self::$private = self::createComment('private', 'Private note');
		} catch (\Throwable $e) {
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
		if (isset(self::$task->id)) {
			Comment::delete(['entityId' => self::$task->id, 'entityTypeId' => Task::entityType()->getId()]);
		}
		if (isset(self::$taskList->id)) {
			TaskList::delete(['id' => self::$taskList->id]);
		}
		$ids = [];
		foreach (['reader', 'writer', 'outsider'] as $prop) {
			if (isset(self::$$prop)) {
				$ids[] = self::$$prop->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
		go()->setAuthState($authState);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private static function createComment(?string $section, string $text): Comment
	{
		$comment = new Comment();
		$comment->setEntity(self::$task);
		$comment->section = $section;
		$comment->text = $text;
		self::assertTrue($comment->save(), $comment->getValidationErrorsAsString());
		return $comment;
	}

	private function get(int $userId, array $ids): \ArrayObject
	{
		go()->setAuthState(new TemporaryState($userId));
		return (new CommentController())->get(['ids' => $ids]);
	}

	private function query(int $userId, array $filter): array
	{
		go()->setAuthState(new TemporaryState($userId));
		$result = (new CommentController())->query(['filter' => $filter, 'calculateTotal' => true]);
		$this->assertEquals(count($result['ids']), $result['total']);
		return $result['ids'];
	}

	/**
	 * Comment/query must not reveal that an item has comments, or how many, to users who can't read them
	 */
	public function testQueryOnlyReturnsReadableComments(): void
	{
		$filter = ['entity' => 'Task', 'entityId' => self::$task->id];

		$this->assertEquals([], $this->query(self::$outsider->id, $filter));
		$this->assertEquals([], $this->query(self::$outsider->id, $filter + ['section' => 'private']));
		$this->assertNotContains(self::$public->id, $this->query(self::$outsider->id, []));

		$this->assertEquals([self::$public->id], $this->query(self::$reader->id, $filter));
		$this->assertEquals([], $this->query(self::$reader->id, $filter + ['section' => 'private']));

		$this->assertEquals([self::$public->id], $this->query(self::$writer->id, $filter));
		$this->assertEquals([self::$private->id], $this->query(self::$writer->id, $filter + ['section' => 'private']));

		$this->assertEquals([self::$private->id], $this->query(User::ID_SUPER_ADMIN, $filter + ['section' => 'private']));
	}

	/**
	 * A client can pass the "permissionLevel" filter itself and combine filters with OR
	 */
	public function testQueryPermissionCannotBeBypassedWithFilter(): void
	{
		$filter = ['entity' => 'Task', 'entityId' => self::$task->id];

		foreach ([0, 1, 5] as $level) {
			$this->assertEquals([], $this->query(self::$outsider->id, $filter + ['permissionLevel' => $level]));
			$this->assertEquals([], $this->query(self::$reader->id, $filter + ['permissionLevel' => $level, 'section' => 'private']));
		}

		$this->assertEquals([], $this->query(self::$outsider->id, [
			'operator' => 'OR',
			'conditions' => [$filter, $filter + ['permissionLevel' => Acl::LEVEL_READ]]
		]));
	}

	/**
	 * Only the permissions of the entity type in the filter are checked, but not when other types can match too
	 */
	public function testQueryWithEntityFilterInOperators(): void
	{
		$task = ['entity' => 'Task'];
		$id = ['entityId' => self::$task->id];
		$and = fn(array ...$conditions) => ['operator' => 'AND', 'conditions' => $conditions];

		// How GOUI combines the filters of a store
		$this->assertEquals([self::$public->id], $this->query(self::$reader->id, $and($task, $id)));
		$this->assertEquals([self::$public->id], $this->query(self::$reader->id, $and($id, $and($task))));
		$this->assertEquals([], $this->query(self::$outsider->id, $and($task, $id)));

		foreach ([['OR', [['entity' => 'Note'], $task]], ['NOT', [['entity' => 'Note']]]] as [$operator, $conditions]) {
			$filter = $and(['operator' => $operator, 'conditions' => $conditions], $id);
			$this->assertEquals([self::$public->id], $this->query(self::$reader->id, $filter), $operator);
			$this->assertEquals([], $this->query(self::$outsider->id, $filter), $operator);
		}
	}

	/**
	 * Comment/get without ids uses the same permissions
	 */
	public function testGetAllOnlyReturnsReadableComments(): void
	{
		go()->setAuthState(new TemporaryState(self::$outsider->id));
		$ids = array_column((new CommentController())->get(['ids' => null])['list'], 'id');
		$this->assertNotContains(self::$public->id, $ids);

		go()->setAuthState(new TemporaryState(self::$reader->id));
		$ids = array_column((new CommentController())->get(['ids' => null])['list'], 'id');
		$this->assertContains(self::$public->id, $ids);
		$this->assertNotContains(self::$private->id, $ids);
	}

	public function testReaderOnlyGetsCommentsWithoutSection(): void
	{
		$result = $this->get(self::$reader->id, [self::$public->id, self::$private->id]);

		$this->assertEquals([self::$public->id], array_column($result['list'], 'id'));
		$this->assertEquals([self::$private->id], $result['notFound']);
	}

	public function testWriterGetsCommentsInSections(): void
	{
		$result = $this->get(self::$writer->id, [self::$public->id, self::$private->id]);

		$this->assertEqualsCanonicalizing([self::$public->id, self::$private->id], array_column($result['list'], 'id'));
		$this->assertEmpty($result['notFound']);
	}

	private function queryComments(int $userId, array $filter): array
	{
		go()->setAuthState(new TemporaryState($userId));
		$result = (new CommentController())->query([
			'filter' => ['entity' => 'Task', 'entityId' => self::$task->id] + $filter
		]);
		return $result['ids'];
	}

	/**
	 * Without a section filter only the comments without a section are found. A support ticket shows all sections in one
	 * thread with a list of sections that includes null.
	 */
	public function testSectionFilter(): void
	{
		$this->assertEquals([self::$public->id], $this->queryComments(self::$writer->id, []));
		$this->assertEquals([self::$private->id], $this->queryComments(self::$writer->id, ['section' => 'private']));
		$this->assertEqualsCanonicalizing([self::$public->id, self::$private->id],
			$this->queryComments(self::$writer->id, ['section' => [null, 'private', Comment::SECTION_DRAFT]]));
	}

	private function queryTasks(int $userId, array $filter): array
	{
		go()->setAuthState(new TemporaryState($userId));
		$result = (new \go\modules\community\tasks\controller\Task())->query([
			'filter' => ['tasklistId' => self::$taskList->id] + $filter
		]);
		return $result['ids'];
	}

	/**
	 * The "comment" filter of an entity must not reveal the text of comments the user can't read
	 */
	public function testCommentFilterOnlySearchesReadableComments(): void
	{
		$this->assertEquals([self::$task->id], $this->queryTasks(self::$reader->id, ['comment' => '%Public reply%']));
		$this->assertEquals([], $this->queryTasks(self::$reader->id, ['comment' => '%Private note%']));
		$this->assertEquals([self::$task->id], $this->queryTasks(self::$writer->id, ['comment' => '%Private note%']));
	}

	public function testCommentedAtOnlyUsesReadableComments(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$later = self::createComment('private', 'Later private note');
		$later->date = new \go\core\util\DateTime('+1 day');
		$this->assertTrue($later->save());
		go()->setAuthState($authState);

		try {
			$filter = ['commentedAt' => '>' . (new \DateTime('+12 hours'))->format('Y-m-d H:i:s')];
			$this->assertEquals([], $this->queryTasks(self::$reader->id, $filter));
			$this->assertEquals([self::$task->id], $this->queryTasks(self::$writer->id, $filter));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Comment::delete(['id' => $later->id]);
		}
	}

	public function testReaderCannotCreateCommentInSection(): void
	{
		go()->setAuthState(new TemporaryState(self::$reader->id));
		$entity = ['entity' => 'Task', 'entityId' => self::$task->id, 'text' => 'From the reader'];
		$result = (new CommentController())->set(['create' => [
			'private' => $entity + ['section' => 'private'],
			'public' => $entity
		]]);

		$this->assertArrayHasKey('private', $result['notCreated']);
		$this->assertArrayHasKey('public', $result['created']);

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		Comment::delete(['id' => $result['created']['public']['id']]);
	}

	/**
	 * A draft isn't added to the entity until it's posted, so it doesn't change the status of a ticket. Posting it sets
	 * its date.
	 */
	public function testDraftIsAddedWhenPosted(): void
	{
		$authState = go()->getAuthState();
		$alerts = \go\core\model\Alert::$enabled;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\go\core\model\Alert::$enabled = true;

		$task = new Task();
		$task->tasklistId = self::$taskList->id;
		$task->title = 'Task with a draft';
		$task->setProgress('completed');
		$this->assertTrue($task->save(), $task->getValidationErrorsAsString());

		try {
			$draft = new Comment();
			$draft->setEntity($task);
			$draft->section = Comment::SECTION_DRAFT;
			$draft->text = 'Draft reply';
			$draft->date = new \go\core\util\DateTime('-1 day');
			$this->assertTrue($draft->save(), $draft->getValidationErrorsAsString());
			$this->assertFalse($draft->isPosted());

			$this->assertEquals('completed', Task::findById($task->id)->getProgress(), 'A draft must not change the task');

			$draft = Comment::findById($draft->id);
			$draft->section = null;
			$this->assertTrue($draft->isPosted());
			$this->assertTrue($draft->save(), $draft->getValidationErrorsAsString());

			$this->assertEquals('needs-action', Task::findById($task->id)->getProgress(), 'Posting the draft adds it');
			$this->assertGreaterThan(new \DateTime('-1 hour'), Comment::findById($draft->id)->date);
		} finally {
			\go\core\model\Alert::$enabled = $alerts;
			Comment::delete(['entityId' => $task->id, 'entityTypeId' => Task::entityType()->getId()]);
			Task::delete(['id' => $task->id]);
			go()->setAuthState($authState);
		}
	}

	private function createDraft(string $text): Comment
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			return self::createComment(Comment::SECTION_DRAFT, $text);
		} finally {
			go()->setAuthState($authState);
		}
	}

	private function set(int $userId, array $params): \ArrayObject
	{
		go()->setAuthState(new TemporaryState($userId));
		return (new CommentController())->set($params);
	}

	/**
	 * Everyone with write access to the entity may edit and send a draft of someone else. It's then posted on behalf
	 * of the user who sends it.
	 */
	public function testWriterMayEditAndSendDraftOfOthers(): void
	{
		$draft = $this->createDraft('Draft of the admin');
		try {
			$result = $this->set(self::$writer->id, ['update' => [$draft->id => ['text' => 'Edited draft']]]);
			$this->assertArrayHasKey($draft->id, $result['updated'], 'The writer may edit the draft');

			$result = $this->set(self::$writer->id, ['update' => [$draft->id => ['section' => null]]]);
			$this->assertArrayHasKey($draft->id, $result['updated'], 'The writer may send the draft');

			$posted = Comment::findById($draft->id);
			$this->assertNull($posted->section);
			$this->assertEquals('Edited draft', $posted->text);
			$this->assertEquals(self::$writer->id, $posted->createdBy, 'The draft is sent on behalf of the sender');

			$result = $this->set(self::$writer->id, ['update' => [$draft->id => ['text' => 'Changed after sending']]]);
			$this->assertArrayHasKey($draft->id, $result['updated'], 'The sender owns the comment now');
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Comment::delete(['id' => $draft->id]);
		}
	}

	public function testWriterMayDeleteDraftOfOthers(): void
	{
		$draft = $this->createDraft('Draft to delete');
		try {
			$result = $this->set(self::$writer->id, ['destroy' => [$draft->id]]);
			$this->assertEquals([$draft->id], $result['destroyed']);
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Comment::delete(['id' => $draft->id]);
		}
	}

	/**
	 * The guard: a user who may only read the entity can't change, send or delete a draft, and a writer still can't
	 * change other comments of others
	 */
	public function testReaderMayNotChangeDraftAndWriterNotOtherComments(): void
	{
		$draft = $this->createDraft('Draft the reader may not send');
		try {
			$result = $this->set(self::$reader->id, [
				'update' => [$draft->id => ['section' => null]],
				'destroy' => [$draft->id]
			]);
			$this->assertArrayHasKey($draft->id, $result['notUpdated']);
			$this->assertArrayHasKey($draft->id, $result['notDestroyed']);

			$result = $this->set(self::$writer->id, [
				'update' => [
					self::$public->id => ['text' => 'Changed by the writer'],
					self::$private->id => ['section' => Comment::SECTION_DRAFT]
				],
				'destroy' => [self::$public->id]
			]);
			$this->assertArrayHasKey(self::$public->id, $result['notUpdated']);
			$this->assertArrayHasKey(self::$private->id, $result['notUpdated'], 'Making a comment a draft gives no access');
			$this->assertArrayHasKey(self::$public->id, $result['notDestroyed']);

			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			$this->assertEquals(Comment::SECTION_DRAFT, Comment::findById($draft->id)->section);
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Comment::delete(['id' => $draft->id]);
		}
	}

	/**
	 * A comment on an item of a module that is gone, like a module of an older version, must not stop rebuilding the
	 * search cache #38444
	 */
	public function testRebuildSearchWithCommentOfUnavailableEntityType(): void
	{
		$db = go()->getDbConnection();
		$this->assertTrue($db->insert('core_entity', [
			'name' => uniqid('GoneEntity'),
			'moduleId' => Comment::entityType()->getModuleId()
		])->execute());
		$entityTypeId = (int) $db->getPDO()->lastInsertId();
		try {
			$this->assertTrue($db->insert('comments_comment', [
				'createdAt' => new \DateTime(),
				'date' => new \DateTime(),
				'entityId' => 1,
				'entityTypeId' => $entityTypeId,
				'text' => 'Comment of a gone module'
			])->execute());
			$commentId = (int) $db->getPDO()->lastInsertId();

			// Two buffers, because the rebuild flushes one
			ob_start();
			ob_start();
			try {
				Comment::rebuildSearchForEntity();
			} finally {
				ob_end_clean();
				ob_end_clean();
			}

			$comment = Comment::findById($commentId);
			$this->assertNull($comment->findEntity());
			$this->assertSame((string) $commentId, $comment->title());

			go()->setAuthState(new TemporaryState(self::$writer->id));
			$this->assertSame(0, $comment->getPermissionLevel(), "Without the item a user has no permission on the comment");
		} finally {
			// Deletes the comment too
			$db->delete('core_entity', ['id' => $entityTypeId])->execute();
		}
	}

	/**
	 * sanitizeHtml() removes scripts and event handlers. Text that only mentions a script, like pasted code, is saved.
	 */
	public function testTextIsSanitizedAndTextAboutScriptsIsAllowed(): void
	{
		$result = $this->set(self::$writer->id, ['create' => [
			'code' => ['entity' => 'Task', 'entityId' => self::$task->id,
				'text' => 'Use &lt;script&gt; in the head. Set javascript: false'],
			'xss' => ['entity' => 'Task', 'entityId' => self::$task->id,
				'text' => '<p>Hi</p><img src=x onerror=alert(1)><script>alert(2)</script><a href="javascript:alert(3)">x</a>']
		]]);

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$this->assertArrayHasKey('code', $result['created'], json_encode($result['notCreated'] ?? null));
			$this->assertEquals('Use &lt;script&gt; in the head. Set javascript: false',
				Comment::findById($result['created']['code']['id'])->text);

			$this->assertArrayHasKey('xss', $result['created'], json_encode($result['notCreated'] ?? null));
			$text = Comment::findById($result['created']['xss']['id'])->text;
			$this->assertStringContainsString('<p>Hi</p>', $text);
			$this->assertStringNotContainsStringIgnoringCase('onerror', $text);
			$this->assertStringNotContainsStringIgnoringCase('<script', $text);
			$this->assertStringNotContainsStringIgnoringCase('javascript:', $text);

			// The validateXSS property that switched a check off is gone, so a client can't set it
			$this->assertArrayNotHasKey('validateXSS', Comment::getApiProperties());
		} finally {
			Comment::delete(['id' => array_column($result['created'] ?? [], 'id')]);
		}
	}
}
