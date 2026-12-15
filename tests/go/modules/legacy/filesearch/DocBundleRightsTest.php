<?php

namespace go\modules\legacy\filesearch;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use GO\Base\Exception\AccessDenied;
use GO\Filesearch\Controller\DocbundleController;
use GO\Filesearch\Model\DocBundle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * The "Change document bundles" right of the file search module allows creating document bundles. It doesn't allow
 * changing the permissions of the module, which need "Manage".
 */
class DocBundleRightsTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;
	private static bool $disableModelCache;
	private static ?User $user = null;
	private ?DocBundle $bundle = null;
	private ?Acl $acl = null;

	public static function setUpBeforeClass(): void
	{
		if(!class_exists(DocBundle::class)) {
			self::markTestSkipped('The filesearch module is not available');
		}

		self::$authState = go()->getAuthState();
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			self::installModuleTables(null, 'filesearch', go()->getEnvironment()->getInstallPath() . '/modules/filesearch/install/install.sql', ['fs_docbundles', 'fs_docbundles_files']);

			$name = uniqid('fsrights');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			if(!self::$user->save()) {
				throw new \Exception(var_export(self::$user->getValidationErrors(), true));
			}
		} catch(\Throwable $e) {
			// tearDownAfterClass() isn't called when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if(isset(self::$user)) {
			self::revokeModuleRights('legacy', 'filesearch', self::$user);
			User::delete(['id' => self::$user->id]);
			self::$user = null;
		}
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$disableModelCache = self::$disableModelCache;
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		if($this->bundle) {
			\GO::$ignoreAclPermissions = true;
			$this->bundle->delete(true);
			\GO::$ignoreAclPermissions = false;
			$this->bundle = null;
		}
		if($this->acl) {
			// deleting the bundle deletes its ACL too
			if(Acl::findById($this->acl->id)) {
				Acl::delete(['id' => $this->acl->id]);
			}
			$this->acl = null;
		}
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function newBundle(): DocBundle
	{
		$bundle = new DocBundle();
		$bundle->name = uniqid('bundle');
		$bundle->description = '';
		$bundle->keywords = '';
		return $bundle;
	}

	public function testUserWithChangeDocBundlesMayCreateBundle(): void
	{
		self::grantModuleRights('legacy', 'filesearch', self::$user, ['mayChangeDocBundles']);
		$this->actAs(self::$user->id);

		$rights = \go\core\model\Module::findByName('legacy', 'filesearch')->getUserRights();
		$this->assertTrue($rights->mayChangeDocBundles);
		$this->assertEmpty($rights->mayManage);

		$bundle = $this->newBundle();
		$this->assertTrue($bundle->save(), var_export($bundle->getValidationErrors(), true));
		$this->bundle = $bundle;
		$this->assertEquals(\GO\Base\Model\Acl::MANAGE_PERMISSION, $bundle->getPermissionLevel());
	}

	public static function rightsWithoutChangeDocBundles(): array
	{
		return [
			'module access only' => [[]],
			'manage' => [['mayManage']],
		];
	}

	#[DataProvider('rightsWithoutChangeDocBundles')]
	public function testUserWithoutChangeDocBundlesMayNotCreateBundle(array $rights): void
	{
		self::grantModuleRights('legacy', 'filesearch', self::$user, $rights);
		$this->actAs(self::$user->id);

		$bundle = $this->newBundle();
		try {
			$bundle->save();
			$this->bundle = $bundle;
			$this->fail('The document bundle was created');
		} catch (AccessDenied $e) {
			$this->assertTrue($bundle->isNew);
		}
	}

	/**
	 * The client may not pass an ACL that the user manages to skip the check for new bundles
	 */
	public function testUserWithoutChangeDocBundlesMayNotCreateBundleWithOwnAcl(): void
	{
		self::grantModuleRights('legacy', 'filesearch', self::$user, []);

		$this->acl = new Acl();
		$this->acl->usedIn = 'fs_docbundles.acl_id';
		$this->acl->ownedBy = self::$user->id;
		$this->acl->addGroup(self::$user->getPersonalGroup()->id, Acl::LEVEL_MANAGE);
		$this->assertTrue($this->acl->save());

		$this->actAs(self::$user->id);
		$method = new \ReflectionMethod(DocbundleController::class, 'actionSubmit');
		$name = uniqid('bundle');
		try {
			$method->invoke(new DocbundleController(), [
				'name' => $name,
				'description' => '',
				'keywords' => '',
				'acl_id' => $this->acl->id,
			]);
			$this->bundle = DocBundle::model()->findSingleByAttribute('name', $name);
			$this->fail('The document bundle was created');
		} catch (AccessDenied $e) {
			$this->assertFalse((bool) go()->getDbConnection()->selectSingleValue('id')->from('fs_docbundles')->where(['name' => $name])->single());
		}
	}
}
