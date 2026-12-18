<?php
namespace go\modules\legacy\licenses;

use GO\Base\Exception\AccessDenied;
use GO\Licenses\Controller\PackageController;
use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Packages have no ACL, so only managers of the licenses module may change them. New packages can't be added.
 */
class PackageControllerTest extends TestCase
{
	private $authState;
	private User $user;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$name = uniqid('licuser');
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
		$this->actAs(User::ID_SUPER_ADMIN);
		User::delete(['id' => $this->user->id]);
		go()->setAuthState($this->authState);
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	public function testDownloadPackageFileIsNotForGuests(): void
	{
		// Packages need a license, so only logged in users with access to the licenses module may download them
		$method = new \ReflectionMethod(PackageController::class, 'allowGuests');
		$this->assertNotContains('downloadpackagefile', $method->invoke(new PackageController()));
	}

	public static function manageActions(): array
	{
		return [
			['actionSubmitMultiple', [[]]],
			['actionImport', [[]]],
			['actionEmailOwners', [['packages' => '[]']]],
		];
	}

	/**
	 * Packages have no ACL. Changing them and reading the e-mail addresses of their owners is for managers of the module.
	 */
	#[DataProvider('manageActions')]
	public function testManageActionsAreOnlyForManagers(string $action, array $args): void
	{
		$this->actAs($this->user->id);
		$method = new \ReflectionMethod(PackageController::class, $action);
		ob_start();
		try {
			$method->invokeArgs(new PackageController(), $args);
			$this->fail($action . ' was allowed for a user');
		} catch (AccessDenied $e) {
			$this->assertTrue(true);
		} finally {
			ob_end_clean();
			$this->actAs(User::ID_SUPER_ADMIN);
		}
	}

	public function testSavingAPackageIsOnlyForManagers(): void
	{
		$this->actAs($this->user->id);
		$response = [];
		$model = null;
		$params = [];
		try {
			(new PackageController())->beforeSubmit($response, $model, $params);
			$this->fail('A user saved a package');
		} catch (AccessDenied $e) {
			$this->assertTrue(true);
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
		}
	}

	public function testNewPackagesCantBeAdded(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$response = [];
		// The licenses module isn't installed in the tests, so stand in for a new package
		$model = new class { public bool $isNew = true; };
		$params = [];
		$this->expectExceptionMessage("New packages can't be added");
		(new PackageController())->beforeSubmit($response, $model, $params);
	}

	public function testAdministratorsMayManagePackages(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$method = new \ReflectionMethod(PackageController::class, 'checkManagePermission');
		$method->invoke(new PackageController());
		$this->assertTrue(true);
	}
}
