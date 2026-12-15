<?php
namespace go\modules\legacy\leavedays;

use GO\Base\Exception\AccessDenied;
use GO\Leavedays\Controller\LeavedayController;
use GO\Leavedays\Model\Leaveday;
use GO\Leavedays\Model\SpecialLeaveBudget;
use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * The "Manage leave of all employees" right allows managing the leave of every employee. "Manage" only allows changing
 * the settings and permissions of the module, and module access only allows managing the employees a user manages.
 */
class LeaveRightsTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;
	private static bool $disableModelCache;
	/**
	 * @var User[] By name: "employee", "hr" (mayManageLeave), "access" (module access only), "manage" (mayManage only),
	 * "teamlead" (manager of the employee) and "selfmanager" (manages only themselves), the last two with module access only
	 */
	private static array $users = [];
	private static int $agreementId;
	private ?int $leavedayId = null;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(LeavedayController::class)) {
			self::markTestSkipped('The leavedays module is required');
		}

		self::$authState = go()->getAuthState();
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		self::actAs(User::ID_SUPER_ADMIN);

		try {
			$install = go()->getEnvironment()->getInstallPath();
			self::installModuleTables('business', 'business', $install . '/go/modules/business/business/install/install.sql');
			self::installModuleTables(null, 'leavedays', $install . '/promodules/leavedays/install/install.sql');

			foreach (['employee', 'hr', 'access', 'manage', 'teamlead', 'selfmanager'] as $name) {
				self::$users[$name] = self::createUser('ld' . $name);
			}
			self::grantModuleRights('legacy', 'leavedays', self::$users['employee'], []);
			self::grantModuleRights('legacy', 'leavedays', self::$users['hr'], ['mayManageLeave']);
			self::grantModuleRights('legacy', 'leavedays', self::$users['access'], []);
			self::grantModuleRights('legacy', 'leavedays', self::$users['manage'], ['mayManage']);
			self::grantModuleRights('legacy', 'leavedays', self::$users['teamlead'], []);
			self::grantModuleRights('legacy', 'leavedays', self::$users['selfmanager'], []);

			// The users have no business_employee records, which these tests don't need
			$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);
			try {
				go()->getDbConnection()->insert('business_manager', ['subjectId' => self::$users['employee']->id, 'managerId' => self::$users['teamlead']->id])->execute();
				go()->getDbConnection()->insert('business_manager', ['subjectId' => self::$users['selfmanager']->id, 'managerId' => self::$users['selfmanager']->id])->execute();
			} finally {
				if ($oldFKchecks) {
					go()->getDbConnection()->foreignKeyChecks(true);
				}
			}

			go()->getDbConnection()->insert('business_agreement', [
				'employeeId' => self::$users['employee']->id,
				'start' => '2020-01-01',
				'mo' => 480, 'tu' => 480, 'we' => 480, 'th' => 480, 'fr' => 480, 'sa' => 0, 'su' => 0
			])->execute();
			self::$agreementId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		} catch (\Throwable $e) {
			// tearDownAfterClass() isn't called when setUpBeforeClass() fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (!isset(self::$authState)) {
			return;
		}
		self::actAs(User::ID_SUPER_ADMIN);
		if (isset(self::$agreementId)) {
			go()->getDbConnection()->delete('business_agreement', ['id' => self::$agreementId])->execute();
		}
		foreach (self::$users as $user) {
			self::revokeModuleRights('legacy', 'leavedays', $user);
		}
		if (!empty(self::$users)) {
			go()->getDbConnection()->delete('business_manager', ['managerId' => array_map(fn(User $u) => $u->id, array_values(self::$users))])->execute();
			User::delete(['id' => array_map(fn(User $u) => $u->id, array_values(self::$users))]);
		}
		self::$users = [];
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$disableModelCache = self::$disableModelCache;
	}

	protected function tearDown(): void
	{
		if ($this->leavedayId) {
			go()->getDbConnection()->delete('ld_leave_days', ['id' => $this->leavedayId])->execute();
			$this->leavedayId = null;
		}
		self::actAs(User::ID_SUPER_ADMIN);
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

	public static function actorProvider(): array
	{
		return [
			'Manage leave of all employees' => ['hr', true],
			'Module access only' => ['access', false],
			'Manage only' => ['manage', false],
		];
	}

	/**
	 * Managers of an employee may manage the leave of that employee with module access only
	 */
	public static function managerProvider(): array
	{
		return [
			'Manager of the employee' => ['teamlead', true],
			'Manager of only themselves' => ['selfmanager', false],
		];
	}

	#[DataProvider('actorProvider')]
	#[DataProvider('managerProvider')]
	public function testManageLeaveOfOtherEmployee(string $actor, bool $allowed): void
	{
		self::actAs(self::$users[$actor]->id);
		$this->assertSame($allowed, Leaveday::model()->canManageUser(self::$users['employee']->id));
	}

	#[DataProvider('actorProvider')]
	#[DataProvider('managerProvider')]
	public function testManageSpecialLeaveBudgetOfOtherEmployee(string $actor, bool $allowed): void
	{
		self::actAs(self::$users[$actor]->id);
		$budget = new SpecialLeaveBudget();
		$budget->agreement_id = self::$agreementId;
		$this->assertSame($allowed, $budget->canManage());
	}

	/**
	 * Users may only see the leave days of the employees they manage, unless they may manage the leave of all employees
	 */
	#[DataProvider('actorProvider')]
	#[DataProvider('managerProvider')]
	public function testStoreOfOtherEmployee(string $actor, bool $allowed): void
	{
		self::actAs(self::$users[$actor]->id);
		if (!$allowed) {
			$this->expectException(AccessDenied::class);
		}
		$output = $this->store(self::$users['employee']->id);
		$this->assertStringContainsString('"success":true', $output);
	}

	public function testStoreOfOwnLeave(): void
	{
		self::actAs(self::$users['access']->id);
		$this->assertStringContainsString('"success":true', $this->store(self::$users['access']->id));
	}

	#[DataProvider('actorProvider')]
	public function testApproveOwnLeave(string $actor, bool $allowed): void
	{
		self::actAs(self::$users[$actor]->id);
		$leaveday = new Leaveday();
		$leaveday->setAttributes([
			'user_id' => self::$users[$actor]->id,
			'first_date' => mktime(0, 0, 0, 6, 1, 2026),
			'last_date' => mktime(0, 0, 0, 6, 1, 2026),
			'n_hours' => 8,
			'status' => Leaveday::STATUS_APPROVED
		]);
		$leaveday->validate();
		$this->assertSame(!$allowed, array_key_exists('status', $leaveday->getValidationErrors()));
	}

	#[DataProvider('actorProvider')]
	#[DataProvider('managerProvider')]
	public function testDeleteApprovedLeaveOfOtherEmployee(string $actor, bool $allowed): void
	{
		go()->getDbConnection()->insert('ld_leave_days', [
			'user_id' => self::$users['employee']->id,
			'first_date' => mktime(0, 0, 0, 6, 1, 2026),
			'last_date' => mktime(0, 0, 0, 6, 1, 2026),
			'n_hours' => 8,
			'status' => Leaveday::STATUS_APPROVED,
			'ld_credit_type_id' => 0
		])->execute();
		$this->leavedayId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		self::actAs(self::$users[$actor]->id);
		$leaveday = Leaveday::model()->findByPk($this->leavedayId);
		$this->assertSame($allowed, $leaveday->delete());
	}

	private function store(int $userId): string
	{
		ob_start();
		try {
			$controller = (new \ReflectionClass(LeavedayController::class))->newInstanceWithoutConstructor();
			(new \ReflectionMethod($controller, 'actionStore'))->invoke($controller, ['user_id' => $userId, 'year' => 2026]);
		} finally {
			$output = ob_get_clean();
		}
		return $output;
	}
}
