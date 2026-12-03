<?php
namespace go\modules\legacy\tickets;

use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Tickets\Controller\ExportCsvController;
use GO\Tickets\Controller\ReportController;
use GO\Tickets\Model\Ticket;
use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * The work of a ticket manager requires the "Manage tickets" right. "Manage" only allows changing the module settings
 * and permissions.
 */
class TicketRightsTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	/** @var User[] Users by the name of the data provider row */
	private static array $users = [];
	private static ?Acl $typeAcl = null;
	private static int $typeId = 0;

	private $authState;
	private bool $ignoreAcl;
	private bool $disableModelCache;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Ticket::class)) {
			self::markTestSkipped('The tickets module is required');
		}

		$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			self::installModuleTables(null, 'tickets', go()->getEnvironment()->getInstallPath() . '/promodules/tickets/install/install.sql', ['ti_tickets', 'ti_types']);

			foreach (self::rightsProvider() as $name => [$rights]) {
				self::$users[$name] = self::createUser();
				self::grantModuleRights('legacy', 'tickets', self::$users[$name], $rights);
			}

			// A ticket type that the users can read, but they aren't agents of it
			$ignore = \GO::setIgnoreAclPermissions(true);
			self::$typeAcl = new Acl();
			self::$typeAcl->usedIn = 'test';
			self::$typeAcl->ownedBy = User::ID_SUPER_ADMIN;
			self::$typeAcl->save();
			foreach (self::$users as $user) {
				self::$typeAcl->addGroup($user->getPersonalGroup()->id, Acl::WRITE_PERMISSION);
			}
			\GO::setIgnoreAclPermissions($ignore);

			go()->getDbConnection()->insert('ti_types', [
				'name' => 'Rights test',
				'user_id' => User::ID_SUPER_ADMIN,
				'acl_id' => self::$typeAcl->id
			])->execute();
			self::$typeId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		} catch (\Throwable $e) {
			// tearDownAfterClass() isn't called when this fails
			self::cleanUp();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function cleanUp(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		$ignore = \GO::setIgnoreAclPermissions(true);
		try {
			if (self::$typeId) {
				go()->getDbConnection()->delete('ti_types', ['id' => self::$typeId])->execute();
				self::$typeId = 0;
			}
			if (self::$typeAcl) {
				self::$typeAcl->delete();
				self::$typeAcl = null;
			}
			foreach (self::$users as $user) {
				self::revokeModuleRights('legacy', 'tickets', $user);
			}
			if (!empty(self::$users)) {
				User::delete(['id' => array_map(fn(User $user) => $user->id, array_values(self::$users))]);
				self::$users = [];
			}
			self::uninstallModuleTables();
		} finally {
			\GO::setIgnoreAclPermissions($ignore);
			go()->setAuthState($authState);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->ignoreAcl = \GO::$ignoreAclPermissions;
		$this->disableModelCache = \GO::$disableModelCache;
		// Models remember the permission level of the user they were first used by
		\GO::$disableModelCache = true;
		\GO::$ignoreAclPermissions = false;
	}

	protected function tearDown(): void
	{
		\GO::$ignoreAclPermissions = $this->ignoreAcl;
		\GO::$disableModelCache = $this->disableModelCache;
		go()->setAuthState($this->authState);
	}

	/**
	 * The rights of the user and whether they may do the work of a ticket manager
	 */
	public static function rightsProvider(): array
	{
		return [
			'module access' => [[], false],
			'manage' => [['mayManage'], false],
			'manage tickets' => [['mayManageTickets'], true],
		];
	}

	private static function createUser(): User
	{
		$name = uniqid('ticketrights');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if (!$user->save()) {
			throw new \Exception($user->getValidationErrorsAsString());
		}
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function actAsUser(string $name): void
	{
		self::actAs(self::$users[$name]->id);
	}

	#[DataProvider('rightsProvider')]
	public function testCurrentUserMayManageTickets(array $rights, bool $allowed): void
	{
		$this->actAsUser($this->dataName());
		$this->assertSame($allowed, Ticket::currentUserMayManageTickets());
	}

	public function testAdminMayManageTickets(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue(Ticket::currentUserMayManageTickets());
	}

	/**
	 * Users that aren't an agent of the ticket type may only delete the ticket with the "Manage tickets" right
	 */
	#[DataProvider('rightsProvider')]
	public function testDeleteTicket(array $rights, bool $allowed): void
	{
		$this->actAsUser($this->dataName());
		$ticket = new Ticket();
		$ticket->type_id = self::$typeId;
		$this->assertFalse($ticket->type->currentUserIsAgent());

		if (!$allowed) {
			$this->expectException(AccessDenied::class);
		}
		$this->assertTrue((new \ReflectionMethod(Ticket::class, 'beforeDelete'))->invoke($ticket));
	}

	#[DataProvider('rightsProvider')]
	public function testReports(array $rights, bool $allowed): void
	{
		$this->actAsUser($this->dataName());
		$controller = (new \ReflectionClass(ReportController::class))->newInstanceWithoutConstructor();

		if (!$allowed) {
			$this->expectException(AccessDenied::class);
		}
		$this->assertTrue((new \ReflectionMethod(ReportController::class, 'beforeRun'))->invoke($controller, 'solved', [], false));
	}

	/**
	 * The "CSV with rates" export
	 */
	#[DataProvider('rightsProvider')]
	public function testExportWithRates(array $rights, bool $allowed): void
	{
		$this->actAsUser($this->dataName());
		$controller = (new \ReflectionClass(ExportCsvController::class))->newInstanceWithoutConstructor();

		try {
			// Without the required parameters it stops after the permission check
			$controller->export([]);
			$this->fail('The export should stop at the missing parameters');
		} catch (AccessDenied $e) {
			$this->assertFalse($allowed, 'Access denied for a user with the "Manage tickets" right');
		} catch (\Exception $e) {
			$this->assertTrue($allowed, 'No access denied for a user without the "Manage tickets" right: ' . $e->getMessage());
			$this->assertStringContainsString('required controller action params are missing', $e->getMessage());
		}
	}
}
