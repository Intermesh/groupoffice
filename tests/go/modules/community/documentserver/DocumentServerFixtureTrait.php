<?php
namespace go\modules\community\documentserver;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\FolderInfo;

/**
 * Installs the documentserver module and makes a user with a file in their home folder, once per test class
 *
 * Call setUpDocumentServer() in setUpBeforeClass() and tearDownDocumentServer() in tearDownAfterClass().
 */
trait DocumentServerFixtureTrait
{
	private static bool $moduleInstalled = false;
	private static ?User $owner = null;
	private static ?FolderInfo $ownerFolder = null;
	private static ?FileInfo $file = null;

	private static function setUpDocumentServer(): void
	{
		$state = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			if (!go()->getModule('community', 'documentserver')) {
				self::assertNotFalse(Module::get()->install(), 'Could not install documentserver module');
				self::$moduleInstalled = true;
			}

			$name = uniqid('dsowner');
			$user = new User();
			$user->setValues([
				'username' => $name,
				'displayName' => 'Owner ' . $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
			self::$owner = $user;

			self::actAs($user->id);
			self::$ownerFolder = FilesService::get()->homeFolder((int) $user->id);
			self::$file = FilesService::get()->add(self::$ownerFolder->id, 'content', 'document.docx');
		} catch (\Throwable $e) {
			// tearDownAfterClass() isn't called when setUpBeforeClass() fails
			self::tearDownDocumentServer();
			throw $e;
		} finally {
			go()->setAuthState($state);
		}
	}

	private static function tearDownDocumentServer(): void
	{
		$state = go()->getAuthState();
		$ignoreAcl = \GO::$ignoreAclPermissions;
		self::actAs(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		self::rightsCache()->setValue(null, []);
		if (self::$ownerFolder) {
			FilesService::system()->deleteFolders([self::$ownerFolder->id]);
		}
		if (self::$owner) {
			User::delete(['id' => self::$owner->id]);
		}
		if (self::$moduleInstalled) {
			Module::get()->uninstall();
		}

		self::$ownerFolder = null;
		self::$owner = null;
		self::$file = null;
		self::$moduleInstalled = false;
		\GO::$ignoreAclPermissions = $ignoreAcl;
		go()->setAuthState($state);
	}

	private static function rightsCache(): \ReflectionProperty
	{
		return new \ReflectionProperty(\go\core\model\Module::class, 'userRightsCache');
	}

	/**
	 * Without a license the module is only available to administrators. The users get the rights that the module gives
	 * the Internal group when it's installed.
	 *
	 * @param User[] $users
	 */
	private static function grantModuleRights(array $users): void
	{
		$moduleId = \go\core\model\Module::findByName('community', 'documentserver', null)->id;
		$cache = self::rightsCache()->getValue();
		foreach ($users as $user) {
			$cache[$moduleId][$user->id] = (object) ['mayRead' => true, 'mayEdit' => true];
		}
		self::rightsCache()->setValue(null, $cache);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}
}
