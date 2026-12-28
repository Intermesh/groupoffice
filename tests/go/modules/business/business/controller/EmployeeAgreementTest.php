<?php

namespace go\modules\business\business\controller;

use go\core\auth\TemporaryState;
use go\core\model\Module;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\business\business\model\Business;
use go\modules\business\business\model\EmployeeAgreement as Agreement;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * An agreement has the working hours and hour budgets of an employee. Colleagues may not see it.
 */
class EmployeeAgreementTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;
	/** @var User[] */
	private static array $users = [];

	private Agreement $agreement;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'registration', $path . 'registration/install/install.sql');

			$business = new Business();
			$business->name = uniqid('agreements');
			if (!$business->save()) {
				throw new \Exception($business->getValidationErrorsAsString());
			}
			foreach (['employee', 'colleague', 'manager'] as $key) {
				$name = uniqid($key);
				$user = new User();
				$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$key] = $user;
				go()->getDbConnection()->insert('business_employee', ['id' => $user->id, 'businessId' => $business->id])->execute();
			}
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

	protected function setUp(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach (self::$users as $user) {
			self::grantModuleRights('business', 'business', $user, []);
		}
		$this->agreement = new Agreement();
		$this->agreement->setValues(['employeeId' => self::$users['employee']->id, 'start' => new DateTime('2030-01-01'), 'mo' => 480]);
		$this->assertTrue($this->agreement->save(), $this->agreement->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach (self::$users as $user) {
			self::revokeModuleRights('business', 'business', $user);
			self::revokeModuleRights('business', 'registration', $user);
		}
		Agreement::delete(['employeeId' => array_map(fn(User $u) => $u->id, array_values(self::$users))]);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/**
	 * Without a license the module is only available to administrators, so the constructor is skipped as if the user may
	 * use the module.
	 */
	private static function controller(): EmployeeAgreement
	{
		return (new \ReflectionClass(EmployeeAgreement::class))->newInstanceWithoutConstructor();
	}

	/**
	 * @return bool[] Found by [get with ID, get all, query]
	 */
	private function visibleFor(int $userId): array
	{
		self::actAs($userId);
		$controller = self::controller();
		$id = $this->agreement->id;
		$ids = fn($result) => array_map(fn($item) => (string) (is_array($item) ? $item['id'] : $item->id), json_decode(json_encode($result->getArray()))->list);
		return [
			in_array($id, $ids($controller->get(['ids' => [$id]]))),
			in_array($id, $ids($controller->get([]))),
			in_array($id, $controller->query(['filter' => ['employeeId' => self::$users['employee']->id]])->getArray()['ids'])
		];
	}

	private function update(int $userId, array $values): bool
	{
		self::actAs($userId);
		$result = self::controller()->set(['update' => [$this->agreement->id => $values]])->getArray();
		return array_key_exists($this->agreement->id, $result['updated'] ?? []);
	}

	private function create(int $userId, string $employee): bool
	{
		self::actAs($userId);
		$result = self::controller()->set(['create' => ['new' => ['employeeId' => self::$users[$employee]->id, 'start' => '2031-01-01']]])->getArray();
		return isset($result['created']['new']);
	}

	private function destroy(int $userId): bool
	{
		self::actAs($userId);
		return in_array($this->agreement->id, self::controller()->set(['destroy' => [$this->agreement->id]])->getArray()['destroyed'] ?? []);
	}

	public function testColleagueHasNoAccess(): void
	{
		$colleague = self::$users['colleague']->id;
		$this->assertSame([false, false, false], $this->visibleFor($colleague));
		$this->assertFalse($this->update($colleague, ['mo' => 60]));
		$this->assertFalse($this->create($colleague, 'employee'));
		$this->assertFalse($this->create($colleague, 'colleague'));
		$this->assertFalse($this->destroy($colleague));
	}

	public function testEmployeeCanOnlyRead(): void
	{
		$employee = self::$users['employee']->id;
		$this->assertSame([true, true, true], $this->visibleFor($employee));
		$this->assertFalse($this->update($employee, ['mo' => 60]));
		$this->assertFalse($this->create($employee, 'employee'));
		$this->assertFalse($this->destroy($employee));
	}

	public function testManagerCanChangeTheAgreementsOfTheirEmployees(): void
	{
		$manager = self::$users['manager']->id;
		$this->assertSame([true, true, true], $this->visibleFor($manager));
		$this->assertTrue($this->update($manager, ['mo' => 60]));
		$this->assertFalse($this->update($manager, ['employeeId' => self::$users['colleague']->id]), 'Not an employee of the manager');
		$this->assertTrue($this->create($manager, 'employee'));
		$this->assertFalse($this->create($manager, 'colleague'));
		$this->assertTrue($this->destroy($manager));
	}

	public function testUserWhoManagesEmployeesCanChangeAll(): void
	{
		self::grantModuleRights('business', 'business', self::$users['colleague'], ['mayManageEmployees']);
		$colleague = self::$users['colleague']->id;
		$this->assertSame([true, true, true], $this->visibleFor($colleague));
		$this->assertTrue($this->update($colleague, ['mo' => 60]));
		$this->assertTrue($this->create($colleague, 'manager'));
		$this->assertTrue($this->destroy($colleague));
	}

	public function testUserWhoManagesTimeRegistrationCanOnlyRead(): void
	{
		self::grantModuleRights('business', 'registration', self::$users['colleague'], ['mayManage']);
		$this->assertSame([true, true, true], $this->visibleFor(self::$users['colleague']->id));
		$this->assertFalse($this->update(self::$users['colleague']->id, ['mo' => 60]));
	}
}
