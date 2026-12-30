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
 * Agents find all tickets of a list, customers only their own and other users none
 */
class SupportTicketQueryTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	/** @var User[] */
	private array $users = [];
	private ?SupportList $list = null;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->actAs(User::ID_SUPER_ADMIN);

		$this->installModuleTables('business', 'support', go()->getEnvironment()->getInstallPath() . '/go/modules/business/support/install/install.sql');

		foreach (['agent', 'customer', 'other', 'outsider'] as $key) {
			$name = uniqid('ticket' . $key);
			$user = new User();
			$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
			$this->users[$key] = $user;
		}

		$this->list = new SupportList();
		$this->list->name = uniqid('support');
		$this->list->setAcl([
			Group::ID_INTERNAL => null,
			Group::ID_EVERYONE => null,
			Group::ID_ADMINS => Acl::LEVEL_MANAGE,
			$this->users['agent']->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			$this->users['customer']->getPersonalGroup()->id => SupportList::ACL_LEVEL_SUBMIT_AS_CUSTOMER,
			$this->users['other']->getPersonalGroup()->id => SupportList::ACL_LEVEL_SUBMIT_AS_CUSTOMER
		]);
		$this->assertTrue($this->list->save(), $this->list->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		if (isset($this->list->id)) {
			SupportTicket::delete(['tasklistId' => $this->list->id]);
			SupportList::delete(['id' => $this->list->id]);
		}
		if ($this->users) {
			User::delete(['id' => array_values(array_map(fn(User $user) => $user->id, $this->users))]);
		}
		$this->uninstallModuleTables();
		go()->setAuthState($this->authState);
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private function createTicket(string $customer): SupportTicket
	{
		$ticket = new SupportTicket();
		$ticket->tasklistId = $this->list->id;
		$ticket->title = 'Ticket of ' . $customer;
		$ticket->createdBy = $this->users[$customer]->id;
		return $ticket;
	}

	private function findIds(string $user): array
	{
		$this->actAs($this->users[$user]->id);
		$query = SupportTicket::find(['id'], true);
		SupportTicket::applyAclToQuery($query);
		return array_map(fn($ticket) => $ticket->id, $query->all());
	}

	public function testUsersOnlyFindTicketsTheyMayRead(): void
	{
		$ids = [];
		foreach (['customer', 'other'] as $customer) {
			$ticket = $this->createTicket($customer);
			$this->assertTrue($ticket->save(), $ticket->getValidationErrorsAsString());
			$ids[$customer] = $ticket->id;
		}

		$this->assertEqualsCanonicalizing(array_values($ids), $this->findIds('agent'));
		$this->assertEquals([$ids['customer']], $this->findIds('customer'));
		$this->assertEquals([$ids['other']], $this->findIds('other'));
		$this->assertEquals([], $this->findIds('outsider'));
	}

	public function testCustomerCannotSubmitForSomeoneElse(): void
	{
		$this->actAs($this->users['customer']->id);

		$ticket = $this->createTicket('other');
		$this->assertFalse($ticket->validate());
		$this->assertArrayHasKey('createdBy', $ticket->getValidationErrors());

		$ticket = $this->createTicket('customer');
		$this->assertTrue($ticket->validate(), $ticket->getValidationErrorsAsString());
	}
}
