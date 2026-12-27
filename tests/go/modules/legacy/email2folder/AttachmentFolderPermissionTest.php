<?php

namespace go\modules\legacy\email2folder;

use go\modules\business\ModuleTablesTrait;
use GO\Base\Exception\AccessDenied;
use GO\Email2folder\Controller\FolderController;
use GO\Email2folder\Model\Attachmentfolder;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../email/fixtures/SharedAccountTrait.php';

/**
 * An attachment folder makes the system save the attachments of the mail of an account in a folder, and delete the
 * mail. So it's only set by users who manage the account, for a folder they may add files to.
 */
class AttachmentFolderPermissionTest extends TestCase
{
	use ModuleTablesTrait;
	use \go\modules\legacy\email\SharedAccountTrait;

	private Folder $ownerHome;
	private Folder $otherHome;
	private ?string $requestMethod;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Attachmentfolder::class) || !\GO::modules()->isInstalled('email') || !\GO::modules()->isInstalled('files')) {
			self::markTestSkipped('The email2folder, email and files modules are required');
		}
		self::installModuleTables(null, 'email2folder', dirname(__DIR__, 5) . '/www/promodules/email2folder/install/install.sql');
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		// "Use account": the other user may read and send mail, but not manage the account
		$this->setUpSharedAccount(\go\core\model\Acl::LEVEL_CREATE);

		$this->actAs($this->owner->id);
		$this->ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk($this->owner->id));
		$this->actAs($this->other->id);
		$this->otherHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk($this->other->id));

		// the controller only saves in a POST request
		$this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
		$_SERVER['REQUEST_METHOD'] = 'POST';
	}

	protected function tearDown(): void
	{
		$_POST = [];
		if (isset($this->requestMethod)) {
			$_SERVER['REQUEST_METHOD'] = $this->requestMethod;
		} else {
			unset($_SERVER['REQUEST_METHOD']);
		}
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;
		foreach (['ownerHome', 'otherHome'] as $prop) {
			if (isset($this->$prop)) {
				$this->$prop->delete(true);
			}
		}
		// the rows are deleted with the account
		$this->tearDownSharedAccount();
	}

	private function newFolder(string $path): Attachmentfolder
	{
		$folder = new Attachmentfolder();
		$folder->account_id = $this->account->id;
		$folder->path = $path;
		return $folder;
	}

	private function createAsOwner(): Attachmentfolder
	{
		$this->actAs($this->owner->id);
		$folder = $this->newFolder($this->ownerHome->path);
		$this->assertTrue($folder->save());
		return $folder;
	}

	private function assertRefused(callable $fn, string $what): void
	{
		try {
			$fn();
		} catch (AccessDenied $e) {
			$this->assertTrue(true);
			return;
		}
		$this->fail($what . ' was allowed');
	}

	public function testUserWhoMayOnlyUseAccountCantAddFolder(): void
	{
		$this->actAs($this->other->id);
		$this->assertRefused(fn() => $this->newFolder($this->otherHome->path)->save(), 'Adding an attachment folder');

		$_POST = ['path' => $this->otherHome->path, 'enabled' => 1];
		$this->assertRefused(fn() => $this->invoke(new FolderController(), 'actionCreate', [$this->account->id]), 'folder/create');

		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('count(*)')->from('em2f_folders')->where(['account_id' => $this->account->id])->single());
	}

	public function testUserWhoMayOnlyUseAccountCantChangeOrDeleteFolder(): void
	{
		$folder = $this->createAsOwner();

		$this->actAs($this->other->id);
		$this->assertRefused(function () use ($folder) {
			$existing = Attachmentfolder::model()->findByPk($folder->id);
			$existing->path = $this->otherHome->path;
			$existing->save();
		}, 'Changing an attachment folder');

		$_POST = ['path' => $this->otherHome->path];
		$this->assertRefused(fn() => $this->invoke(new FolderController(), 'actionUpdate', [$folder->id, $this->account->id]), 'folder/update');

		$this->assertRefused(fn() => Attachmentfolder::model()->findByPk($folder->id)->delete(), 'Deleting an attachment folder');

		$_POST = ['delete_keys' => json_encode([$folder->id])];
		$this->invoke(new FolderController(), 'actionStore', [$this->account->id]);

		$this->assertSame($this->ownerHome->path, Attachmentfolder::model()->findByPk($folder->id)->path);
	}

	public function testFolderMustBeOneTheUserMayAddFilesTo(): void
	{
		$this->actAs($this->owner->id);
		$this->assertRefused(fn() => $this->newFolder($this->otherHome->path)->save(), 'Using the folder of another user');
		// the import creates a folder that doesn't exist, without permission check
		$this->assertRefused(fn() => $this->newFolder('users/' . $this->other->username . '/new')->save(), 'Using a new folder in the folder of another user');

		$folder = $this->createAsOwner();
		$folder->path = $this->otherHome->path;
		$this->assertRefused(fn() => $folder->save(), 'Changing to the folder of another user');
	}

	public function testFilesAreOwnedByUserWhoSetTheFolder(): void
	{
		$this->actAs($this->owner->id);
		$_POST = ['path' => $this->ownerHome->path, 'enabled' => 1, 'user_id' => $this->other->id, 'account_id' => 0, 'id' => 0];
		$this->invoke(new FolderController(), 'actionCreate', [$this->account->id]);

		$folder = Attachmentfolder::model()->findSingleByAttribute('account_id', $this->account->id);
		$this->assertNotEmpty($folder);
		$this->assertEquals($this->owner->id, $folder->user_id);
		$this->assertSame($this->ownerHome->path, $folder->path);
	}

	public function testStoreIsNotReadWithoutPermissionOnAccount(): void
	{
		$this->createAsOwner();

		$stranger = $this->createUser('emstranger');
		try {
			$this->actAs($stranger->id);
			$this->assertRefused(fn() => $this->invoke(new FolderController(), 'actionStore', [$this->account->id]), 'folder/store');
		} finally {
			$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
			\go\core\model\User::delete(['id' => $stranger->id]);
		}
	}
}
