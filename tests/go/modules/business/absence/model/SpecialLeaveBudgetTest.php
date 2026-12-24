<?php
namespace go\modules\business\absence\model;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\business\model\Activity;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * Special leave budgets may only be read by the employee of the agreement, their managers, users with the
 * "mayManageLeave" right of the absence module and administrators. The "mayManageRegistrations" right of the
 * registration module is not enough.
 */
class SpecialLeaveBudgetTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static User $employee;
	private static User $otherEmployee;
	private static int $activityId;
	private static int $budgetId;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'registration', $path . 'registration/install/install.sql');
			self::installModuleTables('business', 'absence', $path . 'absence/install/install.sql');

			self::$employee = self::createUser('budgetemployee');
			self::$otherEmployee = self::createUser('budgetother');

			$db = go()->getDbConnection();
			$db->insert('business_activity', ['type' => Activity::TYPE_SPECIAL_LEAVE, 'code' => 'TESTSPECIAL', 'name' => 'Test special leave', 'units' => 1])->execute();
			self::$activityId = (int) $db->getPDO()->lastInsertId();

			$db->insert('business_agreement', ['employeeId' => self::$employee->id, 'start' => '2026-01-01', 'mo' => 480, 'tu' => 480, 'we' => 480, 'th' => 480, 'fr' => 480, 'sa' => 0, 'su' => 0])->execute();
			$agreementId = (int) $db->getPDO()->lastInsertId();

			$db->insert('business_absence_special_leave_budget', [
				'agreementId' => $agreementId,
				'activityId' => self::$activityId,
				'units' => 480,
				'description' => 'Test budget',
				'createdBy' => self::$employee->id,
				'status' => 1
			])->execute();
			self::$budgetId = (int) $db->getPDO()->lastInsertId();
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::cleanUp();
			go()->setAuthState($authState);
			throw $e;
		}
		go()->setAuthState($authState);
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::cleanUp();
		go()->setAuthState($authState);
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

	private static function cleanUp(): void
	{
		// The agreements and budgets are deleted with the users
		if (isset(self::$employee)) {
			User::delete(['id' => self::$employee->id]);
		}
		if (isset(self::$otherEmployee)) {
			User::delete(['id' => self::$otherEmployee->id]);
		}
		if (isset(self::$activityId)) {
			go()->getDbConnection()->delete('business_activity', ['id' => self::$activityId])->execute();
		}
		self::uninstallModuleTables();
	}

	private $authState;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
	}

	/**
	 * The IDs SpecialLeaveBudget/query returns: the controller adds the "permissionLevel" filter
	 *
	 * @return string[]
	 */
	private function readableIds(int $userId): array
	{
		go()->setAuthState(new TemporaryState($userId));
		return SpecialLeaveBudget::find(['id'])
			->filter(['permissionLevel' => Acl::LEVEL_READ])
			->selectSingleValue('budget.id')
			->all();
	}

	public function testOtherEmployeeCannotQueryBudget(): void
	{
		$this->assertNotContains((string) self::$budgetId, array_map('strval', $this->readableIds(self::$otherEmployee->id)));
	}

	public function testOtherEmployeeCannotGetBudget(): void
	{
		go()->setAuthState(new TemporaryState(self::$otherEmployee->id));
		$budget = SpecialLeaveBudget::findById(self::$budgetId);
		$this->assertFalse($budget->hasPermissionLevel(Acl::LEVEL_READ));
	}

	public function testRegistrationManagerCannotReadBudget(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::grantModuleRights('business', 'registration', self::$otherEmployee, ['mayManageRegistrations']);
		try {
			$this->assertNotContains((string) self::$budgetId, array_map('strval', $this->readableIds(self::$otherEmployee->id)));

			$budget = SpecialLeaveBudget::findById(self::$budgetId);
			$this->assertFalse($budget->hasPermissionLevel(Acl::LEVEL_READ));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			self::revokeModuleRights('business', 'registration', self::$otherEmployee);
		}
	}

	public function testLeaveManagerReadsAndApprovesBudget(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::grantModuleRights('business', 'absence', self::$otherEmployee, ['mayManageLeave']);
		try {
			$this->assertContains((string) self::$budgetId, array_map('strval', $this->readableIds(self::$otherEmployee->id)));

			$budget = SpecialLeaveBudget::findById(self::$budgetId);
			$this->assertSame(Acl::LEVEL_READ, $budget->getPermissionLevel());
			$this->assertTrue($budget->isManagedByCurrentUser());

			$budget->status = 2;
			$this->assertTrue($budget->save(), $budget->getValidationErrorsAsString());
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			go()->getDbConnection()->update('business_absence_special_leave_budget', ['status' => 1], ['id' => self::$budgetId])->execute();
			self::revokeModuleRights('business', 'absence', self::$otherEmployee);
		}
	}

	public function testEmployeeReadsOwnBudget(): void
	{
		$this->assertContains((string) self::$budgetId, array_map('strval', $this->readableIds(self::$employee->id)));

		$budget = SpecialLeaveBudget::findById(self::$budgetId);
		$this->assertSame(Acl::LEVEL_READ, $budget->getPermissionLevel());
	}

	public function testEmployeeCannotChangeStatusOfOwnBudget(): void
	{
		go()->setAuthState(new TemporaryState(self::$employee->id));
		$budget = SpecialLeaveBudget::findById(self::$budgetId);
		$budget->status = 0;

		$this->assertFalse($budget->save(), "An employee must not reopen or approve their own budget");
		$this->assertArrayHasKey('status', $budget->getValidationErrors());

		$status = go()->getDbConnection()->selectSingleValue('status')
			->from('business_absence_special_leave_budget')
			->where('id', '=', self::$budgetId)
			->single();
		$this->assertSame(1, (int) $status);
	}

	public function testEmployeeRequestIsAlwaysOpen(): void
	{
		go()->setAuthState(new TemporaryState(self::$employee->id));
		$agreementId = go()->getDbConnection()->selectSingleValue('agreementId')
			->from('business_absence_special_leave_budget')
			->where('id', '=', self::$budgetId)
			->single();

		$budget = new SpecialLeaveBudget();
		$budget->agreementId = (string) $agreementId;
		$budget->activityId = (string) self::$activityId;
		$budget->units = 60;
		$budget->description = 'Request';
		$budget->status = 1;
		try {
			$this->assertTrue($budget->save(), $budget->getValidationErrorsAsString());
			$this->assertSame(0, $budget->status, "The request of an employee must not be approved on creation");
		} finally {
			if (isset($budget->id)) {
				go()->getDbConnection()->delete('business_absence_special_leave_budget', ['id' => $budget->id])->execute();
			}
		}
	}

	/**
	 * The window always sends the status "open", also for a manager
	 */
	public function testBudgetCreatedByManagerIsApproved(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::grantModuleRights('business', 'absence', self::$otherEmployee, ['mayManageLeave']);
		$budget = new SpecialLeaveBudget();
		try {
			go()->setAuthState(new TemporaryState(self::$otherEmployee->id));
			$budget->setValues([
				'agreementId' => (string) go()->getDbConnection()->selectSingleValue('agreementId')
					->from('business_absence_special_leave_budget')
					->where('id', '=', self::$budgetId)
					->single(),
				'activityId' => (string) self::$activityId,
				'units' => 60,
				'description' => 'Made by the manager',
				'status' => 0
			]);
			$this->assertTrue($budget->save(), $budget->getValidationErrorsAsString());
			$this->assertSame(1, $budget->status);
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			if (isset($budget->id)) {
				go()->getDbConnection()->delete('business_absence_special_leave_budget', ['id' => $budget->id])->execute();
			}
			self::revokeModuleRights('business', 'absence', self::$otherEmployee);
		}
	}

	public function testAdminMayChangeStatus(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$budget = SpecialLeaveBudget::findById(self::$budgetId);
		$budget->status = 2;
		try {
			$this->assertTrue($budget->save(), $budget->getValidationErrorsAsString());
		} finally {
			go()->getDbConnection()->update('business_absence_special_leave_budget', ['status' => 1], ['id' => self::$budgetId])->execute();
		}
	}

	/**
	 * Call a protected permission check of the SpecialLeaveBudget controller
	 */
	private function controllerAllows(string $method, SpecialLeaveBudget $budget): bool
	{
		$controller = (new \ReflectionClass(\go\modules\business\absence\controller\SpecialLeaveBudget::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod($controller, $method))->invoke($controller, $budget);
	}

	/**
	 * @return array [stored status, may the employee change and delete it]
	 */
	public static function budgetStatuses(): array
	{
		return [
			'open' => [0, true],
			'approved' => [1, false],
			'declined' => [2, false],
		];
	}

	/**
	 * Once a manager approved or declined a budget, the employee may no longer raise the units, change the dates or
	 * delete it. Reopening it in the same update doesn't unlock it.
	 */
	#[DataProvider('budgetStatuses')]
	public function testEmployeeMayOnlyChangeOpenBudget(int $status, bool $allowed): void
	{
		$db = go()->getDbConnection();
		$db->update('business_absence_special_leave_budget', ['status' => $status], ['id' => self::$budgetId])->execute();
		try {
			go()->setAuthState(new TemporaryState(self::$employee->id));
			$budget = SpecialLeaveBudget::findById(self::$budgetId);
			$this->assertSame(!$allowed, $budget->isLockedForCurrentUser());
			$this->assertSame($allowed, $this->controllerAllows('canDestroy', $budget));

			$budget->setValues(['units' => 4800, 'endDate' => new \DateTime('2026-12-31'), 'status' => 0]);
			$this->assertSame($allowed, $this->controllerAllows('canUpdate', $budget));
		} finally {
			$db->update('business_absence_special_leave_budget', ['status' => 1], ['id' => self::$budgetId])->execute();
		}
	}

	public function testLeaveManagerMayChangeApprovedBudget(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::grantModuleRights('business', 'absence', self::$otherEmployee, ['mayManageLeave']);
		try {
			go()->setAuthState(new TemporaryState(self::$otherEmployee->id));
			$budget = SpecialLeaveBudget::findById(self::$budgetId);
			$budget->units = 960;

			$this->assertFalse($budget->isLockedForCurrentUser());
			$this->assertTrue($this->controllerAllows('canUpdate', $budget));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			self::revokeModuleRights('business', 'absence', self::$otherEmployee);
		}
	}

	/**
	 * Deleting the manager who created or last changed a budget must not delete the budget of the employee
	 */
	public function testDeletingCreatorKeepsBudget(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$manager = self::createUser('budgetmanager');
		$db = go()->getDbConnection();
		$db->update('business_absence_special_leave_budget', ['createdBy' => $manager->id, 'modifiedBy' => $manager->id], ['id' => self::$budgetId])->execute();
		try {
			User::delete(['id' => $manager->id]);

			$row = $db->select('createdBy, modifiedBy')
				->from('business_absence_special_leave_budget')
				->where('id', '=', self::$budgetId)
				->single();
			$this->assertNotEmpty($row, "The budget must not be deleted with its creator");
			$this->assertNull($row['createdBy']);
			$this->assertNull($row['modifiedBy']);
		} finally {
			$db->update('business_absence_special_leave_budget', ['createdBy' => self::$employee->id, 'modifiedBy' => null], ['id' => self::$budgetId])->execute();
			if (User::exists($manager->id)) {
				User::delete(['id' => $manager->id]);
			}
		}
	}

	public function testAdminReadsAllBudgets(): void
	{
		$this->assertContains((string) self::$budgetId, array_map('strval', $this->readableIds(User::ID_SUPER_ADMIN)));

		$budget = SpecialLeaveBudget::findById(self::$budgetId);
		$this->assertSame(Acl::LEVEL_MANAGE, $budget->getPermissionLevel());
	}
}
