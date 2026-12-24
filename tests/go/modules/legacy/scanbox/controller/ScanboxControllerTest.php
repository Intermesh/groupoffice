<?php

namespace go\modules\legacy\scanbox\controller;

use GO\Base\Exception\AccessDenied;
use GO\Files\Model\Folder;
use GO\Scanbox\Controller\ScanboxController;
use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\service\FilesService;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\Attributes\DataProvider;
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

	private function action(string $action, array $params): array
	{
		return (new \ReflectionMethod(ScanboxController::class, 'action' . $action))->invoke($this->controller(), $params);
	}

	public static function names(): array
	{
		return [
			'a scan' => ['scan 1', 'pdf', true],
			'without an extension' => ['scan', null, true],
			'dots in the name' => ['scan.2026.12', 'pdf', true],
			'parent folder' => ['../../config', 'php', false],
			'parent folder as the extension' => ['scan', '/../../config.php', false],
			'absolute path' => ['/etc/passwd', null, false],
			'backslash' => ['..\\config', 'php', false],
			'only dots' => ['..', null, false],
			'empty' => ['', null, false],
			'null byte' => ["scan\0", 'pdf', false],
		];
	}

	#[DataProvider('names')]
	public function testOnlyFilesInTheScanFolder(string $name, ?string $extension, bool $allowed): void
	{
		$folder = '/var/lib/groupoffice/scanbox/user';
		if (!$allowed) {
			$this->expectException(AccessDenied::class);
		}
		$file = ScanboxController::scanFile($folder, $name, $extension);
		$this->assertSame($folder, dirname($file->path()));
	}

	public function testDeleteRefusesAPath(): void
	{
		$this->expectException(AccessDenied::class);
		$this->action('Delete', ['files' => json_encode([['name' => '../../config', 'extension' => 'php', 'checked' => true]])]);
	}

	public function testRenameRefusesAPath(): void
	{
		$this->expectException(AccessDenied::class);
		$this->action('Rename', ['originalName' => '../../config.php', 'newName' => 'scan.pdf']);
	}

	public function testLinkOnlyToAnItemTheUserMayWrite(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$noteBook = new NoteBook();
		$noteBook->name = uniqid('scanbox');
		$noteBook->setAcl([self::$user->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());
		$note = new Note();
		$note->noteBookId = $noteBook->id;
		$note->name = $note->content = 'scanbox';
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());
		// with a folder, reading the note is enough for the files service
		$note->createFilesFolder();
		self::actAs(self::$user->id);

		try {
			$this->expectException(AccessDenied::class);
			$this->action('Link', [
				'files' => json_encode([['name' => 'scan', 'extension' => 'pdf', 'checked' => false]]),
				'model_name' => 'Note',
				'model_id' => $note->id
			]);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			NoteBook::delete(['id' => $noteBook->id]);
		}
	}

	public static function linkModelNames(): array
	{
		return [
			'a class that is no entity' => ['ArrayObject'],
			'an unknown name' => ['NoSuchEntity'],
		];
	}

	#[DataProvider('linkModelNames')]
	public function testLinkOnlyToAnEntityType(string $modelName): void
	{
		$this->expectException(AccessDenied::class);
		$this->action('Link', [
			'files' => json_encode([['name' => 'scan', 'extension' => 'pdf', 'checked' => false]]),
			'model_name' => $modelName,
			'model_id' => 1
		]);
	}
}
