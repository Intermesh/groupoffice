<?php
namespace go\modules\business\fileconverter\controller;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\fileconverter\model\Settings;
use go\modules\business\fileconverter\service\IService;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\FolderInfo;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * Converts nothing: the "PDF" tells what the service got
 */
class FakeService implements IService
{
	public static int $calls = 0;

	public function convert(Blob $source, string $extension, File $output, string $format = 'pdf'): void
	{
		self::$calls++;
		$output->putContents($format . ' of ' . $extension . ': ' . $source->getFile()->getContents());
	}
}

/**
 * Files are converted with the permissions of the user, and the PDF is added to the folder of the file
 */
class FileConverterTest extends TestCase
{
	use ModuleTablesTrait;

	private static $state;
	private static ?User $owner = null;
	private static ?User $reader = null;
	private static ?FolderInfo $folder = null;
	private static ?FileInfo $file = null;

	public static function setUpBeforeClass(): void
	{
		self::$state = go()->getAuthState();
		class_exists('go\modules\business\fileconverter\service\Fake', false)
			|| class_alias(FakeService::class, 'go\modules\business\fileconverter\service\Fake');

		try {
			self::actAs(User::ID_SUPER_ADMIN);
			// the module has no tables of its own
			$sql = File::tempFile('sql');
			$sql->putContents('');
			self::installModuleTables('business', 'fileconverter', $sql->getPath());
			$sql->delete();
			// not saved
			Settings::get()->serviceType = 'fake';

			self::$owner = self::createUser('convowner');
			self::$reader = self::createUser('convreader');

			self::actAs(self::$owner->id);
			$files = FilesService::get();
			self::$folder = $files->homeFolder((int) self::$owner->id);
			self::$file = $files->add(self::$folder->id, 'My letter', 'Letter 1.2.DOCX');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call it when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$folder) {
			FilesService::system()->deleteFolders([self::$folder->id]);
		}
		foreach ([self::$owner, self::$reader] as $user) {
			if ($user) {
				User::delete(['id' => $user->id]);
			}
		}
		self::$folder = self::$file = self::$owner = self::$reader = null;
		self::uninstallModuleTables();
		Settings::flushCache();
		go()->setAuthState(self::$state);
	}

	protected function setUp(): void
	{
		FakeService::$calls = 0;
		self::actAs(self::$owner->id);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private function controller(): FileConverter
	{
		// the module can't be installed without a license, and the constructor needs its rights
		return (new \ReflectionClass(FileConverter::class))->newInstanceWithoutConstructor();
	}

	public function testDownloadAsPdf(): void
	{
		$result = $this->controller()->toPdf(['id' => (string) self::$file->id]);

		$this->assertSame('Letter 1.2.pdf', $result['name']);
		$blob = Blob::findReadable($result['blobId']);
		$this->assertNotNull($blob, 'The user must be able to download the PDF');
		$this->assertSame('pdf of docx: My letter', $blob->getFile()->getContents());
		$this->assertSame('application/pdf', $blob->type);
	}

	public function testSaveAsPdfKeepsAnExistingFile(): void
	{
		$first = $this->controller()->saveAsPdf(['id' => (string) self::$file->id]);
		$second = $this->controller()->saveAsPdf(['id' => (string) self::$file->id]);

		$this->assertSame('Letter 1.2.pdf', $first['name']);
		$this->assertNotSame($first['id'], $second['id']);
		$this->assertNotSame($first['name'], $second['name']);

		$saved = FilesService::get()->getFile((int) $first['id']);
		$this->assertSame(self::$folder->id, $saved->folderId);
		$this->assertSame('pdf of docx: My letter', FilesService::get()->contents($saved->id));
	}

	public static function methods(): array
	{
		return ['download' => ['toPdf'], 'save' => ['saveAsPdf']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('methods')]
	public function testFileOfSomeoneElseIsNotConverted(string $method): void
	{
		self::actAs(self::$reader->id);
		try {
			$this->controller()->$method(['id' => (string) self::$file->id]);
			$this->fail('A file without read permission was converted');
		} catch (Forbidden) {
			// as expected
		}
		$this->assertSame(0, FakeService::$calls);
	}

	public function testReaderMayDownloadButNotSave(): void
	{
		$folder = new FileNode();
		$folder->setValues(['@type' => 'Directory', 'parentId' => self::$folder->id, 'name' => 'Shared']);
		$folder->setAcl([self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		$file = FilesService::get()->add((int) $folder->id, 'Shared letter', 'Shared.docx');

		self::actAs(self::$reader->id);
		$this->assertSame('Shared.pdf', $this->controller()->toPdf(['id' => (string) $file->id])['name']);
		$this->assertSame(1, FakeService::$calls);

		$this->expectException(Forbidden::class);
		try {
			$this->controller()->saveAsPdf(['id' => (string) $file->id]);
		} finally {
			$this->assertSame(1, FakeService::$calls, 'It must be refused before the file is converted');
		}
	}
}
