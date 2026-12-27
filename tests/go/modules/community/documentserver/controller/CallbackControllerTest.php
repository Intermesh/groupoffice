<?php
namespace go\modules\community\documentserver\controller;

use GO\Base\Model\Acl;
use GO\Files\Model\Folder;
use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * "Save as" of the document editor writes a file in a folder, so it needs create permission on it. The callback of
 * the document server must find its JWT in the configured header.
 *
 * The controller requires a license, which the tests don't have, so it's created without its constructor.
 */
class CallbackControllerTest extends TestCase
{
	private $authState;
	private bool $ignoreAcl;
	private bool $disableModelCache;
	private User $owner;
	private User $reader;
	private Folder $ownerFolder;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->ignoreAcl = \GO::$ignoreAclPermissions;
		\GO::$ignoreAclPermissions = false;
		// cached models keep the permission level of the user that loaded them
		$this->disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		$this->owner = $this->createUser('oowner');
		$this->reader = $this->createUser('oreader');

		$this->actAs($this->owner->id);
		$this->ownerFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk($this->owner->id));

		\GO::$ignoreAclPermissions = true;
		Acl::model()->findByPk($this->ownerFolder->acl_id)->addGroup($this->reader->getPersonalGroup()->id, Acl::READ_PERMISSION);
		\GO::$ignoreAclPermissions = false;
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;
		$this->ownerFolder->delete(true);
		$readerHome = Folder::model()->findByPath('users/' . $this->reader->username);
		if ($readerHome) {
			$readerHome->delete(true);
		}
		User::delete(['id' => [$this->owner->id, $this->reader->id]]);

		\GO::$ignoreAclPermissions = $this->ignoreAcl;
		\GO::$disableModelCache = $this->disableModelCache;
		go()->setAuthState($this->authState);
	}

	private function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		return $user;
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function controller(): CallbackController
	{
		return (new \ReflectionClass(CallbackController::class))->newInstanceWithoutConstructor();
	}

	public function testSaveFileAsNeedsCreatePermissionOnTheFolder(): void
	{
		$this->actAs($this->reader->id);
		try {
			$this->controller()->saveFileAs([
				'folder_id' => $this->ownerFolder->id,
				'filename' => 'test.docx',
				'url' => 'https://docs.example.com/cache/files/test.docx'
			]);
			$this->fail('A file was saved in a folder the user may only read');
		} catch (\go\core\exception\Forbidden $e) {
			$this->assertFileDoesNotExist($this->ownerFolder->fsFolder->path() . '/test.docx');
		}
	}

	public static function jwts(): array
	{
		return [
			'body' => [['token' => 'body.jwt'], ['authorization' => 'Bearer header.jwt'], 'Authorization', 'body.jwt'],
			'default header' => [[], ['authorization' => 'Bearer header.jwt'], 'Authorization', 'header.jwt'],
			'configured header' => [[], ['authorizationjwt' => 'Bearer custom.jwt', 'authorization' => 'Basic dXNlcjpwYXNz'], 'AuthorizationJwt', 'custom.jwt'],
			'only other header' => [[], ['authorization' => 'Bearer header.jwt'], 'AuthorizationJwt', null],
			'without bearer' => [[], ['authorization' => 'header.jwt'], 'Authorization', 'header.jwt'],
			'none' => [[], [], 'Authorization', null],
			'empty' => [['token' => ''], ['authorization' => 'Bearer '], 'Authorization', null],
		];
	}

	#[DataProvider('jwts')]
	public function testFindJwt(array $data, array $headers, string $headerName, ?string $expected): void
	{
		$this->assertSame($expected, CallbackController::findJwt($data, $headers, $headerName));
	}

	public static function saveStatuses(): array
	{
		return [
			'must save' => [CallbackController::TRACKER_STATUS_MUST_SAVE, false],
			'corrupted' => [CallbackController::TRACKER_STATUS_CORRUPTED, false],
			'forcesave' => [CallbackController::TRACKER_STATUS_FORCE_SAVE, true],
			'corrupted forcesave' => [CallbackController::TRACKER_STATUS_CORRUPTED_FORCE_SAVE, true],
			'forcesave as string' => ['6', true],
			'nothing' => [null, false],
		];
	}

	private function createFile(string $name): \GO\Files\Model\File
	{
		file_put_contents($this->ownerFolder->fsFolder->path() . '/' . $name, 'test');
		$file = $this->ownerFolder->addFile($name, true);
		$this->assertInstanceOf(\GO\Files\Model\File::class, $file);
		return $file;
	}

	private function findFile(int $id): \GO\Files\Model\File
	{
		return \GO\Files\Model\File::model()->findByPk($id, false, true);
	}

	/**
	 * Run what a callback of the document server does with the lock: "lockForEditor" or "unlockForEditor"
	 */
	private function callbackAs(int $userId, int $fileId, string $method): void
	{
		$this->actAs($userId);
		$file = \go\modules\community\files\service\FilesService::get()->getFile($fileId);
		(new \ReflectionMethod(CallbackController::class, $method))->invoke($this->controller(), $file);
	}

	/**
	 * When people edit together, the document server sends the callbacks with the token of the last user who joined.
	 * The lock of the editor passes to that user, and is removed when the document is closed.
	 */
	public function testEditorLockPassesToCoEditingUser(): void
	{
		$file = $this->createFile('shared.docx');

		// People who edit have write permission
		\GO::$ignoreAclPermissions = true;
		Acl::model()->findByPk($this->ownerFolder->acl_id)->addGroup($this->reader->getPersonalGroup()->id, Acl::WRITE_PERMISSION);
		\GO::$ignoreAclPermissions = false;

		$this->callbackAs($this->owner->id, $file->id, 'lockForEditor');
		$this->callbackAs($this->reader->id, $file->id, 'lockForEditor');

		$file = $this->findFile($file->id);
		$this->assertEquals(\go\modules\community\documentserver\Module::LOCK_ID, $file->lock_id);
		$this->assertEquals($this->reader->id, $file->locked_user_id);
		$this->assertGreaterThan(time(), $file->lock_expires_at);

		$this->callbackAs($this->reader->id, $file->id, 'unlockForEditor');
		$this->assertFalse($this->findFile($file->id)->isLocked(true));
	}

	/**
	 * The user who locked a file with "Lock" in the menu may edit it. The lock keeps blocking others and stays after
	 * editing.
	 */
	public function testMenuLockStaysAfterEditing(): void
	{
		$file = $this->createFile('locked.docx');
		$file->locked_user_id = $this->owner->id;
		$this->assertTrue($file->save(true));
		$file = $this->findFile($file->id);
		$this->assertTrue($file->hasUserLock());
		$lockId = $file->lock_id;

		$this->callbackAs($this->owner->id, $file->id, 'lockForEditor');

		$file = $this->findFile($file->id);
		$this->assertTrue($file->hasUserLock(), 'The editor must not give the lock an expiry time');
		$this->assertEquals($lockId, $file->lock_id);

		// Others open it read-only, see EditorController
		$this->actAs($this->reader->id);
		$this->assertTrue($file->isLocked());
		$this->assertNotEquals(\go\modules\community\documentserver\Module::LOCK_ID, $file->lock_id);

		$this->callbackAs($this->owner->id, $file->id, 'unlockForEditor');

		$file = $this->findFile($file->id);
		$this->assertTrue($file->hasUserLock(), 'The lock of the user must stay after editing');
		$this->assertEquals($this->owner->id, $file->locked_user_id);
		$this->assertEquals($lockId, $file->lock_id);
	}

	/**
	 * Anyone with the callback URL, which the browser has, can call it. Before the JWT of the document server is checked,
	 * the callback changes nothing.
	 */
	public function testChecksBeforeTheJwtDoNotLock(): void
	{
		$file = $this->createFile('jwt.docx');
		$callbackFile = new \ReflectionMethod(CallbackController::class, 'callbackFile');

		$this->actAs($this->reader->id);
		$this->assertSame((int) $file->id, $callbackFile->invoke(null, $file->id)->id);
		$this->assertFalse($this->findFile($file->id)->isLocked(true), 'locked before the JWT was checked');

		// Another editor of the owner
		\go\modules\community\files\service\FilesService::system()->lock($file->id, 'wopi-session', null, $this->owner->id);
		try {
			$callbackFile->invoke(null, $file->id);
			$this->fail('The callback was accepted for a file that another user locked');
		} catch (\go\core\http\Exception $e) {
			$this->assertSame(403, $e->code);
		}
		$this->assertSame('wopi-session', $this->findFile($file->id)->lock_id);
	}

	/**
	 * The document server reports everyone who has the document open. Only somebody who may change the file locks it.
	 */
	public function testReaderDoesNotLock(): void
	{
		$file = $this->createFile('readonly.docx');
		$mayLock = new \ReflectionMethod(CallbackController::class, 'mayLock');

		$this->actAs($this->reader->id);
		$this->assertFalse($mayLock->invoke(null, \go\modules\community\files\service\FilesService::get()->getFile($file->id)));

		$this->actAs($this->owner->id);
		$this->assertTrue($mayLock->invoke(null, \go\modules\community\files\service\FilesService::get()->getFile($file->id)));
	}

	/**
	 * The editor doesn't take over the lock of another editor, unless an administrator opens it
	 */
	public function testEditorDoesNotTakeOverAnotherLock(): void
	{
		$file = $this->createFile('otherlock.docx');
		\go\modules\community\files\service\FilesService::system()->lock($file->id, 'wopi-session', null, $this->owner->id);

		try {
			$this->callbackAs($this->reader->id, $file->id, 'lockForEditor');
			$this->fail('The editor took over the lock of another editor');
		} catch (\go\core\http\Exception $e) {
			$this->assertSame(403, $e->code);
		}
		$file = $this->findFile($file->id);
		$this->assertSame('wopi-session', $file->lock_id);
		$this->assertEquals($this->owner->id, $file->locked_user_id);
	}

	/**
	 * Only an administrator with write permission may open the editor of a file that another user locked, like "Unlock"
	 * in the files module. The lock of that user stays, without the lock ID of the editor after editing.
	 */
	public function testAdministratorTakesOverTheMenuLock(): void
	{
		$file = $this->createFile('takeover.docx');
		$file->locked_user_id = $this->owner->id;
		$this->assertTrue($file->save(true));
		$lockId = $this->findFile($file->id)->lock_id;

		$mayTakeOver = new \ReflectionMethod(CallbackController::class, 'mayTakeOverLock');
		$this->actAs($this->reader->id);
		$this->assertFalse($mayTakeOver->invoke(null, \go\modules\community\files\service\FilesService::get()->getFile($file->id)));
		$this->actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue($mayTakeOver->invoke(null, \go\modules\community\files\service\FilesService::get()->getFile($file->id)));

		$this->callbackAs(User::ID_SUPER_ADMIN, $file->id, 'lockForEditor');
		$file = $this->findFile($file->id);
		$this->assertTrue($file->hasUserLock(), 'The lock of the user stays');
		$this->assertEquals($this->owner->id, $file->locked_user_id);
		$this->assertEquals(\go\modules\community\documentserver\Module::LOCK_ID, $file->lock_id);

		$this->callbackAs(User::ID_SUPER_ADMIN, $file->id, 'unlockForEditor');
		$file = $this->findFile($file->id);
		$this->assertTrue($file->hasUserLock(), 'The lock of the user stays after editing');
		$this->assertNotEquals(\go\modules\community\documentserver\Module::LOCK_ID, $file->lock_id);
		$this->assertNotEquals($lockId, $file->lock_id);
	}

	/**
	 * The file stays locked after a forcesave, because people are still editing it
	 */
	#[DataProvider('saveStatuses')]
	public function testIsForceSave(mixed $status, bool $expected): void
	{
		$this->assertSame($expected, CallbackController::isForceSave($status));
	}
}
