<?php

namespace go\modules\legacy\scanbox\controller;

use GO\Base\Exception\AccessDenied;
use GO\Files\Model\Folder;
use GO\Scanbox\Controller\ScanboxController;
use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\model\User;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\TestCase;

/**
 * Scanned files are moved from the scan folder of the user to a folder of the files module. The user must be able to
 * add files to that folder, and only files of the scan folder are moved.
 */
class ScanboxControllerTest extends TestCase
{
	private static User $user;
	private static User $other;
	/** @var Folder[] */
	private static array $homeFolders = [];

	private $authState;
	private string $scanFolder;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(ScanboxController::class)) {
			self::markTestSkipped('The scanbox module is required');
		}
		try {
			self::$user = self::createUser('scanboxuser');
			self::$other = self::createUser('scanboxother');
			foreach ([self::$user, self::$other] as $user) {
				self::actAs($user->id);
				self::$homeFolders[] = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk($user->id));
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach (self::$homeFolders as $folder) {
			$folder->delete(true);
		}
		self::$homeFolders = [];
		$ids = [];
		foreach (['user', 'other'] as $name) {
			if (isset(self::$$name)) {
				$ids[] = self::$$name->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(self::$user->id);

		$scanFolder = (new \ReflectionMethod(ScanboxController::class, '_getUserScanfolder'))->invoke($this->controller());
		if (!is_dir($scanFolder)) {
			mkdir($scanFolder, 0777, true);
		}
		$this->scanFolder = $scanFolder;
		file_put_contents($this->scanFolder . '/scan.pdf', 'scanned');
	}

	protected function tearDown(): void
	{
		@unlink($this->scanFolder . '/scan.pdf');
		self::actAs(User::ID_SUPER_ADMIN);
		go()->setAuthState($this->authState);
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
			throw new \Exception(var_export($user->getValidationErrors(), true));
		}
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function controller(): ScanboxController
	{
		// The constructor checks the license of the module
		return (new \ReflectionClass(ScanboxController::class))->newInstanceWithoutConstructor();
	}

	private function move(string $target, string $name = 'scan', string $extension = 'pdf'): array
	{
		return (new \ReflectionMethod(ScanboxController::class, 'actionMove'))->invoke($this->controller(), [
			'files' => json_encode([['checked' => true, 'name' => $name, 'extension' => $extension]]),
			'target' => $target
		]);
	}

	public function testMoveToOwnFolder(): void
	{
		$target = FilesService::system()->folderPath(self::$homeFolders[0]->id);

		$this->assertTrue($this->move($target)['success']);

		$this->assertFileDoesNotExist($this->scanFolder . '/scan.pdf');
		$file = FilesService::system()->findFileInFolder(self::$homeFolders[0]->id, 'scan.pdf');
		$this->assertNotNull($file);
		$this->assertSame('scanned', FilesService::system()->contents($file->id));
	}

	public function testMoveToFolderOfAnotherUserIsRefused(): void
	{
		$target = FilesService::system()->folderPath(self::$homeFolders[1]->id);

		try {
			$this->move($target);
			$this->fail('A scan was moved to the folder of another user');
		} catch (Forbidden) {
		}
		$this->assertFileExists($this->scanFolder . '/scan.pdf');
		$this->assertNull(FilesService::system()->findFileInFolder(self::$homeFolders[1]->id, 'scan.pdf'));
	}

	public function testNameOutsideTheScanFolderIsRefused(): void
	{
		$target = FilesService::system()->folderPath(self::$homeFolders[0]->id);

		$this->expectException(AccessDenied::class);
		$this->move($target, '../scanbox/scan', 'pdf');
	}
}
