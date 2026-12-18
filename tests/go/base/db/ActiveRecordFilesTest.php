<?php
namespace go\base\db;

use GO\Base\Model\Acl as LegacyAcl;
use GO\Tickets\Model\Type;
use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\TestCase;
use Throwable;

require_once __DIR__ . '/../../modules/business/fixtures/ModuleTablesTrait.php';

/**
 * Models of the old framework with files get their folder through the files service. A ticket type is such a model,
 * with its own ACL.
 */
class ActiveRecordFilesTest extends TestCase
{
	use ModuleTablesTrait;

	private static User $reader;
	private static User $stranger;

	private $authState;
	private static string $language;

	/** @var Type[] */
	private array $types = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Type::class)) {
			self::markTestSkipped('The tickets module is required');
		}

		// Acting as a new user switches to the language of that user
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::installModuleTables(null, 'tickets', go()->getEnvironment()->getInstallPath() . '/promodules/tickets/install/install.sql', ['ti_types', 'ti_types_custom_fields']);
			self::$reader = self::newUser();
			self::$stranger = self::newUser();
		} catch (Throwable $e) {
			self::cleanUp();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUp(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			$ids = [];
			foreach (['reader', 'stranger'] as $user) {
				if (isset(self::$$user) && !self::$$user->isNew()) {
					$ids[] = self::$$user->id;
				}
			}
			if ($ids) {
				User::delete(['id' => $ids]);
			}
			self::uninstallModuleTables();
		} finally {
			go()->setAuthState($authState);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$ignore = \GO::setIgnoreAclPermissions(true);
		try {
			foreach ($this->types as $type) {
				$type = Type::model()->findByPk($type->id, false, true);
				if ($type) {
					$type->delete(true);
				}
			}
		} finally {
			\GO::setIgnoreAclPermissions($ignore);
			go()->setAuthState($this->authState);
		}
	}

	private static function newUser(): User
	{
		$name = uniqid('arfiles');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if (!$user->save()) {
			throw new \Exception($user->getValidationErrorsAsString());
		}

		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * A ticket type that the reader may read
	 */
	private function type(): Type
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$type = new Type();
		$type->name = uniqid('arfiles');
		$this->assertTrue($type->save(), implode(', ', $type->getValidationErrors()));
		$this->types[] = $type;
		$type->acl->addGroup(self::$reader->getPersonalGroup()->id, LegacyAcl::READ_PERMISSION);

		return $type;
	}

	public function testSaveCreatesTheFolder(): void
	{
		$type = $this->type();

		$this->assertGreaterThan(0, $type->files_folder_id);
		$folder = FilesService::system()->getFolder($type->files_folder_id);
		$this->assertEquals($type->acl_id, $folder->aclId, 'the folder has the ACL of the model');
		$this->assertEquals($folder, FilesService::system()->entityFolder($type));
	}

	public function testRenameMovesTheFolder(): void
	{
		$type = $this->type();
		FilesService::system()->add($type->files_folder_id, 'moves along', 'along.txt');

		$type->name = uniqid('renamed');
		$this->assertTrue($type->save());

		$folder = FilesService::system()->getFolder($type->files_folder_id);
		$this->assertStringEndsWith($type->name, $folder->name);
		$this->assertCount(1, FilesService::system()->listFiles($folder->id));
	}

	public function testEntityFolderPermissions(): void
	{
		$type = $this->type();

		self::actAs(self::$reader->id);
		$this->assertEquals($type->files_folder_id, FilesService::get()->entityFolder($type, false)->id);

		self::actAs(self::$stranger->id);
		$this->expectException(Forbidden::class);
		FilesService::get()->entityFolder($type, false);
	}

	public function testReaderMayNotCreateTheFolder(): void
	{
		$type = $this->type();
		FilesService::system()->deleteFolders([$type->files_folder_id]);
		go()->getDbConnection()->update('ti_types', ['files_folder_id' => 0], ['id' => $type->id])->execute();
		$type = Type::model()->findByPk($type->id, false, true);

		self::actAs(self::$reader->id);
		$this->assertNull(FilesService::get()->entityFolder($type, false));
		$this->expectException(Forbidden::class);
		FilesService::get()->entityFolder($type);
	}

	public function testDeleteRemovesTheFolder(): void
	{
		$type = $this->type();
		$folderId = (int) $type->files_folder_id;

		$this->assertTrue($type->delete());

		$this->expectException(NotFound::class);
		FilesService::system()->getFolder($folderId);
	}
}
