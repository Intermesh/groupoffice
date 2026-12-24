<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Base\Model\Group;
use GO\Files\Controller\FileController;
use GO\Files\Controller\FolderController;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * Saving a file or folder with files/file/submit, files/folder/submit and files/folder/paste may not put it in a
 * folder where the user may not create, take it out of a folder where the user may not delete, or set the
 * properties that only the system sets, like the ACL.
 */
class MovePermissionTest extends TestCase
{
	private static $authState;
	private static bool $ignoreAcl;
	private static bool $disableModelCache;
	private static User $owner;
	private static User $other;
	private static Folder $ownerHome;
	private static Folder $otherHome;

	/** A folder in the home folder of the owner, with the permissions of the home folder */
	private Folder $ownerFolder;
	private Folder $otherFolder;
	/** Folder of the owner where the other user may write, but not delete */
	private Folder $shared;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		// cached models keep the permission level of the user that loaded them
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		try {
			self::$owner = self::createUser('moveowner');
			self::$other = self::createUser('moveother');

			self::actAs(self::$owner->id);
			self::$ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			self::actAs(self::$other->id);
			self::$otherHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$other->id));
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		try {
			foreach (['ownerHome', 'otherHome'] as $prop) {
				if (isset(self::$$prop)) {
					self::$$prop->delete(true);
				}
			}
			$ids = [];
			foreach (['owner', 'other'] as $prop) {
				if (isset(self::$$prop)) {
					$ids[] = self::$$prop->id;
				}
			}
			if ($ids) {
				User::delete(['id' => $ids]);
			}
		} finally {
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
			\GO::$disableModelCache = self::$disableModelCache;
		}
	}

	protected function setUp(): void
	{
		\GO::$ignoreAclPermissions = false;

		self::actAs(self::$owner->id);
		$this->ownerFolder = self::$ownerHome->addFolder(uniqid('test'));
		self::addFile($this->ownerFolder, 'secret.txt', 'secret of the owner');

		$this->shared = $this->ownerFolder->addFolder('shared');
		$acl = $this->shared->setNewAcl(self::$owner->id);
		$acl->addGroup(Group::model()->findSingleByAttribute('isUserGroupFor', self::$other->id)->id, Acl::WRITE_PERMISSION);
		$this->shared->save();
		self::addFile($this->shared, 'public.txt', 'public');

		// not shared with the other user
		$private = $this->shared->addFolder('private');
		$private->setNewAcl(self::$owner->id);
		$private->save();
		self::addFile($private, 'secret.txt', 'secret in a subfolder');

		self::actAs(self::$other->id);
		$this->otherFolder = self::$otherHome->addFolder(uniqid('test'));
		self::addFile($this->otherFolder, 'mine.txt', 'mine');
	}

	protected function tearDown(): void
	{
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;
		unset(\GO::session()->values['files']['pasteIds']);

		try {
			foreach (['ownerFolder', 'otherFolder'] as $prop) {
				if (isset($this->$prop) && ($folder = Folder::model()->findByPk($this->$prop->id, false, true, true))) {
					$folder->delete(true);
				}
			}
		} finally {
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
		}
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

	private static function addFile(Folder $folder, string $name, string $content): File
	{
		file_put_contents($folder->fsFolder->path() . '/' . $name, $content);
		return $folder->addFile($name, true);
	}

	private function call(string $controllerClass, string $action, array $params): mixed
	{
		$controller = new $controllerClass();
		$method = new \ReflectionMethod($controller, $action);
		$method->setAccessible(true);
		return $method->invoke($controller, $params);
	}

	/**
	 * Cut and paste a folder like the file browser does: the first request stores the selection and asks to overwrite,
	 * the second one answers "Yes to all".
	 */
	private function cutPaste(Folder $folder, Folder $destination): array
	{
		$params = [
			'ids' => json_encode(['d:' . $folder->id]),
			'destination_folder_id' => $destination->id,
			'paste_mode' => 'cut'
		];
		$response = $this->call(FolderController::class, 'actionPaste', $params);
		$this->assertArrayHasKey('fileExists', $response);

		return $this->call(FolderController::class, 'actionPaste', $params + ['overwrite' => 'yestoall']);
	}

	/**
	 * Load the folder again from the database, without permission check
	 */
	private function reload(Folder $folder): Folder
	{
		return Folder::model()->findByPk($folder->id, false, true, true);
	}

	public function testSystemPropertiesOfFolderAreNotSetFromRequest(): void
	{
		$mine = $this->otherFolder->addFolder('mine');
		$mine = Folder::model()->findByPk($mine->id);

		$response = $this->call(FolderController::class, 'actionSubmit', [
			'id' => $mine->id,
			'comment' => 'changed',
			'acl_id' => $this->shared->acl_id,
			'user_id' => self::$owner->id,
			'quota_user_id' => self::$owner->id,
			'readonly' => 1,
			'visible' => 1
		]);
		$this->assertTrue($response['success']);

		$saved = $this->reload($mine);
		$this->assertSame('changed', $saved->comment);
		$this->assertEquals($mine->acl_id, $saved->acl_id);
		$this->assertEquals($mine->user_id, $saved->user_id);
		$this->assertEquals($mine->quota_user_id, $saved->quota_user_id);
		$this->assertEquals(0, $saved->readonly);
		$this->assertEquals($mine->visible, $saved->visible);
	}

	public function testNewFolderWithOwnAclCantBePutInFolderOfOtherUser(): void
	{
		// with an ACL that the user manages, the new folder looked like a folder of the user
		$mine = $this->otherFolder->addFolder('mine');
		$mine->setNewAcl(self::$other->id);
		$mine->save();

		try {
			$this->call(FolderController::class, 'actionSubmit', [
				'name' => 'injected',
				'parent_id' => $this->ownerFolder->id,
				'acl_id' => $mine->acl_id
			]);
			$this->fail("The folder was created");
		} catch (AccessDenied $e) {
			$this->assertDirectoryDoesNotExist($this->ownerFolder->fsFolder->path() . '/injected');
		}
	}

	public function testFolderCantBeMovedIntoFolderOfOtherUser(): void
	{
		$mine = $this->otherFolder->addFolder('mine');

		try {
			$this->call(FolderController::class, 'actionSubmit', ['id' => $mine->id, 'parent_id' => $this->ownerFolder->id]);
			$this->fail("The folder was moved");
		} catch (AccessDenied $e) {
			$this->assertEquals($this->otherFolder->id, $this->reload($mine)->parent_id);
			$this->assertDirectoryDoesNotExist($this->ownerFolder->fsFolder->path() . '/mine');
		}
	}

	public function testFileCantBeMovedIntoFolderOfOtherUser(): void
	{
		$file = $this->otherFolder->hasFile('mine.txt');

		try {
			$this->call(FileController::class, 'actionSubmit', ['id' => $file->id, 'folder_id' => $this->ownerFolder->id]);
			$this->fail("The file was moved");
		} catch (AccessDenied $e) {
			$this->assertFileDoesNotExist($this->ownerFolder->fsFolder->path() . '/mine.txt');
			$this->assertFileExists($this->otherFolder->fsFolder->path() . '/mine.txt');
		}
	}

	public function testFolderCantBeMovedOutOfFolderWithoutDeletePermission(): void
	{
		self::actAs(self::$owner->id);
		$sub = $this->shared->addFolder('sub');
		self::actAs(self::$other->id);

		try {
			$this->call(FolderController::class, 'actionSubmit', ['id' => $sub->id, 'parent_id' => $this->otherFolder->id]);
			$this->fail("The folder was moved");
		} catch (AccessDenied $e) {
			$this->assertEquals($this->shared->id, $this->reload($sub)->parent_id);
		}
	}

	public function testCutPasteCantMergeFolderWithoutDeletePermission(): void
	{
		// A folder with the same name in the destination makes paste move the contents instead of the folder
		$this->otherFolder->addFolder('shared');

		try {
			$this->cutPaste(Folder::model()->findByPk($this->shared->id), $this->otherFolder);
			$this->fail("The contents were moved");
		} catch (AccessDenied $e) {
			$this->assertFileExists($this->shared->fsFolder->path() . '/public.txt');
			$this->assertFileExists($this->shared->fsFolder->path() . '/private/secret.txt');
			$this->assertFileDoesNotExist($this->otherFolder->fsFolder->path() . '/shared/private/secret.txt');
		}
	}

	public function testCutPasteCantMergeSubfolderWithoutDeletePermission(): void
	{
		// delete permission on the folder, but none on its subfolder "private"
		self::actAs(self::$owner->id);
		$this->shared->acl->addGroup(Group::model()->findSingleByAttribute('isUserGroupFor', self::$other->id)->id, Acl::DELETE_PERMISSION);
		self::actAs(self::$other->id);

		$this->otherFolder->addFolder('shared')->addFolder('private');

		$shared = Folder::model()->findByPk($this->shared->id);
		$this->assertTrue($shared->checkPermissionLevel(Acl::DELETE_PERMISSION));

		try {
			$this->cutPaste($shared, $this->otherFolder);
			$this->fail("The contents were moved");
		} catch (AccessDenied $e) {
			// nothing is moved, also not what the user may delete
			$this->assertFileExists($this->shared->fsFolder->path() . '/public.txt');
			$this->assertFileExists($this->shared->fsFolder->path() . '/private/secret.txt');
			$this->assertFileDoesNotExist($this->otherFolder->fsFolder->path() . '/shared/private/secret.txt');
		}
	}

	public function testOwnFoldersAndFilesCanBeMoved(): void
	{
		$from = $this->otherFolder->addFolder('from');
		$to = $this->otherFolder->addFolder('to');
		$file = $this->otherFolder->hasFile('mine.txt');

		$this->assertTrue($this->call(FolderController::class, 'actionSubmit', ['id' => $from->id, 'parent_id' => $to->id])['success']);
		$this->assertTrue($this->call(FileController::class, 'actionSubmit', ['id' => $file->id, 'folder_id' => $to->id])['success']);

		$this->assertDirectoryExists($to->fsFolder->path() . '/from');
		$this->assertFileExists($to->fsFolder->path() . '/mine.txt');

		// and into a folder of somebody else where the user may write
		$response = $this->call(FolderController::class, 'actionSubmit', ['name' => 'new', 'parent_id' => $this->shared->id]);
		$this->assertTrue($response['success']);
		$this->assertDirectoryExists($this->shared->fsFolder->path() . '/new');
	}

	public function testOwnFolderCanBeMergedWithCutPaste(): void
	{
		$from = $this->otherFolder->addFolder('from')->addFolder('same');
		self::addFile($from, 'moved.txt', 'moved');
		$to = $this->otherFolder->addFolder('to');
		$to->addFolder('same');

		$this->cutPaste($from, $to);

		$this->assertFileExists($to->fsFolder->path() . '/same/moved.txt');
	}

	public function testFileCanBeMovedToTrash(): void
	{
		// users have no permission on the trash folder itself
		$file = File::model()->findByPk($this->otherFolder->hasFile('mine.txt')->id);
		$file->moveToTrash();

		$this->assertFileDoesNotExist($this->otherFolder->fsFolder->path() . '/mine.txt');
		$this->assertEquals(Folder::model()->findByPath('trash')->id, File::model()->findByPk($file->id, false, true, true)->folder_id);

		\GO::$ignoreAclPermissions = true;
		File::model()->findByPk($file->id, false, true, true)->delete(true);
	}

	public function testCleanupIsForAdministrators(): void
	{
		// phpunit runs on the command line, where the action is allowed
		$controller = new class extends FileController {
			public function isCli()
			{
				return false;
			}
		};

		$this->expectException(AccessDenied::class);
		$controller->actionCleanup();
	}
}
