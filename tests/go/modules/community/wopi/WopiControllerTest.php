<?php

namespace go\modules\community\wopi;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\http\Exception;
use go\core\http\Request;
use go\core\model\User;
use go\modules\community\wopi\controller\Wopi;
use go\modules\community\wopi\model\Service;
use go\modules\community\wopi\model\Token;
use go\core\model\Acl;
use go\core\util\DateTime;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FileLock;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\FolderInfo;
use PHPUnit\Framework\TestCase;

/**
 * The WOPI controller must refuse files other than the one the token was issued for, and must refuse writes when the
 * service is read-only for the user.
 *
 * The constructor authenticates with the request, so the controller is created without it and the token and service
 * are injected.
 */
class WopiControllerTest extends TestCase
{
	private $authState;
	private User $user;
	private User $other;
	private FolderInfo $folder;
	private FolderInfo $otherFolder;
	private FileInfo $file1;
	private FileInfo $file2;
	private int $writeServiceId;
	private int $readServiceId;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();

		$this->user = $this->createUser('wopiuser');
		$this->other = $this->createUser('wopiother');

		$this->actAs($this->other->id);
		$this->otherFolder = FilesService::get()->homeFolder((int) $this->other->id);
		$this->share($this->otherFolder, $this->user, Acl::LEVEL_READ);

		$this->actAs($this->user->id);
		$this->folder = FilesService::get()->homeFolder((int) $this->user->id);
		// The other user edits the files of the user together with them
		$this->share($this->folder, $this->other, Acl::LEVEL_WRITE);
		$this->file1 = $this->createFile('one.docx');
		$this->file2 = $this->createFile('two.docx');

