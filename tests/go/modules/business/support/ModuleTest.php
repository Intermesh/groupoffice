<?php
namespace go\modules\business\support;

use go\core\auth\TemporaryState;
use go\core\mail\Mailer;
use go\core\model\Acl;
use go\core\model\Alert;
use go\core\model\Group;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\support\model\SupportList;
use go\modules\business\support\model\SupportTicket;
use go\modules\community\comments\controller\Comment as CommentController;
use go\modules\community\comments\model\Comment;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/ModuleTablesTrait.php';

/**
 * Replies of agents on a support ticket are e-mailed to the customer. Private notes and drafts are not, and the
 * customer can't read them. When sending is disabled, like for an AI assistant, a reply is refused so it can be saved
 * as a draft instead.
 */
class ModuleTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	private static User $customer;
	private static User $agent;
	private static User $apiUser;
	private static SupportList $list;
	/** @var string[] Tickets created by a test */
	private array $ticketIds = [];
	private static SupportTicket $ticket;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::installModuleTables('business', 'support', go()->getEnvironment()->getInstallPath() . '/go/modules/business/support/install/install.sql');

			self::$customer = self::createUser('supportcustomer');
			self::$agent = self::createUser('supportagent');
			self::$apiUser = self::createUser('supportapi');

			self::$list = new SupportList();
			self::$list->name = uniqid('support');
			self::$list->setAcl([
				Group::ID_INTERNAL => null,
				Group::ID_EVERYONE => null,
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$customer->getPersonalGroup()->id => SupportList::ACL_LEVEL_SUBMIT_AS_CUSTOMER,
				self::$agent->getPersonalGroup()->id => Acl::LEVEL_WRITE,
				// Like the API user of a form on a website
				self::$apiUser->getPersonalGroup()->id => Acl::LEVEL_CREATE
			]);
			self::$list->notifyCustomerReplyEnabled = true;
			self::assertTrue(self::$list->save(), self::$list->getValidationErrorsAsString());

			self::$ticket = new SupportTicket();
			self::$ticket->tasklistId = self::$list->id;
			self::$ticket->title = 'Ticket of the customer';
			self::$ticket->customerId = (string) self::$customer->id;
			self::assertTrue(self::$ticket->save(), self::$ticket->getValidationErrorsAsString());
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
		if (isset(self::$ticket->id)) {
			Comment::delete(['entityId' => self::$ticket->id, 'entityTypeId' => SupportTicket::entityType()->getId()]);
			SupportTicket::delete(['id' => self::$ticket->id]);
		}
		if (isset(self::$list->id)) {
			SupportList::delete(['id' => self::$list->id]);
		}
		$ids = [];
		foreach (['customer', 'agent', 'apiUser'] as $prop) {
			if (isset(self::$$prop)) {
				$ids[] = self::$$prop->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
		self::uninstallModuleTables();
		go()->setAuthState($authState);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		Mailer::$sendingDisabled = null;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (array_merge([self::$ticket->id], $this->ticketIds) as $id) {
			Comment::delete(['entityId' => $id, 'entityTypeId' => SupportTicket::entityType()->getId()]);
		}
		if ($this->ticketIds) {
			SupportTicket::delete(['id' => $this->ticketIds]);
		}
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

	/**
	 * Create comments as the agent through JMAP
	 *
	 * @return \ArrayObject The Comment/set response
	 */
	private function createAsAgent(array $comments): \ArrayObject
	{
		go()->setAuthState(new TemporaryState(self::$agent->id));
		$create = [];
		foreach ($comments as $key => $values) {
			$create[$key] = ['entity' => 'SupportTicket', 'entityId' => self::$ticket->id, 'text' => $key] + $values;
		}
		return (new CommentController())->set(['create' => $create]);
	}

	public function testCustomerCannotReadDraftsAndPrivateNotes(): void
	{
		$result = $this->createAsAgent([
			'draft' => ['section' => Comment::SECTION_DRAFT],
			'private' => ['section' => 'private']
		]);
		$this->assertCount(2, $result['created'], json_encode($result));

		go()->setAuthState(new TemporaryState(self::$customer->id));
		$ids = array_column($result['created'], 'id');
		$get = (new CommentController())->get(['ids' => $ids]);

		$this->assertEmpty($get['list']);
		$this->assertEqualsCanonicalizing($ids, $get['notFound']);
	}

	public function testDraftIsNotSent(): void
	{
		$result = $this->createAsAgent(['draft' => ['section' => Comment::SECTION_DRAFT]]);
		$this->assertArrayHasKey('draft', $result['created'], json_encode($result));

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$draft = Comment::findById($result['created']['draft']['id']);
		$this->assertNull($draft->mimeMessageId);
		$this->assertNull($draft->mailStatus);
	}

	/**
	 * Without this guard a reply of an AI assistant is saved and shown to the customer, but marked as sent while it
	 * was never e-mailed.
	 */
	public function testReplyIsRefusedWhenSendingIsDisabled(): void
	{
		Mailer::$sendingDisabled = 'Sending is disabled in this test.';

		$result = $this->createAsAgent([
			'reply' => [],
			'draft' => ['section' => Comment::SECTION_DRAFT]
		]);

		$this->assertArrayHasKey('reply', $result['notCreated'], json_encode($result));
		$this->assertArrayHasKey('section', $result['notCreated']['reply']['validationErrors'], json_encode($result));
		$this->assertStringContainsString('"draft"', $result['notCreated']['reply']['validationErrors']['section']['description']);
		$this->assertArrayHasKey('draft', $result['created'], json_encode($result));

		// Posting the draft would send it, so that is refused too
		$id = $result['created']['draft']['id'];
		$update = (new CommentController())->set(['update' => [$id => ['section' => null]]]);
		$this->assertArrayHasKey($id, $update['notUpdated'], json_encode($update));

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->assertEquals(Comment::SECTION_DRAFT, Comment::findById($id)->section);
	}

	public function testCustomerReplyIsNotRefused(): void
	{
		Mailer::$sendingDisabled = 'Sending is disabled in this test.';

		go()->setAuthState(new TemporaryState(self::$customer->id));
		$result = (new CommentController())->set(['create' => [
			'reply' => ['entity' => 'SupportTicket', 'entityId' => self::$ticket->id, 'text' => 'Question of the customer']
		]]);

		$this->assertArrayHasKey('reply', $result['created'], json_encode($result));
	}

	/**
	 * Create a ticket for the customer as the API user, like a form on a website does
	 */
	private function createTicketAsApiUser(): SupportTicket
	{
		go()->setAuthState(new TemporaryState(self::$apiUser->id));
		$ticket = new SupportTicket();
		$ticket->tasklistId = self::$list->id;
		$ticket->title = 'Question from the website';
		$ticket->customerId = (string) self::$customer->id;
		$this->assertTrue($ticket->save(), $ticket->getValidationErrorsAsString());
		$this->ticketIds[] = $ticket->id;
		return $ticket;
	}

	/**
	 * Create comments through JMAP as the given user
	 *
	 * @return \ArrayObject The Comment/set response
	 */
	private function createCommentsAs(User $user, string $ticketId, array $comments): \ArrayObject
	{
		go()->setAuthState(new TemporaryState($user->id));
		$create = [];
		foreach ($comments as $key => $values) {
			$create[$key] = ['entity' => 'SupportTicket', 'entityId' => $ticketId, 'text' => $key] + $values;
		}
		return (new CommentController())->set(['create' => $create]);
	}

	/**
	 * The question of a ticket submitted with a form on a website is posted by the API user as the customer. It's the
	 * customer's own message, so it isn't mailed: with sending disabled an agent reply would be refused.
	 */
	public function testApiUserPostsFirstCommentAsCustomer(): void
	{
		Mailer::$sendingDisabled = 'Sending is disabled in this test.';
		$ticket = $this->createTicketAsApiUser();

		$result = $this->createCommentsAs(self::$apiUser, $ticket->id, ['question' => ['mailStatus' => Comment::MAIL_STATUS_RECEIVED]]);
		$this->assertArrayHasKey('question', $result['created'] ?? [], json_encode($result));

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$comment = Comment::findById($result['created']['question']['id']);
		$this->assertSame((string) self::$customer->id, (string) $comment->createdBy);
		$this->assertSame(Comment::MAIL_STATUS_RECEIVED, $comment->mailStatus);
		$this->assertNull($comment->mimeMessageId);
	}

	public function testOnlyFirstCommentCanBePostedAsCustomer(): void
	{
		$ticket = $this->createTicketAsApiUser();
		$result = $this->createCommentsAs(self::$apiUser, $ticket->id, ['question' => ['mailStatus' => Comment::MAIL_STATUS_RECEIVED]]);
		$this->assertArrayHasKey('question', $result['created'] ?? [], json_encode($result));

		$result = $this->createCommentsAs(self::$apiUser, $ticket->id, ['second' => ['mailStatus' => Comment::MAIL_STATUS_RECEIVED]]);
		$this->assertArrayHasKey('mailStatus', $result['notCreated']['second']['validationErrors'] ?? [], json_encode($result));
	}

	public function testCommentOnTicketOfSomeoneElseCannotBePostedAsCustomer(): void
	{
		// The ticket of the fixtures is created by the administrator and has no comments
		foreach ([self::$agent, self::$apiUser, self::$customer] as $user) {
			$result = $this->createCommentsAs($user, self::$ticket->id, ['comment' => ['mailStatus' => Comment::MAIL_STATUS_RECEIVED]]);
			$this->assertArrayHasKey('mailStatus', $result['notCreated']['comment']['validationErrors'] ?? [], $user->username . ': ' . json_encode($result));
		}
	}

	/**
	 * A private note isn't a message of the customer. The API user may not write private notes at all, with create
	 * permission only, so it's refused either way.
	 */
	public function testPrivateCommentCannotBePostedAsCustomer(): void
	{
		$ticket = $this->createTicketAsApiUser();
		$result = $this->createCommentsAs(self::$apiUser, $ticket->id, ['note' => ['mailStatus' => Comment::MAIL_STATUS_RECEIVED, 'section' => 'private']]);
		$this->assertEmpty($result['created'], json_encode($result));
		$this->assertArrayHasKey('note', $result['notCreated'] ?? [], json_encode($result));
	}

	/**
	 * Without "received" a comment of the API user is a reply to the customer, which is mailed
	 */
	public function testOtherCommentOfApiUserIsAReply(): void
	{
		Mailer::$sendingDisabled = 'Sending is disabled in this test.';
		$ticket = $this->createTicketAsApiUser();

		$result = $this->createCommentsAs(self::$apiUser, $ticket->id, ['reply' => []]);
		$this->assertArrayHasKey('section', $result['notCreated']['reply']['validationErrors'] ?? [], json_encode($result));
	}

	/**
	 * The customer must not be able to find out the text of private notes and drafts with the "comment" filter
	 */
	public function testCustomerCannotSearchPrivateNotes(): void
	{
		$secret = uniqid('secret');
		$result = $this->createAsAgent([
			$secret . '-private' => ['section' => 'private'],
			$secret . '-draft' => ['section' => Comment::SECTION_DRAFT]
		]);
		$this->assertCount(2, $result['created'], json_encode($result));

		// The filters of the ticket list in the customer portal, and of the agents
		$query = function (int $userId, array $filter): array {
			go()->setAuthState(new TemporaryState($userId));
			return SupportTicket::find(['id'])
				->filter(['tasklistId' => 'any'] + $filter)
				->selectSingleValue('task.id')
				->all();
		};
		$customer = ['customerId' => '{{me}}', 'permissionLevel' => SupportList::ACL_LEVEL_SUBMIT_AS_CUSTOMER];
		$agent = ['permissionLevel' => Acl::LEVEL_READ];
		$search = ['comment' => '%' . $secret . '%'];

		$this->assertEquals([self::$ticket->id], $query(self::$customer->id, $customer), 'The customer finds the ticket');
		$this->assertEquals([], $query(self::$customer->id, $customer + $search));
		$this->assertEquals([self::$ticket->id], $query(self::$agent->id, $agent + $search));
	}

	private function comment(string $createdBy, ?string $section = null): Comment
	{
		$comment = new Comment();
		$comment->createdBy = $createdBy;
		$comment->section = $section;
		return $comment;
	}

	/**
	 * @return string[] The e-mail addresses that are notified of the comment
	 */
	private function recipients(Comment $comment, ?int $responsibleUserId = null, bool $withQuestion = true): array
	{
		if ($withQuestion) {
			$this->addQuestion();
		}
		$ticket = SupportTicket::findById(self::$ticket->id);
		$ticket->responsibleUserId = $responsibleUserId;
		return array_map(fn($a) => $a->getEmail(), Module::findCustomerReplyRecipients($ticket, $comment));
	}

	/**
	 * Saves the question of the customer, the first comment of the ticket
	 */
	private function addQuestion(): Comment
	{
		go()->setAuthState(new TemporaryState(self::$customer->id));
		$question = new Comment();
		$question->setEntity(self::$ticket);
		$question->text = 'Question of the customer';
		$this->assertTrue($question->save(), $question->getValidationErrorsAsString());
		return $question;
	}

	public function testFirstCommentOfNewTicketDoesNotNotify(): void
	{
		$this->assertEquals([], $this->recipients($this->comment((string) self::$customer->id), self::$agent->id, false));

		// The question is saved before the notification is sent
		$question = $this->addQuestion();
		$this->assertEquals([], $this->recipients($question, self::$agent->id, false));
	}

	public function testCustomerReplyNotifiesResponsibleAgent(): void
	{
		$this->assertEquals([self::$agent->email], $this->recipients($this->comment((string) self::$customer->id), self::$agent->id));
	}

	public function testCustomerReplyNotifiesAllAgentsWhenNobodyIsAssigned(): void
	{
		$recipients = $this->recipients($this->comment((string) self::$customer->id));
		$this->assertContains(self::$agent->email, $recipients);
		$this->assertNotContains(self::$customer->email, $recipients);
	}

	public function testReplyOfContactNotifies(): void
	{
		$this->assertEquals([self::$agent->email], $this->recipients($this->comment('Contact:1'), self::$agent->id));
	}

	public function testAgentCommentDoesNotNotify(): void
	{
		$this->assertEquals([], $this->recipients($this->comment((string) self::$agent->id), self::$agent->id));
		$this->assertEquals([], $this->recipients($this->comment((string) User::ID_SUPER_ADMIN), self::$agent->id));
	}

	public function testPrivateCommentDoesNotNotify(): void
	{
		$this->assertEquals([], $this->recipients($this->comment((string) self::$customer->id, 'private'), self::$agent->id));
		$this->assertEquals([], $this->recipients($this->comment((string) self::$customer->id, Comment::SECTION_DRAFT), self::$agent->id));
	}

	private function progress(): string
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		return SupportTicket::findById(self::$ticket->id)->getProgress();
	}

	/**
	 * A ticket is only set to "in-progress" when the agent sends a reply to the customer, not when they write a draft or
	 * a private note. A draft sets it to "needs-action", see {@see testDraftNeedsActionAndNotifies()}.
	 */
	public function testOnlySentReplySetsTicketInProgress(): void
	{
		$alerts = \go\core\model\Alert::$enabled;
		$sendMail = Module::$sendMailOnComment;
		\go\core\model\Alert::$enabled = true;
		Module::$sendMailOnComment = false;
		try {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			$ticket = SupportTicket::findById(self::$ticket->id);
			$ticket->responsibleUserId = self::$agent->id;
			$ticket->setProgress('needs-action');
			$this->assertTrue($ticket->save(), $ticket->getValidationErrorsAsString());
			$this->addQuestion();
			$this->assertEquals('needs-action', $this->progress());

			$result = $this->createAsAgent(['draft' => ['section' => Comment::SECTION_DRAFT]]);
			$this->assertArrayHasKey('draft', $result['created'], json_encode($result));
			$draftId = $result['created']['draft']['id'];
			$this->assertEquals('needs-action', $this->progress(), 'A draft must not set the ticket in progress');

			$result = $this->createAsAgent(['private' => ['section' => 'private']]);
			$this->assertArrayHasKey('private', $result['created'], json_encode($result));
			$this->assertEquals('needs-action', $this->progress(), 'A private note must not change the ticket');

			go()->setAuthState(new TemporaryState(self::$agent->id));
			$result = (new CommentController())->set(['update' => [$draftId => ['section' => null]]]);
			$this->assertArrayHasKey($draftId, $result['updated'], json_encode($result));
			$this->assertEquals('in-progress', $this->progress(), 'Sending the reply sets the ticket in progress');
		} finally {
			\go\core\model\Alert::$enabled = $alerts;
			Module::$sendMailOnComment = $sendMail;
		}
	}

	/**
	 * @return int[] The users with a "draft" alert for the ticket
	 */
	private function draftAlertUserIds(): array
	{
		return Alert::find()
			->selectSingleValue('userId')
			->where(['entityTypeId' => SupportTicket::entityType()->getId(), 'entityId' => self::$ticket->id, 'tag' => 'draft'])
			->all();
	}

	/**
	 * A draft, like one an AI assistant wrote, sets the ticket to "needs-action" and notifies the responsible agent, or
	 * the writer when nobody is assigned. Sending the draft removes the notification.
	 */
	public function testDraftNeedsActionAndNotifies(): void
	{
		$alerts = Alert::$enabled;
		$sendMail = Module::$sendMailOnComment;
		Alert::$enabled = true;
		Module::$sendMailOnComment = false;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$ticket = SupportTicket::findById(self::$ticket->id);
		try {
			// Nobody assigned: the writer of the draft is notified
			$ticket->responsibleUserId = null;
			$ticket->setProgress('in-progress');
			$this->assertTrue($ticket->save(), $ticket->getValidationErrorsAsString());

			$result = $this->createAsAgent(['draft' => ['section' => Comment::SECTION_DRAFT]]);
			$this->assertArrayHasKey('draft', $result['created'], json_encode($result));
			$this->assertEquals('needs-action', $this->progress());
			$this->assertEquals([self::$agent->id], $this->draftAlertUserIds());

			// Assigned: the responsible agent is notified of a draft written by someone else
			$ticket = SupportTicket::findById(self::$ticket->id);
			$ticket->responsibleUserId = self::$agent->id;
			$ticket->setProgress('in-progress');
			$this->assertTrue($ticket->save(), $ticket->getValidationErrorsAsString());
			Alert::deleteByEntity($ticket, 'draft');

			$draft = new Comment();
			$draft->setEntity($ticket);
			$draft->text = 'Draft of the admin';
			$draft->section = Comment::SECTION_DRAFT;
			$this->assertTrue($draft->save(), $draft->getValidationErrorsAsString());
			$this->assertEquals('needs-action', $this->progress());
			$this->assertEquals([self::$agent->id], $this->draftAlertUserIds());

			// A private note doesn't notify
			Alert::deleteByEntity($ticket, 'draft');
			$this->createAsAgent(['private' => ['section' => 'private']]);
			$this->assertEquals([], $this->draftAlertUserIds());

			// Sending the draft removes the notification
			$this->createAsAgent(['draft2' => ['section' => Comment::SECTION_DRAFT]]);
			$this->assertEquals([self::$agent->id], $this->draftAlertUserIds());
			go()->setAuthState(new TemporaryState(self::$agent->id));
			$result = (new CommentController())->set(['update' => [$draft->id => ['section' => null]]]);
			$this->assertArrayHasKey($draft->id, $result['updated'], json_encode($result));
			$this->assertEquals([], $this->draftAlertUserIds());
		} finally {
			Alert::$enabled = $alerts;
			Module::$sendMailOnComment = $sendMail;
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Alert::deleteByEntity($ticket);
		}
	}

	public function testDisabledDoesNotNotify(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$list = SupportList::findById(self::$list->id);
		$list->notifyCustomerReplyEnabled = false;
		$this->assertTrue($list->save(), $list->getValidationErrorsAsString());
		try {
			$this->assertEquals([], $this->recipients($this->comment((string) self::$customer->id), self::$agent->id));
		} finally {
			$list->notifyCustomerReplyEnabled = true;
			$list->save();
		}
	}
}
