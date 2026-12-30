<?php
namespace go\modules\business\support\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * A customer may only submit tickets for themselves. Users with create permission on the list, like agents and the API
 * user of a website form, may submit a ticket for another customer. The customer is stored in createdBy.
 */
class SupportTicketTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	private static User $customer;
	private static User $otherCustomer;
	private static User $apiUser;
	private static SupportList $list;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::installModuleTables('business', 'support', go()->getEnvironment()->getInstallPath() . '/go/modules/business/support/install/install.sql');

			self::$customer = self::createUser('supportcustomer');
			self::$otherCustomer = self::createUser('supportother');
			self::$apiUser = self::createUser('supportapi');

			self::$list = new SupportList();
			self::$list->name = uniqid('support');
			self::$list->setAcl([
				Group::ID_INTERNAL => null,
				Group::ID_EVERYONE => null,
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$customer->getPersonalGroup()->id => SupportList::ACL_LEVEL_SUBMIT_AS_CUSTOMER,
				self::$apiUser->getPersonalGroup()->id => Acl::LEVEL_CREATE
			]);
			self::assertTrue(self::$list->save(), self::$list->getValidationErrorsAsString());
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
		if (isset(self::$list->id)) {
			SupportTicket::delete(['tasklistId' => self::$list->id]);
			SupportList::delete(['id' => self::$list->id]);
		}
		$ids = [];
		foreach (['customer', 'otherCustomer', 'apiUser'] as $prop) {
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
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		SupportTicket::delete(['tasklistId' => self::$list->id]);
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
	 * Create a ticket as the given user, with the permission check of SupportTicket/set first. The JMAP controller
	 * can't be used: without a license the module isn't available to users who aren't admins.
	 */
	private function createTicketAs(User $user, array $values = []): SupportTicket
	{
		go()->setAuthState(new TemporaryState($user->id));
		$ticket = new SupportTicket();
		$ticket->setValues([
			'tasklistId' => self::$list->id,
			'title' => 'Ticket',
		] + $values);
		$this->assertTrue($ticket->hasPermissionLevel(Acl::LEVEL_CREATE), 'The user may create tickets in the list');
		$ticket->save();
		return $ticket;
	}

	private function findCreatedBy(string $ticketId): ?string
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		return SupportTicket::find(['createdBy'])->where('task.id', '=', $ticketId)->selectSingleValue('task.createdBy')->single();
	}

	public function testCustomerCannotSubmitForSomeoneElse(): void
	{
		$ticket = $this->createTicketAs(self::$customer, ['createdBy' => (string) self::$otherCustomer->id]);

		$this->assertTrue($ticket->isNew());
		$this->assertArrayHasKey('createdBy', $ticket->getValidationErrors());

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->assertSame(0, (int) SupportTicket::find()->where('tasklistId', '=', self::$list->id)->selectSingleValue('count(*)')->single());
	}

	public function testCustomerSubmitsForThemselves(): void
	{
		$ticket = $this->createTicketAs(self::$customer);
		$this->assertFalse($ticket->isNew(), $ticket->getValidationErrorsAsString());
		$this->assertSame((string) self::$customer->id, $this->findCreatedBy($ticket->id));

		$ticket = $this->createTicketAs(self::$customer, ['createdBy' => (string) self::$customer->id]);
		$this->assertFalse($ticket->isNew(), $ticket->getValidationErrorsAsString());
	}

	public function testUserWithCreatePermissionSubmitsForSomeoneElse(): void
	{
		$ticket = $this->createTicketAs(self::$apiUser, ['createdBy' => (string) self::$otherCustomer->id]);

		$this->assertFalse($ticket->isNew(), $ticket->getValidationErrorsAsString());
		$this->assertSame((string) self::$otherCustomer->id, $this->findCreatedBy($ticket->id));
	}

	private function findTicketIds(User $user, int $level): array
	{
		go()->setAuthState(new TemporaryState($user->id));
		// Not with filter(), because that only finds tickets in lists the user is subscribed to
		$query = SupportTicket::find(['id'])
			->where('tasklistId', '=', self::$list->id)
			->selectSingleValue('task.id');
		return SupportTicket::applyAclToQuery($query, $level)->all();
	}

	/**
	 * A customer has a level below read on the list and only finds their own tickets
	 */
	public function testCustomerOnlyFindsOwnTickets(): void
	{
		$own = $this->createTicketAs(self::$customer);
		$other = $this->createTicketAs(self::$apiUser, ['createdBy' => (string) self::$otherCustomer->id]);

		foreach ([SupportList::ACL_LEVEL_SUBMIT_AS_CUSTOMER, Acl::LEVEL_READ] as $level) {
			$this->assertEquals([$own->id], $this->findTicketIds(self::$customer, $level));
			$this->assertEqualsCanonicalizing([$own->id, $other->id], $this->findTicketIds(self::$apiUser, $level));
			$this->assertEquals([], $this->findTicketIds(self::$otherCustomer, $level), 'No permission on the list');
		}
		$this->assertEquals([], $this->findTicketIds(self::$customer, Acl::LEVEL_WRITE));
	}
}
