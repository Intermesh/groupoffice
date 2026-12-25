<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Base\Model\Group;
use GO\Core\Controller\BatchEditController;
use GO\Files\Controller\VersionController;
use GO\Files\Model\Version;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * A version of a file stays with its file. Saving a version moves the contents of its file to the version store, so
 * a user who could give a version of an own file the ID of another file would take that file away from its owner.
 */
class VersionFilePermissionTest extends TestCase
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

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		// cached models keep the permission level of the user that loaded them
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		try {
			self::$owner = self::createUser('versionowner');
			self::$other = self::createUser('versionother');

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

	protected function tearDown(): void
	{
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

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

	private function call(string $controllerClass, string $action, array $params)
	{
		$controller = new $controllerClass();
		$method = new \ReflectionMethod($controller, $action);
		$method->setAccessible(true);
		return $method->invoke($controller, $params);
	}

	private File $secret;
	private Version $version;

	protected function setUp(): void
	{
		\GO::$ignoreAclPermissions = false;

		self::actAs(self::$owner->id);
		$this->ownerFolder = self::$ownerHome->addFolder(uniqid('test'));
		$this->secret = self::addFile($this->ownerFolder, 'secret.txt', 'secret of the owner');

		self::actAs(self::$other->id);
		$this->otherFolder = self::$otherHome->addFolder(uniqid('test'));
		$mine = self::addFile($this->otherFolder, 'mine.txt', 'mine');
		self::replace($mine, 'mine, changed', 100);

		$this->version = Version::model()->findSingleByAttribute('file_id', $mine->id);
		$this->assertNotEmpty($this->version, 'Changing the file made no version');
	}

	/**
	 * Replace the contents of a file like an upload does, which makes a version of the old contents.
	 *
	 * @param int $age Seconds ago that the old contents were changed. The name of a version has this time in it.
	 */
	private static function replace(File $file, string $content, int $age): void
	{
		touch($file->fsFile->path(), time() - $age);
		clearstatcache();

		$tmp = \GO\Base\Fs\File::tempFile($file->name);
		$tmp->putContents($content);
		$file->replace($tmp);
	}

	private function assertSecretIsUntouched(): void
	{
		$this->assertStringEqualsFile($this->secret->fsFile->path(), 'secret of the owner');

		$fileId = go()->getDbConnection()->selectSingleValue('file_id')->from('fs_versions')->where(['id' => $this->version->id])->single();
		$this->assertEquals($this->version->file_id, $fileId);
	}

	public function testVersionCantGetAnotherFileWithSubmit(): void
	{
		try {
			$this->call(VersionController::class, 'actionSubmit', ['id' => $this->version->id, 'file_id' => $this->secret->id]);
			$this->fail('The version was saved');
		} catch (AccessDenied $e) {
		}

		$this->assertSecretIsUntouched();
	}

	public function testVersionCantGetAnotherFileWithBatchEdit(): void
	{
		try {
			$this->call(BatchEditController::class, 'actionSubmit', [
				'model_name' => Version::class,
				'keys' => json_encode([$this->version->id]),
				'data' => json_encode([['name' => 'file_id', 'value' => $this->secret->id, 'mergeable' => false, 'replace' => true]])
			]);
			$this->fail('The version was saved');
		} catch (AccessDenied $e) {
		}

		$this->assertSecretIsUntouched();
	}

	public function testVersionCantGetAnotherFileInTheModel(): void
	{
		$version = Version::model()->findByPk($this->version->id);
		$version->file_id = $this->secret->id;

		try {
			// also not when the permissions are ignored: a version never changes its file
			$version->save(true);
			$this->fail('The version was saved');
		} catch (AccessDenied $e) {
		}

		$this->assertSecretIsUntouched();
	}

	public function testVersionCantBeMadeWithSubmit(): void
	{
		$mine = File::model()->findSingleByAttribute('folder_id', $this->otherFolder->id);

		try {
			$this->call(VersionController::class, 'actionSubmit', ['file_id' => $mine->id]);
			$this->fail('A version was made');
		} catch (AccessDenied $e) {
		}

		$this->assertStringEqualsFile($mine->fsFile->path(), 'mine, changed');
	}

	public function testReplacingAFileStillMakesAVersion(): void
	{
		$mine = File::model()->findSingleByAttribute('folder_id', $this->otherFolder->id);
		self::replace($mine, 'mine, changed again', 50);

		$this->assertEquals(2, go()->getDbConnection()->selectSingleValue('count(*)')->from('fs_versions')->where(['file_id' => $mine->id])->single());
		$this->assertStringEqualsFile($mine->fsFile->path(), 'mine, changed again');
	}
}
