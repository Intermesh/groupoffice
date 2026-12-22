<?php

namespace go\modules\legacy\assistant\controller;

use GO\Assistant\Controller\FileController;
use GO\Base\Exception\AccessDenied;
use GO\Base\Exception\NotFound;
use go\core\model\Acl;
use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\fs\File;
use go\core\model\Module;
use go\core\model\User;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\FolderInfo;
use PHPUnit\Framework\TestCase;

/**
 * The GroupOffice Assistant locks a file while it is edited on the desktop. A user may take over an own lock, but not
 * remove the lock of another user.
 */
class FileControllerTest extends TestCase
{
	private static User $user;
	private static User $other;
	private static User $stranger;
	private static FolderInfo $folder;

	private $authState;
	private FileInfo $file;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(FileController::class)) {
			self::markTestSkipped('The assistant module is required');
		}
		try {
			self::$user = self::createUser('assistantuser');
			self::$other = self::createUser('assistantother');
			self::$stranger = self::createUser('assistantstranger');

			self::actAs(self::$user->id);
			self::$folder = FilesService::get()->homeFolder((int) self::$user->id);
			// The other user edits the files of the user together with them
			$acl = Acl::findById(self::$folder->aclId);
			$acl->addGroup(self::$other->getPersonalGroup()->id, Acl::LEVEL_WRITE);
			self::assertTrue($acl->save());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		if (isset(self::$folder)) {
			FilesService::system()->deleteFolders([self::$folder->id]);
		}
		$ids = [];
		foreach (['user', 'other', 'stranger'] as $name) {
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
		$this->file = FilesService::system()->add(self::$folder->id, 'content', uniqid('doc') . '.txt');
	}

	protected function tearDown(): void
	{
		// The files are deleted with the home folder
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

	private function invoke(string $action): array
	{
		// The constructor checks the license of the module
		$controller = (new \ReflectionClass(FileController::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(FileController::class, $action))->invoke($controller, ['path' => FilesService::system()->path($this->file->id)]);
	}

	private function lock(): ?\go\modules\community\files\service\FileLock
	{
		return FilesService::system()->getFile($this->file->id)->lock;
	}

	/**
	 * The address for the assistant, as the client asks for it
	 */
	private function launch(): array
	{
		$controller = (new \ReflectionClass(FileController::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(FileController::class, 'actionLaunch'))->invoke($controller, ['id' => $this->file->id]);
	}

	/**
	 * Download the file as an installed assistant does, with the address of the old files module
	 *
	 * In its own process, see download.php
	 *
	 * @param int|null $userId Null for a request without login
	 * @return array{0: ?int, 1: string} The status, null when the file was sent, and the body
	 */
	private function download(?int $userId, string $path): array
	{
		$config = array_intersect_key(go()->getConfig(), array_flip(['db_name', 'db_host', 'db_user', 'db_pass', 'file_storage_path', 'tmpdir']));
		$process = proc_open(
			[PHP_BINARY, __DIR__ . '/download.php', (string) $userId, $path],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes,
			null,
			['GO_TEST_CONFIG' => json_encode($config)] + getenv()
		);
		$body = stream_get_contents($pipes[1]);
		$errors = stream_get_contents($pipes[2]);
		proc_close($process);
		$this->assertMatchesRegularExpression('/status:\d*$/', $errors, $body);
		$status = substr($errors, strrpos($errors, ':') + 1);

		return [$status === '' ? null : (int) $status, $body];
	}

	/**
	 * The path in the address, which the assistant sends back with each request
	 */
	private static function pathOf(string $url): string
	{
		self::assertMatchesRegularExpression('~^groupoffices?://[^@/]+@[^/]*/[A-Za-z0-9+/=]+\?~', $url);
		return base64_decode(preg_replace('~^groupoffices?://[^/]*/([^?]+)\?.*$~', '$1', $url));
	}

	/**
	 * Open, lock, save and unlock, as the installed assistant does. The upload itself needs a real request, so the
	 * content is saved with the call that actionUpload() makes.
	 */
	public function testTheWholeRound(): void
	{
		self::actAs(self::$other->id);
		$answer = $this->launch();
		$this->assertTrue($answer['success']);
		$path = self::pathOf($answer['url']);
		$this->assertSame(FilesService::system()->path($this->file->id), $path);
		parse_str(parse_url($answer['url'], PHP_URL_QUERY), $query);
		$this->assertSame(['apiPath', 'lang', 'accessToken'], array_keys($query));

		$this->assertSame([null, 'content'], $this->download((int) self::$other->id, $path));

		$this->invoke('actionLock');
		$lock = $this->lock();
		$this->assertSame((int) self::$other->id, $lock->userId);

		// another user can't open it now, but can still download it
		self::actAs(self::$user->id);
		$this->assertSame(['success' => true, 'url' => null], $this->launch());
		$this->assertSame([null, 'content'], $this->download((int) self::$user->id, $path));

		self::actAs(self::$other->id);
		$this->assertNotNull($this->launch()['url'], 'the user can open the file again with an own lock');
		$tmp = File::tempFile('txt');
		$tmp->putContents('changed');
		FilesService::get()->replace($this->file->id, $tmp, $lock->id);
		$this->assertSame([null, 'changed'], $this->download((int) self::$other->id, $path));

		$this->invoke('actionUnlock');
		$this->assertNull($this->lock());
	}

	public function testOpeningNeedsAccessToTheFile(): void
	{
		$path = FilesService::system()->path($this->file->id);

		self::actAs(self::$stranger->id);
		$this->assertSame([404, ''], $this->download((int) self::$stranger->id, $path));
		$this->assertSame([404, ''], $this->download((int) self::$stranger->id, $path . '-unknown'));
		$this->expectException(NotFound::class);
		$this->launch();
	}

	public function testDownloadNeedsLogin(): void
	{
		$this->assertSame([403, ''], $this->download(null, FilesService::system()->path($this->file->id)));
	}

	public function testDownloadIsLogged(): void
	{
		if (!Module::isInstalled('community', 'history')) {
			$this->markTestSkipped('The history module is required');
		}
		$this->download((int) self::$user->id, FilesService::system()->path($this->file->id));

		$users = go()->getDbConnection()->selectSingleValue('createdBy')->from('history_log_entry')
			->where('entityTypeId', '=', FileNode::entityType()->getId())->andWhere('entityId', '=', $this->file->id)
			->andWhere('action', '=', 7)->all();
		$this->assertSame([(int) self::$user->id], array_map('intval', $users));
	}

	public function testOwnLockIsTakenOver(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');
		$first = $this->lock();
		$this->assertSame((int) self::$user->id, $first->userId);

		$this->invoke('actionLock');
		$this->assertNotSame($first->id, $this->lock()->id, 'the user locks the file again, with a new lock ID');

		$this->invoke('actionUnlock');
		$this->assertNull($this->lock());
	}

	public function testLockOfAnotherUserIsNotRemoved(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');
		$lockId = $this->lock()->id;

		// The other user may write the file, but not remove the lock of the user
		self::actAs(self::$other->id);
		try {
			$this->invoke('actionUnlock');
			$this->fail('The lock of another user was removed');
		} catch (AccessDenied) {
		}
		$this->assertSame($lockId, $this->lock()->id);
	}

	public function testUnlockNeedsAccessToTheFile(): void
	{
		self::actAs(self::$user->id);
		$this->invoke('actionLock');

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		$this->invoke('actionUnlock');
	}
}
