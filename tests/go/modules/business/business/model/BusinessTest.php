<?php
namespace go\modules\business\business\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * A business deletes the items of the finance and catalog modules only when those are installed #38444
 */
class BusinessTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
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
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
	}

	public function testDeleteWithoutFinanceAndCatalogInstalled(): void
	{
		if (\go\core\model\Module::isInstalled('business', 'finance')) {
			// The upgrade test database has finance installed
			$this->markTestSkipped('The finance module is installed');
		}

		$business = new Business();
		$business->name = uniqid('business');
		$this->assertTrue($business->save(), $business->getValidationErrorsAsString());

		$this->assertTrue(Business::delete(['id' => $business->id]));
		$this->assertNull(Business::findById($business->id));
	}
}
