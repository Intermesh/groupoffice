<?php
namespace go\modules\business\registration\model;

use go\core\auth\TemporaryState;
use go\core\db\Query;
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
 * Only administrators and users with the "mayManageRegistrations" right may see and change the registrations of every
 * employee. The "mayManage" right only allows changing the module settings and permissions.
 */
class RegistrationTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static User $user;
	private static int $leaveActivityId;
	private $authState;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'registration', $path . 'registration/install/install.sql');

			go()->getDbConnection()->insert('business_activity', ['type' => Activity::TYPE_LEAVE, 'code' => 'TESTLEAVE', 'name' => 'Test leave', 'units' => 1])->execute();
			self::$leaveActivityId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

			$name = uniqid('regmodeluser');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			if (!self::$user->save()) {
				throw new \Exception(self::$user->getValidationErrorsAsString());
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails, and the module tables would stay behind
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

	private static function cleanUp(): void
	{
		if (isset(self::$user->id)) {
			self::revokeModuleRights('business', 'registration', self::$user);
			User::delete(['id' => self::$user->id]);
		}
		if (isset(self::$leaveActivityId)) {
			go()->getDbConnection()->delete('business_activity', ['id' => self::$leaveActivityId])->execute();
		}
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::revokeModuleRights('business', 'registration', self::$user);
		go()->setAuthState($this->authState);
	}

	/**
	 * @return array [rights, may manage all registrations]
	 */
	public static function rights(): array
	{
		return [
			'module access only' => [[], false],
			'mayManage only' => [['mayManage'], false],
			'mayManageRegistrations' => [['mayManageRegistrations'], true],
		];
	}

	#[DataProvider('rights')]
	public function testRegistrationsOfAllEmployees(array $rights, bool $allowed): void
	{
		self::grantModuleRights('business', 'registration', self::$user, $rights);

		$query = (new Query())->from('business_registration_registration', 'r');
		Registration::applyEmployeeAcl($query, 'r.employeeId', self::$user->id);

		$this->assertSame($allowed, Registration::mayManageAll(self::$user->id));
		$this->assertSame($allowed, empty($query->getWhere()), "Only with the right all registrations may be read");
	}

	#[DataProvider('rights')]
	public function testCreateForOtherEmployee(array $rights, bool $allowed): void
	{
		self::grantModuleRights('business', 'registration', self::$user, $rights);
		go()->setAuthState(new TemporaryState(self::$user->id));

		$registration = new Registration();
		$registration->employeeId = (string) User::ID_SUPER_ADMIN;
		$registration->activityId = (string) self::$leaveActivityId;

		$this->assertSame($allowed, $registration->hasPermissionLevel(Acl::LEVEL_CREATE));
	}

	/**
	 * Employees may always request leave for themselves
	 */
	public function testCreateForSelf(): void
	{
		self::grantModuleRights('business', 'registration', self::$user, []);
		go()->setAuthState(new TemporaryState(self::$user->id));

		$registration = new Registration();
		$registration->employeeId = (string) self::$user->id;
		$registration->activityId = (string) self::$leaveActivityId;

		$this->assertTrue($registration->hasPermissionLevel(Acl::LEVEL_CREATE));
	}

	/**
	 * Approving a registration of another employee is an update, so it needs the "mayManageRegistrations" right. The
	 * denied case can't be tested here: it checks the "employee" relation of the user, which is only added when the
	 * business module is loaded. {@see testRegistrationsOfAllEmployees()} covers the right check itself.
	 */
	public function testApproveRegistrationOfOtherEmployee(): void
	{
		self::grantModuleRights('business', 'registration', self::$user, ['mayManageRegistrations']);

		go()->getDbConnection()->insert('business_registration_registration', [
			'employeeId' => User::ID_SUPER_ADMIN,
			'activityId' => self::$leaveActivityId,
			'status' => Registration::STATUS_OPEN,
			'startDate' => '2024-01-01',
			'endDate' => '2024-01-01',
			'bookedMinutes' => 60,
			'hourlyCosts' => 0,
			'hourlyRevenue' => 0,
			'modifiedAt' => '2024-01-01 00:00:00',
			'comment' => ''
		])->execute();
		$id = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		try {
			go()->setAuthState(new TemporaryState(self::$user->id));
			$registration = Registration::findById($id);
			$this->assertSame(Acl::LEVEL_MANAGE, $registration->getPermissionLevel());
		} finally {
			go()->getDbConnection()->delete('business_registration_registration', ['id' => $id])->execute();
		}
	}

	/**
	 * @return array [who approves, rights, is their own manager, allowed]
	 */
	public static function approvers(): array
	{
		return [
			'employee' => ['employee', [], false, false],
			'employee with mayManage' => ['employee', ['mayManage'], false, false],
			'employee who is their own manager' => ['employee', [], true, true],
			'mayManageRegistrations' => ['employee', ['mayManageRegistrations'], false, true],
			'administrator' => ['admin', [], false, true],
		];
	}

	/**
	 * Only a manager of the employee, a user with the "mayManageRegistrations" right or an administrator may change the
	 * status of a registration from open to approved.
	 */
	#[DataProvider('approvers')]
	public function testApproveOpenRegistration(string $who, array $rights, bool $ownManager, bool $allowed): void
	{
		self::grantModuleRights('business', 'registration', self::$user, $rights);

		$db = go()->getDbConnection();
		$db->insert('business_registration_registration', [
			'employeeId' => self::$user->id,
			'activityId' => self::$leaveActivityId,
			'status' => Registration::STATUS_OPEN,
			'startDate' => '2024-01-02',
			'endDate' => '2024-01-02',
			'bookedMinutes' => 60,
			'hourlyCosts' => 0,
			'hourlyRevenue' => 0,
			'modifiedAt' => '2024-01-02 00:00:00',
			'comment' => ''
		])->execute();
		$id = (int) $db->getPDO()->lastInsertId();

		if ($ownManager) {
			// The manager link needs employee records with a business. Only the link itself is checked.
			$oldFKchecks = $db->foreignKeyChecks(false);
			$db->insert('business_manager', ['subjectId' => self::$user->id, 'managerId' => self::$user->id])->execute();
			if ($oldFKchecks) {
				$db->foreignKeyChecks(true);
			}
		}

		try {
			go()->setAuthState(new TemporaryState($who === 'admin' ? User::ID_SUPER_ADMIN : self::$user->id));
			$registration = Registration::findById($id);
			$registration->status = Registration::STATUS_APPROVED;

			$this->assertSame($allowed, $registration->save(), $registration->getValidationErrorsAsString());
			if (!$allowed) {
				$this->assertArrayHasKey('status', $registration->getValidationErrors());
			}
		} finally {
			$db->delete('business_manager', ['subjectId' => self::$user->id, 'managerId' => self::$user->id])->execute();
			$db->delete('business_registration_registration', ['id' => $id])->execute();
		}
	}

	/**
	 * @return array [activity type, stored status, is their own manager, expected permission level]
	 */
	public static function decidedRegistrations(): array
	{
		return [
			'open leave' => [Activity::TYPE_LEAVE, Registration::STATUS_OPEN, false, Acl::LEVEL_DELETE],
			'approved leave' => [Activity::TYPE_LEAVE, Registration::STATUS_APPROVED, false, Acl::LEVEL_READ],
			'declined leave' => [Activity::TYPE_LEAVE, Registration::STATUS_DECLINED, false, Acl::LEVEL_READ],
			'approved special leave' => [Activity::TYPE_SPECIAL_LEAVE, Registration::STATUS_APPROVED, false, Acl::LEVEL_READ],
			'approved leave of their own manager' => [Activity::TYPE_LEAVE, Registration::STATUS_APPROVED, true, Acl::LEVEL_DELETE],
			'approved work' => [Activity::TYPE_WORK, Registration::STATUS_APPROVED, false, Acl::LEVEL_DELETE],
		];
	}

	/**
	 * Once a manager approved or declined a leave request, the employee may no longer change or delete it, like in the
	 * old leave days module. Changing the status or the activity in the same update doesn't unlock it.
	 */
	#[DataProvider('decidedRegistrations')]
	public function testEmployeeMayNotChangeDecidedLeave(int $activityType, int $status, bool $ownManager, int $expectedLevel): void
	{
		self::grantModuleRights('business', 'registration', self::$user, []);

		$db = go()->getDbConnection();
		$db->insert('business_activity', ['type' => $activityType, 'code' => 'T' . substr(uniqid(), -9), 'name' => 'Test activity', 'units' => 1])->execute();
		$activityId = (int) $db->getPDO()->lastInsertId();
		$db->insert('business_registration_registration', [
			'employeeId' => self::$user->id,
			'activityId' => $activityId,
			'status' => $status,
			'startDate' => '2024-01-04',
			'endDate' => '2024-01-04',
			'bookedMinutes' => 60,
			'hourlyCosts' => 0,
			'hourlyRevenue' => 0,
			'modifiedAt' => '2024-01-04 00:00:00',
			'comment' => ''
		])->execute();
		$id = (int) $db->getPDO()->lastInsertId();

		if ($ownManager) {
			$oldFKchecks = $db->foreignKeyChecks(false);
			$db->insert('business_manager', ['subjectId' => self::$user->id, 'managerId' => self::$user->id])->execute();
			if ($oldFKchecks) {
				$db->foreignKeyChecks(true);
			}
		}

		try {
			go()->setAuthState(new TemporaryState(self::$user->id));
			$registration = Registration::findById($id);
			$this->assertSame($expectedLevel, $registration->getPermissionLevel());

			// Reopening it or turning it into work in the same update must not make it writable
			$registration->setValues(['status' => Registration::STATUS_OPEN, 'activityId' => (string) self::$leaveActivityId, 'bookedMinutes' => 4800]);
			$this->assertSame($expectedLevel >= Acl::LEVEL_WRITE, $registration->hasPermissionLevel(Acl::LEVEL_WRITE));
		} finally {
			$db->delete('business_manager', ['subjectId' => self::$user->id, 'managerId' => self::$user->id])->execute();
			$db->delete('business_registration_registration', ['id' => $id])->execute();
			$db->delete('business_activity', ['id' => $activityId])->execute();
		}
	}

	/**
	 * An employee may not approve a declined registration either, for example declined work.
	 */
	public function testEmployeeMayNotApproveDeclinedRegistration(): void
	{
		self::grantModuleRights('business', 'registration', self::$user, []);

		$db = go()->getDbConnection();
		$db->insert('business_activity', ['type' => Activity::TYPE_WORK, 'code' => 'T' . substr(uniqid(), -9), 'name' => 'Test work', 'units' => 1])->execute();
		$activityId = (int) $db->getPDO()->lastInsertId();
		$db->insert('business_registration_registration', [
			'employeeId' => self::$user->id,
			'activityId' => $activityId,
			'status' => Registration::STATUS_DECLINED,
			'startDate' => '2024-01-05',
			'endDate' => '2024-01-05',
			'bookedMinutes' => 60,
			'hourlyCosts' => 0,
			'hourlyRevenue' => 0,
			'modifiedAt' => '2024-01-05 00:00:00',
			'comment' => ''
		])->execute();
		$id = (int) $db->getPDO()->lastInsertId();

		try {
			go()->setAuthState(new TemporaryState(self::$user->id));
			$registration = Registration::findById($id);
			$registration->status = Registration::STATUS_APPROVED;

			$this->assertFalse($registration->save());
			$this->assertArrayHasKey('status', $registration->getValidationErrors());
		} finally {
			$db->delete('business_registration_registration', ['id' => $id])->execute();
			$db->delete('business_activity', ['id' => $activityId])->execute();
		}
	}

	/**
	 * @return array [old activity type, new activity type, allowed]
	 */
	public static function activityChanges(): array
	{
		return [
			'work to leave' => [Activity::TYPE_WORK, Activity::TYPE_LEAVE, false],
			'work to special leave' => [Activity::TYPE_WORK, Activity::TYPE_SPECIAL_LEAVE, false],
			'leave to work' => [Activity::TYPE_LEAVE, Activity::TYPE_WORK, false],
			'special leave to work' => [Activity::TYPE_SPECIAL_LEAVE, Activity::TYPE_WORK, false],
			'work to other work' => [Activity::TYPE_WORK, Activity::TYPE_WORK, true],
			'leave to special leave' => [Activity::TYPE_LEAVE, Activity::TYPE_SPECIAL_LEAVE, true],
		];
	}

	/**
	 * An existing work registration can't get a leave activity, and leave can't get a work activity. This also applies
	 * to administrators.
	 */
	#[DataProvider('activityChanges')]
	public function testChangeActivityBetweenWorkAndLeave(int $oldType, int $newType, bool $allowed): void
	{
		$db = go()->getDbConnection();
		$activityIds = [];
		foreach ([$oldType, $newType] as $type) {
			$db->insert('business_activity', ['type' => $type, 'code' => 'T' . substr(uniqid(), -9), 'name' => 'Test activity', 'units' => 1])->execute();
			$activityIds[] = (int) $db->getPDO()->lastInsertId();
		}
		$db->insert('business_registration_registration', [
			'employeeId' => self::$user->id,
			'activityId' => $activityIds[0],
			'status' => Registration::STATUS_APPROVED,
			'startDate' => '2024-01-08',
			'endDate' => '2024-01-08',
			'bookedMinutes' => 60,
			'hourlyCosts' => 0,
			'hourlyRevenue' => 0,
			'modifiedAt' => '2024-01-08 00:00:00',
			'comment' => ''
		])->execute();
		$id = (int) $db->getPDO()->lastInsertId();

		try {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			$registration = Registration::findById($id);
			$registration->activityId = (string) $activityIds[1];

			$this->assertSame($allowed, $registration->save(), $registration->getValidationErrorsAsString());
			if (!$allowed) {
				$this->assertArrayHasKey('activityId', $registration->getValidationErrors());
			}
		} finally {
			$db->delete('business_registration_registration', ['id' => $id])->execute();
			$db->delete('business_activity', ['id' => $activityIds])->execute();
		}
	}

	/**
	 * @return array [who changes, expected status]
	 */
	public static function sicknessToLeave(): array
	{
		return [
			'employee' => ['employee', Registration::STATUS_OPEN],
			'administrator' => ['admin', Registration::STATUS_APPROVED],
		];
	}

	/**
	 * Sickness is stored as approved. When an employee changes it into leave, it's a leave request that waits for the
	 * manager, otherwise the employee would have approved leave without a manager.
	 */
	#[DataProvider('sicknessToLeave')]
	public function testSicknessThatBecomesLeaveIsOpen(string $who, int $expectedStatus): void
	{
		self::grantModuleRights('business', 'registration', self::$user, []);

		$db = go()->getDbConnection();
		$activityIds = [];
		foreach ([Activity::TYPE_ABSENCE, Activity::TYPE_LEAVE] as $type) {
			$db->insert('business_activity', ['type' => $type, 'code' => 'T' . substr(uniqid(), -9), 'name' => 'Test activity', 'units' => 1])->execute();
			$activityIds[] = (int) $db->getPDO()->lastInsertId();
		}
		$db->insert('business_registration_registration', [
			'employeeId' => self::$user->id,
			'activityId' => $activityIds[0],
			'status' => Registration::STATUS_APPROVED,
			'startDate' => '2024-01-09',
			'endDate' => '2024-01-09',
			'bookedMinutes' => 60,
			'hourlyCosts' => 0,
			'hourlyRevenue' => 0,
			'modifiedAt' => '2024-01-09 00:00:00',
			'comment' => ''
		])->execute();
		$id = (int) $db->getPDO()->lastInsertId();

		try {
			go()->setAuthState(new TemporaryState($who === 'admin' ? User::ID_SUPER_ADMIN : self::$user->id));
			$registration = Registration::findById($id);
			$registration->activityId = (string) $activityIds[1];

			$this->assertTrue($registration->save(), $registration->getValidationErrorsAsString());
			$this->assertSame($expectedStatus, (int) $db->selectSingleValue('status')->from('business_registration_registration')->where(['id' => $id])->single());
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			$db->delete('business_registration_registration', ['id' => $id])->execute();
			$db->delete('business_activity', ['id' => $activityIds])->execute();
		}
	}

	/**
	 * @return array [who creates, activity type, expected status]
	 */
	public static function creators(): array
	{
		return [
			'employee requests leave' => ['employee', Activity::TYPE_LEAVE, Registration::STATUS_OPEN],
			'employee requests special leave' => ['employee', Activity::TYPE_SPECIAL_LEAVE, Registration::STATUS_OPEN],
			'employee registers work' => ['employee', Activity::TYPE_WORK, Registration::STATUS_APPROVED],
			'administrator registers leave' => ['admin', Activity::TYPE_LEAVE, Registration::STATUS_APPROVED],
		];
	}

	/**
	 * A new leave registration of an employee is always open, also when the client sends "approved". Work and the
	 * registrations of managers keep their status.
	 */
	#[DataProvider('creators')]
	public function testNewLeaveRegistrationIsOpen(string $who, int $activityType, int $expectedStatus): void
	{
		self::grantModuleRights('business', 'registration', self::$user, []);

		$db = go()->getDbConnection();
		$db->insert('business_activity', ['type' => $activityType, 'code' => 'T' . substr(uniqid(), -9), 'name' => 'Test activity', 'units' => 1])->execute();
		$activityId = (int) $db->getPDO()->lastInsertId();

		$registration = new Registration();
		try {
			go()->setAuthState(new TemporaryState($who === 'admin' ? User::ID_SUPER_ADMIN : self::$user->id));
			$registration->setValues([
				'employeeId' => (string) self::$user->id,
				'activityId' => (string) $activityId,
				'status' => Registration::STATUS_APPROVED,
				'startDate' => new \DateTime('2024-01-03'),
				'bookedMinutes' => 60,
				'hourlyCosts' => 0,
				'hourlyRevenue' => 0,
				'comment' => 'Test'
			]);

			$this->assertTrue($registration->save(), $registration->getValidationErrorsAsString());
			$this->assertSame($expectedStatus, $registration->status);
		} finally {
			if (isset($registration->id)) {
				$db->delete('business_registration_registration', ['id' => $registration->id])->execute();
			}
			$db->delete('business_activity', ['id' => $activityId])->execute();
		}
	}
}
