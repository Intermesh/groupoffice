<?php
namespace go\modules\business\approval\controller;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * The disapproval message can only be sent to employees the user manages, so the mail can't be used for anyone else
 */
class RegistrationTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private $authState;
	private User $user;

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'registration', $path . 'registration/install/install.sql');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails, and the module tables would stay behind
			self::uninstallModuleTables();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$name = uniqid('approvaluser');
		$this->user = new User();
		$this->user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), $this->user->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::revokeModuleRights('business', 'registration', $this->user);
		User::delete(['id' => $this->user->id]);
		go()->setAuthState($this->authState);
	}

	public function testOnlyEmployeesTheUserManages(): void
	{
		go()->setAuthState(new TemporaryState($this->user->id));
		$controller = (new \ReflectionClass(Registration::class))->newInstanceWithoutConstructor();

		$this->expectException(Forbidden::class);
		$controller->sendDisapprovalMail(['message' => 'Hello', 'employeeIds' => [User::ID_SUPER_ADMIN]]);
	}

	/**
	 * @return array [rights, may send the message to every employee]
	 */
	public static function rights(): array
	{
		return [
			'module access only' => [[], false],
			'mayManage only' => [['mayManage'], false],
			'mayManageRegistrations' => [['mayManageRegistrations'], true],
		];
	}

	/**
	 * Only the "mayManageRegistrations" right of the registration module allows every employee. "mayManage" is for the
	 * module settings. The employee doesn't exist, so with the right it fails with NotFound and no message is sent.
	 */
	#[DataProvider('rights')]
	public function testRegistrationRights(array $rights, bool $allowed): void
	{
		self::grantModuleRights('business', 'registration', $this->user, $rights);
		go()->setAuthState(new TemporaryState($this->user->id));
		$controller = (new \ReflectionClass(Registration::class))->newInstanceWithoutConstructor();

		$this->expectException($allowed ? NotFound::class : Forbidden::class);
		$controller->sendDisapprovalMail(['message' => 'Hello', 'employeeIds' => [999999999]]);
	}
}
