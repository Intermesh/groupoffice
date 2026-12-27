<?php

namespace go\modules\business\business\model;

use go\core\auth\TemporaryState;
use go\core\controller\User as UserController;
use go\core\model\Module;
use go\core\model\User;
use go\core\TemplateParser;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * The hourly costs of an employee say what somebody earns. Colleagues may not see them.
 */
class EmployeePrivatePropertiesTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;
	/** @var User[] */
	private static array $users = [];

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			self::installModuleTables('business', 'business', go()->getEnvironment()->getInstallPath() . '/go/modules/business/business/install/install.sql');

			foreach (['employee', 'colleague', 'manager'] as $key) {
				$name = uniqid($key);
				$user = new User();
				$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$key] = $user;
			}
			$business = new Business();
			$business->name = uniqid('employees');
			if (!$business->save()) {
				throw new \Exception($business->getValidationErrorsAsString());
			}
			go()->getDbConnection()->insert('business_employee', ['id' => self::$users['employee']->id, 'businessId' => $business->id, 'hourlyCosts' => 55.5, 'hourlyRevenue' => 120, 'employeeNumber' => 'E1'])->execute();
			go()->getDbConnection()->insert('business_employee', ['id' => self::$users['manager']->id, 'businessId' => $business->id])->execute();
			go()->getDbConnection()->insert('business_manager', ['subjectId' => self::$users['employee']->id, 'managerId' => self::$users['manager']->id])->execute();
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach (self::$users as $user) {
			User::delete(['id' => $user->id]);
		}
		self::$users = [];
		(new \ReflectionProperty(Module::class, 'userRightsCache'))->setValue(null, []);
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		self::revokeModuleRights('business', 'business', self::$users['colleague']);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private function employee(int $actingUserId): array
	{
		self::actAs($actingUserId);
		$result = json_decode(json_encode((new UserController())->get(['ids' => [self::$users['employee']->id]])->getArray()), true);
		return $result['list'][0]['employee'];
	}

	public function testColleaguesDontSeeTheRates(): void
	{
		$employee = $this->employee(self::$users['colleague']->id);

		foreach (['hourlyCosts', 'hourlyRevenue', 'employeeNumber', 'activityRates'] as $prop) {
			$this->assertNull($employee[$prop], $prop);
		}
		// Other parts of GroupOffice need these
		$this->assertEquals(self::$users['employee']->id, $employee['id']);
		$this->assertArrayHasKey('timeClosedUntil', $employee);
		$this->assertCount(1, $employee['managers']);
	}

	public function testTheEmployeeManagerAndAdministratorSeeTheRates(): void
	{
		foreach ([self::$users['employee']->id, self::$users['manager']->id, User::ID_SUPER_ADMIN] as $userId) {
			$employee = $this->employee($userId);
			$this->assertEquals(55.5, $employee['hourlyCosts']);
			$this->assertEquals(120, $employee['hourlyRevenue']);
			$this->assertSame('E1', $employee['employeeNumber']);
			$this->assertSame([], $employee['activityRates']);
		}
	}

	public function testUsersWhoManageEmployeesSeeTheRates(): void
	{
		self::grantModuleRights('business', 'business', self::$users['colleague'], ['mayManageEmployees']);
		$this->assertEquals(55.5, $this->employee(self::$users['colleague']->id)['hourlyCosts']);
	}

	public function testTemplatesDontShowTheRates(): void
	{
		$tpl = '[assign u = id | entity:User]{{u.employee.hourlyCosts}}';

		self::actAs(self::$users['colleague']->id);
		$this->assertSame('', (new TemplateParser())->addModel('id', self::$users['employee']->id)->parse($tpl));

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertSame('55.5', (new TemplateParser())->addModel('id', self::$users['employee']->id)->parse($tpl));
	}

	/**
	 * Everybody who may see the user can read its history
	 */
	public function testHistoryMasksTheRates(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		// Reading the user through the API leaves a statement that only gives read only employees in this version
		\go\core\orm\Property::clearCachedRelationStmts();
		$user = User::findById(self::$users['employee']->id);
		$user->employee->hourlyCosts = 77.25;
		$user->employee->timeClosedUntil = new \go\core\util\DateTime('2030-01-01');

		$log = $user->historyLog()['employee'];

		$this->assertSame(['MASKED', 'MASKED'], [$log[0]['hourlyCosts'], $log[1]['hourlyCosts']]);
		$this->assertArrayHasKey('timeClosedUntil', $log[1]);
		$this->assertStringNotContainsString('77.25', json_encode($log));

		$new = User::findById(self::$users['colleague']->id);
		$new->employee = (new Employee($new))->setValues(['id' => $new->id, 'businessId' => '1', 'hourlyCosts' => 77.25]);
		$this->assertStringNotContainsString('77.25', json_encode($new->historyLog()));
	}

	/**
	 * Sorting by costs would show who has the highest
	 */
	public function testColleaguesCantSortByTheRates(): void
	{
		$sort = function (int $userId): string {
			self::actAs($userId);
			$query = User::find();
			\go\modules\business\business\Module::onUserSort($query, new \go\core\util\ArrayObject(['employee.hourlyCosts' => 'DESC']));
			return json_encode($query->getOrderBy());
		};
		$this->assertStringNotContainsString('hourlyCosts', $sort(self::$users['colleague']->id));
		$this->assertStringContainsString('hourlyCosts', $sort(User::ID_SUPER_ADMIN));
	}
}
