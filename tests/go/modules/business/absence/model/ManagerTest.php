<?php
namespace go\modules\business\absence\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * Users with the "mayManageLeave" right of the absence module manage the leave of all employees. Other users only
 * manage the leave of the employees they are a manager of.
 */
class ManagerTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	/** An employee that nobody manages */
	private static User $employee;
	/** An employee that manages nobody */
	private static User $colleague;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'registration', $path . 'registration/install/install.sql');
			self::installModuleTables('business', 'absence', $path . 'absence/install/install.sql');

			self::$employee = self::createEmployee('leaveemployee');
			self::$colleague = self::createEmployee('leavecolleague');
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

	/**
	 * Create a user with an employee record
	 */
	private static function createEmployee(string $prefix): User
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

		// The employee record needs a business. Only the record itself is used here.
		$db = go()->getDbConnection();
		$oldFKchecks = $db->foreignKeyChecks(false);
		try {
			$db->insert('business_employee', ['id' => $user->id, 'businessId' => 1])->execute();
		} finally {
			if ($oldFKchecks) {
				$db->foreignKeyChecks(true);
			}
		}
		return $user;
	}

	private static function cleanUp(): void
	{
		// The employee records are deleted with the users
		if (isset(self::$employee)) {
			User::delete(['id' => self::$employee->id]);
		}
		if (isset(self::$colleague)) {
			User::delete(['id' => self::$colleague->id]);
		}
		self::uninstallModuleTables();
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::revokeModuleRights('business', 'absence', self::$colleague);
	}

	/**
	 * The user IDs Manager::getSubjects() returns for the current user
	 *
	 * @return string[]
	 */
	private function subjectIds(): array
	{
		return array_map(fn(User $u): string => (string) $u->id, Manager::getSubjects()->all());
	}

	public function testWithoutRightManagesOnlyOwnSubjects(): void
	{
		self::grantModuleRights('business', 'absence', self::$colleague, []);
		go()->setAuthState(new TemporaryState(self::$colleague->id));

		$this->assertFalse(Manager::managesEmployee(self::$employee->id));
		$this->assertNotContains((string) self::$employee->id, $this->subjectIds());
	}

	public function testMayManageLeaveManagesAllEmployees(): void
	{
		self::grantModuleRights('business', 'absence', self::$colleague, ['mayManageLeave']);
		go()->setAuthState(new TemporaryState(self::$colleague->id));

		$this->assertTrue(Manager::managesEmployee(self::$employee->id));
		$this->assertContains((string) self::$employee->id, $this->subjectIds());
	}
}
