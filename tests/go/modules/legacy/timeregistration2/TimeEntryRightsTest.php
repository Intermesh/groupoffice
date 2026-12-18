<?php
namespace go\modules\legacy\timeregistration2;

use GO\Base\Exception\AccessDenied;
use GO\Projects2\Projects2Module;
use GO\Timeregistration2\Controller\MonthController;
use GO\Timeregistration2\Controller\SettingsController;
use GO\Timeregistration2\Controller\WeekController;
use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * "Manage time entries" of the time registration allows approving time entries and booking time for other users.
 * "Manage" only allows changing the permissions of the module.
 */
class TimeEntryRightsTest extends TestCase
{
	use ModuleRightsTrait;

	private static $authState;
	private static User $user;
	private static bool $installedModule = false;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			// The module needs a license, which the tests don't have. Only the module record is needed.
			if (!\go\core\model\Module::findByName('legacy', 'timeregistration2', null)) {
				go()->getDbConnection()->insert('core_module', ['name' => 'timeregistration2', 'version' => 0, 'enabled' => 1])->execute();
				self::$installedModule = true;
				self::clearModuleCache();
			}

			$name = uniqid('tr2user');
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
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if (isset(self::$user)) {
			self::revokeModuleRights('legacy', 'timeregistration2', self::$user);
			User::delete(['id' => self::$user->id]);
		}
		if (self::$installedModule) {
			go()->getDbConnection()->delete('core_module', ['name' => 'timeregistration2', 'package' => null])->execute();
			self::$installedModule = false;
			self::clearModuleCache();
		}
		unset(\GO::session()->values['tr_active_user']);
		go()->setAuthState(self::$authState);
	}

	private static function clearModuleCache(): void
	{
		go()->getCache()->delete('module-legacy/timeregistration2');
		go()->getCache()->delete('module-/timeregistration2');
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * The rights to test and whether they allow managing the time entries of others
	 */
	private static function rights(): array
	{
		return [
			'Manage time entries' => [['mayManageTimeEntries'], true],
			'module access only' => [[], false],
			'Manage only' => [['mayManage'], false],
		];
	}

	/**
	 * Run an action as the user with the given rights. Returns false when the access was denied.
	 */
	private function allowed(array $rights, object $controller, string $action, array $params): bool
	{
		self::grantModuleRights('legacy', 'timeregistration2', self::$user, $rights);
		self::actAs(self::$user->id);
		ob_start();
		try {
			(new \ReflectionMethod($controller, $action))->invoke($controller, $params);
			return true;
		} catch (AccessDenied $e) {
			return false;
		} catch (\Exception $e) {
			// Past the permission check. Without the week or month the action throws an exception.
			$this->assertStringContainsString('required params', $e->getMessage());
			return true;
		} finally {
			ob_end_clean();
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	public function testApproveWeekAndMonth(): void
	{
		foreach (self::rights() as $label => [$rights, $expected]) {
			$this->assertSame($expected, $this->allowed($rights, new WeekController(), 'actionApprove', []), 'Approve week with ' . $label);
			$this->assertSame($expected, $this->allowed($rights, new MonthController(), 'actionApprove', []), 'Approve month with ' . $label);
		}
	}

	public function testBookForOtherUsers(): void
	{
		foreach (self::rights() as $label => [$rights, $expected]) {
			unset(\GO::session()->values['tr_active_user']);
			self::grantModuleRights('legacy', 'timeregistration2', self::$user, $rights);
			self::actAs(self::$user->id);
			try {
				ob_start();
				try {
					(new SettingsController())->actionChangeUser(['user_id' => User::ID_SUPER_ADMIN]);
				} finally {
					ob_end_clean();
				}

				$this->assertSame($expected, Projects2Module::mayManageTimeEntries(), $label);
				$this->assertSame($expected ? User::ID_SUPER_ADMIN : (int) self::$user->id, (int) Projects2Module::getActiveTimeregistrationUserId(), 'Active user with ' . $label);
			} finally {
				self::actAs(User::ID_SUPER_ADMIN);
			}
		}
	}

	/**
	 * The settings of the projects module may only be changed by its managers
	 */
	public function testSubmitSettings(): void
	{
		foreach (self::rights() as $label => [$rights]) {
			$this->assertFalse($this->allowed($rights, new SettingsController(), 'actionSubmit', []), 'Submit settings with ' . $label);
		}
	}
}
