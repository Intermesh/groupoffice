<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Model\Acl;
use GO\Base\Model\Group;
use GO\Files\Controller\FolderController;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * A subfolder can have permissions of its own. Being allowed to read a folder, like the "users" folder that holds all
 * home folders, doesn't mean the user may read everything in it. Compressing and copying a folder must leave out the
 * subfolders that the user may not read.
 */
class CompressPermissionTest extends TestCase
{
	private static $authState;
	private static bool $ignoreAcl;
	private static User $owner;
	private static User $other;
	private static Folder $ownerFolder;
	private static Folder $otherFolder;
	private static Folder $shared;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;

		try {
			self::$owner = self::createUser('zipowner');
			self::$other = self::createUser('zipother');

			self::actAs(self::$owner->id);
			self::$ownerFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			self::addFile(self::$ownerFolder, 'secret.txt', 'secret of the owner');

			// A folder shared with the other user, with a subfolder that inherits and one that is not shared
			self::$shared = self::$ownerFolder->addFolder('shared');
			$acl = self::$shared->setNewAcl(self::$owner->id);
			$acl->addGroup(Group::model()->findSingleByAttribute('isUserGroupFor', self::$other->id)->id, Acl::READ_PERMISSION);
			self::$shared->save();
			self::addFile(self::$shared, 'public.txt', 'public');

			$open = self::$shared->addFolder('open');
			self::addFile($open, 'open.txt', 'open');

			$private = self::$shared->addFolder('private');
			$private->setNewAcl(self::$owner->id);
			$private->save();
			self::addFile($private, 'secret.txt', 'secret in a subfolder');

			self::actAs(self::$other->id);
			self::$otherFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$other->id));
			self::addFile(self::$otherFolder, 'mine.txt', 'mine');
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
			if (isset(self::$ownerFolder)) {
				self::$ownerFolder->delete(true);
			}
			if (isset(self::$otherFolder)) {
				self::$otherFolder->delete(true);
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
		}
	}

	protected function tearDown(): void
	{
		\GO::$ignoreAclPermissions = self::$ignoreAcl;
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

	private static function addFile(Folder $folder, string $name, string $content): void
	{
		file_put_contents($folder->fsFolder->path() . '/' . $name, $content);
		$folder->addFile($name, true);
	}

	/**
	 * Compress with files/folder/compressAndDownload and return the contents of the files in the archive by name
	 *
	 * @return array<string, string>
	 */
	private function compress(array $sources): array
	{
		$controller = new FolderController();
		$method = new \ReflectionMethod($controller, 'actionCompressAndDownload');
		$method->setAccessible(true);

		$name = uniqid('compresstest');
		$response = $method->invoke($controller, [
			'archive_name' => $name,
			'sources' => json_encode($sources)
		]);
		$this->assertTrue($response['success']);

		$path = \GO::config()->getTempFolder()->path() . '/' . $name . '.zip';
		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($path));

		$contents = [];
		for ($i = 0; $i < $zip->numFiles; $i++) {
			$contents[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
		}
		$zip->close();
		unlink($path);

		return $contents;
	}

	public function testFolderWithAllHomeFoldersOnlyGivesReadableFolders(): void
	{
		self::actAs(self::$other->id);

		$contents = $this->compress(['users']);

		$this->assertSame('mine', $contents['users/' . self::$other->username . '/mine.txt'] ?? null);
		$this->assertNotContains('secret of the owner', $contents);
		$this->assertNotContains('secret in a subfolder', $contents);
		$this->assertArrayNotHasKey('users/' . self::$owner->username . '/secret.txt', $contents);
	}

	public function testSharedFolderIsCompressedWithoutUnreadableSubfolder(): void
	{
		self::actAs(self::$other->id);

		$contents = $this->compress([self::$shared->path]);

		$this->assertSame(['shared/open/open.txt' => 'open', 'shared/public.txt' => 'public'], $contents);
	}

	public function testOwnerGetsAllSubfolders(): void
	{
		self::actAs(self::$owner->id);

		$contents = $this->compress([self::$shared->path]);
		ksort($contents);

		$this->assertSame([
			'shared/open/open.txt' => 'open',
			'shared/private/secret.txt' => 'secret in a subfolder',
			'shared/public.txt' => 'public'
		], $contents);
	}

	public function testFileThatUserMayNotReadIsDenied(): void
	{
		self::actAs(self::$other->id);

		$this->expectException(\GO\Base\Exception\AccessDenied::class);
		$this->compress([self::$ownerFolder->path . '/secret.txt']);
	}

	public function testFolderThatIsOnlyOnDiskIsCompressed(): void
	{
		self::actAs(self::$owner->id);

		$fsFolder = self::$ownerFolder->fsFolder->createChild('ondisk', false);
		$fsFolder->create();
		file_put_contents($fsFolder->path() . '/new.txt', 'new');

		try {
			$contents = $this->compress([self::$ownerFolder->path . '/ondisk']);
		} finally {
			\GO::$ignoreAclPermissions = true;
			$folder = Folder::model()->findByPath(self::$ownerFolder->path . '/ondisk');
			if ($folder) {
				$folder->delete(true);
			}
		}

		$this->assertSame(['ondisk/new.txt' => 'new'], $contents);
	}

	public function testCompressIntoFolderLeavesOutUnreadableSubfolder(): void
	{
		self::actAs(self::$other->id);

		$controller = new FolderController();
		$method = new \ReflectionMethod($controller, 'actionCompress');
		$method->setAccessible(true);

		$path = self::$otherFolder->fsFolder->path() . '/archive.zip';
		try {
			$response = $method->invoke($controller, [
				'archive_name' => 'archive',
				'working_folder_id' => self::$shared->id,
				'destination_folder_id' => self::$otherFolder->id,
				'compress_sources' => json_encode([self::$shared->path])
			]);
			$this->assertTrue($response['success']);

			$zip = new \ZipArchive();
			$this->assertTrue($zip->open($path));
			$names = [];
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$names[] = $zip->getNameIndex($i);
			}
			$zip->close();
		} finally {
			\GO::$ignoreAclPermissions = true;
			$file = self::$otherFolder->hasFile('archive.zip');
			if ($file) {
				$file->delete(true);
			}
		}

		$this->assertSame(['shared/open/open.txt', 'shared/public.txt'], $names);
	}

	public function testCopyLeavesOutUnreadableSubfolder(): void
	{
		self::actAs(self::$other->id);

		$shared = Folder::model()->findByPk(self::$shared->id);
		$this->assertTrue($shared->copy(self::$otherFolder));

		$copyPath = self::$otherFolder->fsFolder->path() . '/shared';
		try {
			$this->assertStringEqualsFile($copyPath . '/public.txt', 'public');
			$this->assertStringEqualsFile($copyPath . '/open/open.txt', 'open');
			$this->assertFileDoesNotExist($copyPath . '/private/secret.txt');
			$this->assertDirectoryDoesNotExist($copyPath . '/private');
		} finally {
			\GO::$ignoreAclPermissions = true;
			$copy = self::$otherFolder->hasFolder('shared');
			if ($copy) {
				$copy->delete(true);
			}
		}
	}

	public function testOwnerCopiesAllSubfolders(): void
	{
		self::actAs(self::$owner->id);

		$shared = Folder::model()->findByPk(self::$shared->id);
		$this->assertTrue($shared->copy(self::$ownerFolder, 'copy'));

		try {
			$this->assertStringEqualsFile(self::$ownerFolder->fsFolder->path() . '/copy/private/secret.txt', 'secret in a subfolder');
		} finally {
			\GO::$ignoreAclPermissions = true;
			$copy = self::$ownerFolder->hasFolder('copy');
			if ($copy) {
				$copy->delete(true);
			}
		}
	}
}
