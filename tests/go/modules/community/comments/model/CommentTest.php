<?php
namespace go\modules\community\comments\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\comments\controller\Comment as CommentController;
use go\modules\community\tasks\model\Task;
use go\modules\community\tasks\model\TaskList;
use GO\Files\Model\Folder;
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
	 * Models of the old framework, like files and projects, use the ACL of their search record
	 */
	public function testQueryCommentsOfOldFrameworkModel(): void
	{
		$home = null;
		$comment = null;
		try {
			$this->actAs(self::$writer->id);
			$home = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$writer->id));
			$name = uniqid('comments') . '.txt';
			file_put_contents($home->fsFolder->path() . '/' . $name, 'content');
			$file = $home->addFile($name);

			$comment = new Comment();
			$comment->setEntity($file);
			$comment->text = 'Comment on a file';
			$this->assertTrue($comment->save(), $comment->getValidationErrorsAsString());

			$filter = ['entity' => 'File', 'entityId' => $file->id];
			$this->assertEquals([$comment->id], $this->query(self::$writer->id, $filter));
			$this->assertEquals([], $this->query(self::$outsider->id, $filter));
			$this->assertEquals([$comment->id], $this->query(User::ID_SUPER_ADMIN, $filter));
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
			if (isset($comment->id)) {
				Comment::delete(['id' => $comment->id]);
			}
			if ($home) {
				$home->delete(true);
			}
		}
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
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
}