		// Saving a Service runs WOPI discovery over HTTP, so insert the rows directly. The user owns the ACL of their
		// home folder, so that service is writable. The other user's folder ACL gives read only.
		$this->writeServiceId = $this->createService($this->folder->aclId);
		$this->readServiceId = $this->createService($this->otherFolder->aclId);
	}

	protected function tearDown(): void
	{
		$this->setRequestHeaders(null);
		go()->setAuthState($this->authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);

		go()->getDbConnection()->delete('wopi_service', ['id' => [$this->writeServiceId, $this->readServiceId]])->execute();
		FilesService::system()->deleteFolders([$this->folder->id, $this->otherFolder->id]);
		User::delete(['id' => [$this->user->id, $this->other->id]]);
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

	private function share(FolderInfo $folder, User $user, int $level): void
	{
		$acl = Acl::findById($folder->aclId);
		$acl->addGroup($user->getPersonalGroup()->id, $level);
		$this->assertTrue($acl->save());
	}

	private function createFile(string $name): FileInfo
	{
		return FilesService::get()->add($this->folder->id, 'test', $name);
	}

	/**
	 * The lock of file 1, null when it isn't locked or the lock expired
	 */
	private function lock(): ?FileLock
	{
		return $this->info($this->file1)->lock;
	}

	/**
	 * Set the lock of file 1 as it's stored: a lock without expiry time is one that a user set with "Lock" in the menu
	 */
	private function setLock(?int $userId, ?string $lockId, ?int $expiresAt): void
	{
		go()->getDbConnection()->update('files_node', [
			'lockedBy' => $userId,
			'lockId' => $lockId,
			'lockExpiresAt' => $expiresAt === null ? null : new DateTime('@' . $expiresAt)
		], ['id' => $this->file1->id])->execute();
	}

	private function createService(int $aclId): int
	{
		go()->getDbConnection()->insert('wopi_service', [
			'name' => 'Test',
			'url' => 'https://wopi.example.com',
			'aclId' => $aclId,
			'type' => uniqid('test')
		])->execute();
		return (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	private function controller(int $serviceId, FileInfo $file): Wopi
	{
		$ref = new \ReflectionClass(Wopi::class);
		$controller = $ref->newInstanceWithoutConstructor();
		$ref->getProperty('token')->setValue($controller, Token::get($serviceId, $this->user->id, $file->id));
		$ref->getProperty('service')->setValue($controller, Service::findById($serviceId));
		return $controller;
	}

	private function call(Wopi $controller, string $method, ...$args)
	{
		return (new \ReflectionMethod($controller, $method))->invoke($controller, ...$args);
	}

	/**
	 * Set the request headers the controller reads, null reads them from the request again
	 */
	private function setRequestHeaders(?array $headers): void
	{
		(new \ReflectionProperty(Request::class, 'headers'))->setValue(Request::get(), $headers);
	}

	/**
	 * The file as the files service returns it, which the controller works with
	 */
	private function info(FileInfo $file): FileInfo
	{
		return FilesService::system()->getFile((int) $file->id);
	}

	private function lockAs(Wopi $controller, string $lockId): void
	{
		$this->setRequestHeaders(['x-wopi-lock' => $lockId]);
		$this->call($controller, 'lock', $this->file1->id);
	}

	/**
	 * An editor that crashed never unlocks the file. Its lock must not block a new editing session once it expired.
	 */
	public function testExpiredLockIsReplaced(): void
	{
		$this->setLock((int) $this->user->id, 'crashed-session', time() - 1);

		$this->lockAs($this->controller($this->writeServiceId, $this->file1), 'new-session');

		$this->assertEquals('new-session', $this->lock()->id);
		$this->assertGreaterThan(time(), $this->lock()->expiresAt->getTimestamp());
	}

	/**
	 * Also when the expired lock was of another user
	 */
	public function testExpiredLockOfOtherUserIsReplaced(): void
	{
		$this->setLock((int) $this->other->id, 'crashed-session', time() - 1);

		$this->lockAs($this->controller($this->writeServiceId, $this->file1), 'new-session');

		$this->assertEquals('new-session', $this->lock()->id);
		$this->assertEquals($this->user->id, $this->lock()->userId);
	}

	public function testActiveLockIsRefused(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);
		$this->lockAs($controller, 'first-session');

		// Locking again with the same ID refreshes the lock
		$this->lockAs($controller, 'first-session');

		try {
			$this->lockAs($controller, 'second-session');
			$this->fail('A file with an active lock was locked again');
		} catch (Exception $e) {
			$this->assertEquals(409, $e->code);
		}

		$this->assertEquals('first-session', $this->lock()->id);
	}

	/**
	 * UnlockAndRelock: a Lock request with X-WOPI-OldLock replaces the current lock
	 */
	public function testUnlockAndRelock(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);
		$this->lockAs($controller, 'old-lock');

		$this->setRequestHeaders(['x-wopi-lock' => 'new-lock', 'x-wopi-oldlock' => 'old-lock']);
		$this->call($controller, 'lock', $this->file1->id);
		$this->assertEquals('new-lock', $this->lock()->id);

		// The old lock doesn't match anymore
		$this->setRequestHeaders(['x-wopi-lock' => 'other-lock', 'x-wopi-oldlock' => 'old-lock']);
		try {
			$this->call($controller, 'lock', $this->file1->id);
			$this->fail('Relocked with an old lock that doesn\'t match');
		} catch (Exception $e) {
			$this->assertEquals(409, $e->code);
		}
	}

	/**
	 * A lock that the user set in the files module has no expiry time and must keep blocking other editors
	 */
	public function testManualLockDoesNotExpire(): void
	{
		$this->setLock((int) $this->other->id, uniqid('menu'), null);
		$this->assertTrue($this->lock()->isUserLock());
		$this->assertTrue(FileNode::findById((string) $this->file1->id)->isLockedFor());

		try {
			$this->lockAs($this->controller($this->writeServiceId, $this->file1), 'wopi-session');
			$this->fail('A manually locked file was locked by WOPI');
		} catch (Exception $e) {
			$this->assertEquals(409, $e->code);
		}

		// Unlocking in the menu clears the lock completely
		$this->actAs($this->other->id);
		$node = FileNode::findById((string) $this->file1->id);
		$node->setLockedBy(null);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		$this->assertNull($this->lock());
		$this->assertNull(go()->getDbConnection()->selectSingleValue('lockId')->from('files_node')->where('id', '=', $this->file1->id)->single());
	}

	/**
	 * The user who locked a file with "Lock" in the menu may edit it, and the lock stays after editing
	 */
	public function testOwnManualLockAllowsEditing(): void
	{
		$this->setLock((int) $this->user->id, uniqid('menu'), null);

		$controller = $this->controller($this->writeServiceId, $this->file1);
		$this->lockAs($controller, 'wopi-session');

		$this->assertEquals('wopi-session', $this->lock()->id);
		$this->assertTrue($this->lock()->isUserLock(), 'The lock must keep having no expiry time');

		// Saving checks the lock ID of the editor
		$this->call($controller, 'checkLock', $this->info($this->file1));

		$this->call($controller, 'refreshLock', $this->file1->id);
		$this->assertTrue($this->lock()->isUserLock(), 'A refresh must not set an expiry time');

		$this->call($controller, 'unlock', $this->file1->id);
		$lock = $this->lock();
		$this->assertTrue($lock->isUserLock(), 'The lock of the user must stay after editing');
		$this->assertEquals($this->user->id, $lock->userId);
		$this->assertNotEquals('wopi-session', $lock->id);
	}

	/**
	 * When two users edit a document together, the editor has one lock for the document and sends Lock, RefreshLock
	 * and Unlock with the token of any of the users. The lock of the first user must not refuse the other user, or the
	 * document turns read-only and stays locked after it is closed.
	 */
	public function testCoEditingUserMayRefreshAndUnlock(): void
	{
		$this->lockAs($this->controller($this->writeServiceId, $this->file1), 'shared-session');

		$this->actAs($this->other->id);
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->lockAs($controller, 'shared-session');
		$this->call($controller, 'refreshLock', $this->file1->id);

		$this->assertEquals('shared-session', $this->lock()->id);

		// Another session with a different lock ID is still refused
		foreach (['lock', 'refreshLock', 'unlock'] as $method) {
			$this->setRequestHeaders(['x-wopi-lock' => 'different-session']);
			try {
				$this->call($controller, $method, $this->file1->id);
				$this->fail($method . ' with another lock ID was accepted');
			} catch (Exception $e) {
				$this->assertEquals(409, $e->code);
			}
		}
		$this->assertEquals('shared-session', $this->lock()->id);

		$this->setRequestHeaders(['x-wopi-lock' => 'shared-session']);
		$this->call($controller, 'unlock', $this->file1->id);
		$this->assertNull($this->lock(), 'The file must be unlocked after the last editor closed it');
	}

	/**
	 * GetLock returns the lock ID of the own lock and of a co-editing user, and refuses only a lock that another user
	 * set with "Lock" in the menu
	 */
	public function testGetLock(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->call($controller, 'getLock', $this->file1->id);
		$this->assertEquals([''], \go\core\http\Response::get()->getHeader('X-WOPI-Lock'));

		$this->lockAs($controller, 'shared-session');
		$this->call($controller, 'getLock', $this->file1->id);
		$this->assertEquals(['shared-session'], \go\core\http\Response::get()->getHeader('X-WOPI-Lock'));

		$this->actAs($this->other->id);
		$controller = $this->controller($this->writeServiceId, $this->file1);
		$this->call($controller, 'getLock', $this->file1->id);
		$this->assertEquals(['shared-session'], \go\core\http\Response::get()->getHeader('X-WOPI-Lock'));

		// A lock of the user in the menu
		$this->setLock((int) $this->user->id, 'shared-session', null);
		$this->assertTrue($this->lock()->isUserLock());

		$this->actAs($this->other->id);
		try {
			$this->call($controller, 'getLock', $this->file1->id);
			$this->fail('GetLock accepted a lock that another user set in the menu');
		} catch (Exception $e) {
			$this->assertEquals(409, $e->code);
		}
	}

	/**
	 * Saving an unlocked file through WOPI must not lock it, that lock would have no expiry time
	 */
	public function testCheckLockDoesNotLockUnlockedFile(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);
		$this->setRequestHeaders(['x-wopi-lock' => 'wopi-session']);

		$this->call($controller, 'checkLock', $this->info($this->file1));

		$this->assertNull($this->lock());
	}

	public function testOtherFileIsRefused(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->assertEquals($this->file1->id, $this->call($controller, 'findFile', $this->file1->id)->id);

		$this->expectException(Forbidden::class);
		$this->call($controller, 'findFile', $this->file2->id);
	}

	public function testWritableService(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->assertTrue($this->call($controller, 'canWrite', $this->info($this->file1)));
		$this->call($controller, 'requireWrite', $this->info($this->file1));
		$this->assertTrue($this->call($controller, 'checkFileInfo', $this->file1->id)['UserCanWrite']);
	}

	/**
	 * Collabora rejects a LastModifiedTime with a time zone offset such as +00:00
	 */
	public function testLastModifiedTimeIsUtcRoundTripFormat(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$info = $this->call($controller, 'checkFileInfo', $this->file1->id);

		$this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{7}Z$/', $info['LastModifiedTime']);
		$this->assertEquals($this->info($this->file1)->modifiedAt->getTimestamp(), (new \DateTime($info['LastModifiedTime']))->getTimestamp());
	}

	public function testReadOnlyServiceRefusesWrites(): void
	{
		$controller = $this->controller($this->readServiceId, $this->file1);

		// The user may write the file, but not through this service
		$this->assertGreaterThanOrEqual(Acl::LEVEL_WRITE, FileNode::findById((string) $this->file1->id)->getPermissionLevel());
		$this->assertFalse($this->call($controller, 'canWrite', $this->info($this->file1)));
		$this->assertFalse($this->call($controller, 'checkFileInfo', $this->file1->id)['UserCanWrite']);

		foreach(['putFile', 'renameFile', 'delete', 'putRelative'] as $method) {
			try {
				$this->call($controller, $method, $this->file1->id);
				$this->fail($method . ' succeeded through a read-only service');
			} catch (Forbidden $e) {
				$this->assertTrue(true);
			}
		}

		$this->assertFalse(FileNode::findById((string) $this->file1->id)->isInTrash(), 'File must not be deleted');
	}

	/**
	 * The editor saves with the token of any user who edits the document, and the ID of the shared lock
	 */
	public function testPutFileWithSharedLock(): void
	{
		$this->lockAs($this->controller($this->writeServiceId, $this->file1), 'shared-session');
		$version = $this->info($this->file1)->version;

		$this->actAs($this->other->id);
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->setRequestHeaders(['x-wopi-lock' => 'different-session']);
		try {
			$this->call($controller, 'putFile', $this->file1->id);
			$this->fail('Saved with the ID of another lock');
		} catch (Exception $e) {
			$this->assertEquals(409, $e->code);
		}
		$this->assertSame($version, $this->info($this->file1)->version);

		$this->setRequestHeaders(['x-wopi-lock' => 'shared-session']);
		$this->call($controller, 'putFile', $this->file1->id);

		$file = $this->info($this->file1);
		$this->assertGreaterThan($version, $file->version, 'the old content is kept as a version');
		$this->assertSame('shared-session', $file->lock->id, 'the lock stays while editing');
	}

	public function testRenameFile(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->setRequestHeaders(['x-wopi-requestedname' => 'two.docx']);
		try {
			$this->call($controller, 'renameFile', $this->file1->id);
			$this->fail('Renamed to the name of another file');
		} catch (Exception $e) {
			$this->assertEquals(400, $e->code);
		}

		$this->setRequestHeaders(['x-wopi-requestedname' => 'renamed.docx']);
		$this->call($controller, 'renameFile', $this->file1->id);
		$this->assertSame('renamed.docx', $this->info($this->file1)->name);
	}

	/**
	 * PutRelativeFile with a suggested name adds a number when the name exists
	 */
	public function testPutRelativeWithSuggestedName(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);

		$this->setRequestHeaders(['x-wopi-suggestedtarget' => 'two.docx']);
		$response = $this->call($controller, 'putRelative', $this->file1->id);

		$this->assertNotSame('two.docx', $response['Name']);
		$file = FilesService::system()->findFileInFolder((int) $this->folder->id, $response['Name']);
		$this->assertNotNull($file);
		$this->assertStringContainsString('files/' . $file->id . '?access_token=', $response['Url'], 'a token for the new file');
	}

	/**
	 * PutRelativeFile with a relative target only overwrites when the editor asks for it
	 */
	public function testPutRelativeWithRelativeTarget(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);
		$version = $this->info($this->file2)->version;

		$this->setRequestHeaders(['x-wopi-relativetarget' => 'two.docx']);
		try {
			$this->call($controller, 'putRelative', $this->file1->id);
			$this->fail('Overwrote a file without X-WOPI-OverwriteRelativeTarget');
		} catch (Exception $e) {
			$this->assertEquals(409, $e->code);
		}

		$this->setRequestHeaders(['x-wopi-relativetarget' => 'two.docx', 'x-wopi-overwriterelativetarget' => 'true']);
		$response = $this->call($controller, 'putRelative', $this->file1->id);
		$this->assertSame('two.docx', $response['Name']);
		$this->assertGreaterThan($version, $this->info($this->file2)->version);
	}

	public function testDeleteMovesToTrash(): void
	{
		$controller = $this->controller($this->writeServiceId, $this->file1);
		$this->setRequestHeaders([]);

		$this->call($controller, 'delete', $this->file1->id);

		try {
			$this->assertTrue(FileNode::findById((string) $this->file1->id)->isInTrash(), 'in the trash');
			$this->assertNull(FilesService::system()->findFileInFolder((int) $this->folder->id, 'one.docx'));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			FileNode::delete(['id' => $this->file1->id]);
		}
	}
}
