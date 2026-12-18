<?php

namespace go\modules\legacy\scanbox;

use GO\Base\Exception\AccessDenied;
use GO\Files\Model\Folder;
use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use GO\Scanbox\Controller\ScanboxController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scan box takes the names of the files and where they go from the client: only files directly in the scan folder
 * of the user may be used, and they may only go to items and folders the user may write in
 */
class ScanboxControllerTest extends TestCase
{
	private static User $user;
	private static User $owner;
	private static NoteBook $noteBook;
	private static Note $note;
	private $authState;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(ScanboxController::class)) {
			self::markTestSkipped('The scanbox module is not available');
		}
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$user = self::newUser();
			self::$owner = self::newUser();

			// a note book and note of the other user, which the user can't see
			go()->setAuthState(new TemporaryState(self::$owner->id));
			self::$noteBook = new NoteBook();
			self::$noteBook->name = uniqid('scanbox');
			self::assertTrue(self::$noteBook->save(), var_export(self::$noteBook->getValidationErrors(), true));
			self::$note = new Note();
			self::$note->noteBookId = self::$noteBook->id;
			self::$note->name = 'scanbox';
			self::$note->content = 'scanbox';
			self::assertTrue(self::$note->save(), var_export(self::$note->getValidationErrors(), true));
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset(self::$noteBook)) {
			NoteBook::delete(['id' => self::$noteBook->id]);
		}
		$ids = [];
		foreach (['user', 'owner'] as $name) {
			if (isset(self::$$name)) {
				$ids[] = self::$$name->id;
				// the move tests create the home folders, which deleting the user keeps
				$homeFolder = Folder::model()->findByPath(self::$$name->homeDir);
				if ($homeFolder) {
					$homeFolder->delete(true);
				}
				// and the scan folder of testEmailBlobs() in it, also when the home folder isn't in the files module
				$homeDir = new \go\core\fs\Folder(\GO::config()->file_storage_path . self::$$name->homeDir);
				if ($homeDir->exists()) {
					$homeDir->delete();
				}
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
		go()->setAuthState($authState);
	}

	private static function newUser(): User
	{
		$name = uniqid('scanbox');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		return $user;
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(self::$user->id));
		\GO::session()->setCurrentUser(self::$user->id);
	}

	protected function tearDown(): void
	{
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		go()->setAuthState($this->authState);
	}

	/**
	 * Call a protected action of the controller as the user
	 */
	private function action(string $action, array $params): array
	{
		$method = new \ReflectionMethod(ScanboxController::class, 'action' . $action);
		return $method->invoke(new ScanboxController(), $params);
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

	public function testEmailBlobs(): void
	{
		$scanFolder = (new \ReflectionMethod(ScanboxController::class, '_getUserScanfolder'))->invoke(new ScanboxController());
		$created = !is_dir($scanFolder);
		if ($created) {
			mkdir($scanFolder, 0777, true);
		}
		$content = '%PDF ' . uniqid();
		file_put_contents($scanFolder . '/scan.pdf', $content);
		try {
			$response = $this->action('EmailBlobs', ['files' => json_encode([
				['name' => 'scan', 'extension' => 'pdf', 'checked' => true],
				['name' => 'missing', 'extension' => 'pdf', 'checked' => true],
				['name' => 'other', 'extension' => 'pdf', 'checked' => false]
			])]);

			$this->assertCount(1, $response['results']);
			$this->assertSame(sha1($content), $response['results'][0]['id']);
			$this->assertSame('scan.pdf', $response['results'][0]['name']);
			$this->assertSame(strlen($content), $response['results'][0]['size']);
			$this->assertFileDoesNotExist($scanFolder . '/scan.pdf', 'The scan leaves the scan folder');
			$this->assertSame($content, file_get_contents(\go\core\fs\Blob::findById(sha1($content))->path()));
		} finally {
			\go\core\fs\Blob::delete(['id' => sha1($content)]);
			@unlink($scanFolder . '/scan.pdf');
			if ($created) {
				rmdir($scanFolder);
			}
		}
	}

	public function testEmailBlobsRefusesAPath(): void
	{
		$this->expectException(AccessDenied::class);
		$this->action('EmailBlobs', ['files' => json_encode([['name' => '../../config', 'extension' => 'php', 'checked' => true]])]);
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

	/**
	 * Call an action that must be refused. Linking and moving refuse in the files service, which throws its own
	 * exceptions: a folder the user can't see is not found.
	 */
	private function assertRefused(string $action, array $params): void
	{
		try {
			$this->action($action, $params);
			$this->fail($action . ' was not refused');
		} catch (AccessDenied|\go\core\exception\Forbidden|\go\core\exception\NotFound $e) {
			$this->addToAssertionCount(1);
		}
	}

	public function testLinkOnlyToAnItemTheUserMayWrite(): void
	{
		$this->assertRefused('Link', [
			'files' => json_encode([['name' => 'scan', 'extension' => 'pdf', 'checked' => false]]),
			'model_name' => 'Note',
			'model_id' => self::$note->id
		]);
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
			'model_id' => self::$note->id
		]);
	}

	public static function moveTargets(): array
	{
		return [
			'outside the files' => ['../../../etc'],
			'a folder that does not exist' => ['users/' . uniqid('nobody')],
			'the home folder of another user' => [null],
		];
	}

	#[DataProvider('moveTargets')]
	public function testMoveOnlyToAFolderTheUserMayWrite(?string $target): void
	{
		if ($target === null) {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
			$target = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id))->path;
			go()->setAuthState(new TemporaryState(self::$user->id));
			\GO::session()->setCurrentUser(self::$user->id);
		}
		$this->assertRefused('Move', [
			'files' => json_encode([['name' => 'scan', 'extension' => 'pdf', 'checked' => false]]),
			'target' => $target
		]);
	}

	public function testMoveToTheOwnHomeFolder(): void
	{
		$target = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$user->id))->path;
		$response = $this->action('Move', [
			'files' => json_encode([['name' => 'scan', 'extension' => 'pdf', 'checked' => false]]),
			'target' => $target
		]);
		$this->assertTrue($response['success']);
	}
}
