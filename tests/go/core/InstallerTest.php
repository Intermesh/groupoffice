<?php

namespace go\core;

use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

class InstallerTest extends TestCase
{
	private $authState;
	private $databaseVersion;
	private array $userIds = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->databaseVersion = go()->getSettings()->databaseVersion;
	}

	protected function tearDown(): void
	{
		// Only changed in memory, never saved
		go()->getSettings()->databaseVersion = $this->databaseVersion;
		go()->setAuthState($this->authState);

		foreach ($this->userIds as $id) {
			User::delete(['id' => $id]);
		}
	}

	private function newUser(): User
	{
		$name = uniqid('inst');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		$this->userIds[] = $user->id;

		return $user;
	}

	private function setUpToDate(bool $upToDate): void
	{
		go()->getSettings()->databaseVersion = $upToDate ? go()->getVersion() : '0.0.1';
	}

	public function testUpToDateUpgradeIsDeniedForAnonymous(): void
	{
		$this->setUpToDate(true);
		go()->setAuthState(new TemporaryState());
		$this->assertFalse(go()->getInstaller()->isUpgradeAllowed());
	}

	public function testUpToDateUpgradeIsDeniedForNonAdmin(): void
	{
		$this->setUpToDate(true);
		go()->setAuthState((new TemporaryState())->setUser($this->newUser()));
		$this->assertFalse(go()->getInstaller()->isUpgradeAllowed());
	}

	public function testUpToDateUpgradeIsAllowedForAdmin(): void
	{
		$this->setUpToDate(true);
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->assertTrue(go()->getInstaller()->isUpgradeAllowed());
	}

	public function testPendingUpgradeIsAllowedForAnonymous(): void
	{
		$this->setUpToDate(false);
		go()->setAuthState(new TemporaryState());
		$this->assertTrue(go()->getInstaller()->isUpgradeAllowed());
	}

	/**
	 * Insert a module row directly, like one of an older version whose folder doesn't exist anymore
	 */
	private function insertModuleRow(string $package, string $name): int
	{
		go()->getDbConnection()->insert('core_module', ['package' => $package, 'name' => $name, 'version' => 0, 'enabled' => false])->execute();
		return (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	private function findModuleId(string $package, string $name): ?int
	{
		$id = (new db\Query)->selectSingleValue('id')->from('core_module')->where(['package' => $package, 'name' => $name])->single();
		return $id ? (int) $id : null;
	}

	private function skipWhenDocumentServerIsInstalled(): void
	{
		foreach ([['business', 'onlyoffice'], ['business', 'documentserver'], ['community', 'documentserver']] as [$package, $name]) {
			if ($this->findModuleId($package, $name)) {
				$this->markTestSkipped("The $package/$name module is installed");
			}
		}
	}

	public static function renamedModuleProvider(): array
	{
		return [
			'onlyoffice' => ['business', 'onlyoffice'],
			'documentserver of development versions' => ['business', 'documentserver'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('renamedModuleProvider')]
	public function testRenamedModuleKeepsItsId(string $package, string $name): void
	{
		$this->skipWhenDocumentServerIsInstalled();

		$id = $this->insertModuleRow($package, $name);
		try {
			$this->assertSame(1, go()->getInstaller()->renameModules());
			$this->assertNull($this->findModuleId($package, $name));
			// Settings, permissions and the ACL are linked by ID
			$this->assertSame($id, $this->findModuleId('community', 'documentserver'));

			$this->assertSame(0, go()->getInstaller()->renameModules(), 'Renaming again changed something');
		} finally {
			go()->getDbConnection()->delete('core_module', ['id' => $id])->execute();
		}
	}

	public function testModuleIsNotRenamedWhenTheNewNameIsInstalled(): void
	{
		$this->skipWhenDocumentServerIsInstalled();

		$oldId = $this->insertModuleRow('business', 'onlyoffice');
		$newId = $this->insertModuleRow('community', 'documentserver');
		try {
			$this->assertSame(0, go()->getInstaller()->renameModules());
			$this->assertSame($oldId, $this->findModuleId('business', 'onlyoffice'));
			$this->assertSame($newId, $this->findModuleId('community', 'documentserver'));
		} finally {
			go()->getDbConnection()->delete('core_module', ['id' => [$oldId, $newId]])->execute();
		}
	}

	/**
	 * The MCP module moved from business to community. Its keys, OAuth clients and permissions are linked by ID.
	 */
	public function testMovedMcpModuleKeepsItsId(): void
	{
		$id = $this->findModuleId('community', 'mcp');
		if (!$id || $this->findModuleId('business', 'mcp')) {
			$this->markTestSkipped('The mcp module isn\'t installed in community only');
		}

		// Like an installation of 26.0, where it was a business module
		go()->getDbConnection()->update('core_module', ['package' => 'business'], ['id' => $id])->execute();
		try {
			$this->assertSame(1, go()->getInstaller()->renameModules());
			$this->assertNull($this->findModuleId('business', 'mcp'));
			$this->assertSame($id, $this->findModuleId('community', 'mcp'));
		} finally {
			go()->getDbConnection()->update('core_module', ['package' => 'community'], ['id' => $id])->execute();
		}
	}

	public function testInstallationThatStoppedHalfwayIsRefused(): void
	{
		// installLegacy() stores the version as the last step of an installation
		go()->getSettings()->databaseVersion = null;

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('previous installation attempt failed');
		go()->getInstaller()->isValidDb();
	}
}
