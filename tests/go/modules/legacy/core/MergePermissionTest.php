<?php

namespace go\modules\legacy\core;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Core\Controller\AdvancedSearchController;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Merging moves the links, files and comments of an item to another item, so it needs write permission on both.
 */
class MergePermissionTest extends TestCase
{
	private static User $owner;
	/** May only read the files of the owner */
	private static User $reader;
	/** @var Folder[] The home folder of each user, by user ID */
	private static array $folders = [];

	private $authState;
	private bool $ignoreAcl;

	public static function setUpBeforeClass(): void
	{
		try {
			self::$owner = self::createUser('mergeowner');
			self::$reader = self::createUser('mergereader');
			foreach ([self::$owner, self::$reader] as $user) {
				self::actAs($user->id);
				self::$folders[$user->id] = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk($user->id));
			}
			Acl::model()->findByPk(self::$folders[self::$owner->id]->acl_id)->addGroup(self::$reader->getPersonalGroup()->id, Acl::READ_PERMISSION);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach (self::$folders as $folder) {
			$folder->delete(true);
		}
		self::$folders = [];
		$ids = [];
		foreach (['owner', 'reader'] as $name) {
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
		$this->ignoreAcl = \GO::$ignoreAclPermissions;
		\GO::$ignoreAclPermissions = false;
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		go()->setAuthState($this->authState);
		\GO::$ignoreAclPermissions = $this->ignoreAcl;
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
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * Create a file in the home folder of a user
	 */
	private function createFile(User $user): File
	{
		self::actAs($user->id);
		$name = uniqid('merge') . '.txt';
		file_put_contents(self::$folders[$user->id]->fsFolder->path() . '/' . $name, 'content');
		return self::$folders[$user->id]->addFile($name);
	}

	private function merge(File $target, File $merge): array
	{
		return (new ReflectionMethod(AdvancedSearchController::class, 'actionMerge'))->invoke(new AdvancedSearchController(), [
			'model_name' => File::class,
			'target_model_id' => $target->id,
			'merge_models' => json_encode([$merge->id])
		]);
	}

	public function testMergeNeedsWritePermissionOnTheMergedItem(): void
	{
		$merge = $this->createFile(self::$owner);
		$target = $this->createFile(self::$reader);

		$this->expectException(AccessDenied::class);
		$this->merge($target, $merge);
	}

	public function testMergeNeedsWritePermissionOnTheTarget(): void
	{
		$target = $this->createFile(self::$owner);
		$merge = $this->createFile(self::$reader);

		$this->expectException(AccessDenied::class);
		$this->merge($target, $merge);
	}

	public function testOwnerMayMerge(): void
	{
		$target = $this->createFile(self::$owner);
		$merge = $this->createFile(self::$owner);

		$this->assertTrue($this->merge($target, $merge)['success']);
	}
}
