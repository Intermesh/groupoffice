<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\model\User;
use GO\Files\Controller\FolderController;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * files/folder/processUploadQueue takes the file name and sub folders from the client. They must not be able to
 * write outside the destination folder with "../".
 */
class UploadQueuePathTraversalTest extends TestCase
{
	private $authState;
	private bool $ignoreAcl;
	private User $user;
	private Folder $homeFolder;
	/** @var string[] Paths outside the home folder that a traversal would write to */
	private array $escapedPaths = [];
	/** @var string[] */
	private array $blobIds = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->ignoreAcl = \GO::$ignoreAclPermissions;

		$name = uniqid('traversal');
		$this->user = new User();
		$this->user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), var_export($this->user->getValidationErrors(), true));

		$this->actAs($this->user->id);
		$this->homeFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk($this->user->id));
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		// Only present if a guard failed
		foreach ($this->escapedPaths as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}

		if (!empty($this->blobIds)) {
			Blob::delete(['id' => $this->blobIds]);
		}

		$this->homeFolder->delete(true);
		User::delete(['id' => $this->user->id]);

		\GO::$ignoreAclPermissions = $this->ignoreAcl;
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function processUploadQueue(array $blobs): array
	{
		$controller = new FolderController();
		$method = new \ReflectionMethod($controller, 'actionProcessUploadQueue');
		$method->setAccessible(true);

		return $method->invoke($controller, [
			'destination_folder_id' => $this->homeFolder->id,
			'overwrite' => 'yes',
			'blobs' => json_encode($blobs)
		]);
	}

	/**
	 * Path of $name in the folder $levels above the home folder. Registered for clean up.
	 */
	private function escapedPath(int $levels, string $name): string
	{
		$path = dirname($this->homeFolder->fsFolder->path(), $levels) . '/' . $name;
		$this->escapedPaths[] = $path;
		return $path;
	}

	private function createBlob(): Blob
	{
		$blob = Blob::fromString('traversal test ' . uniqid());
		$blob->type = 'text/plain';
		$blob->name = 'test.txt';
		$this->assertTrue($blob->save(), var_export($blob->getValidationErrors(), true));
		$this->blobIds[] = $blob->id;
		return $blob;
	}

	public function testFileNameCannotEscapeDestinationFolder(): void
	{
		$name = 'traversal_' . $this->user->username . '.txt';
		$escaped = $this->escapedPath(2, $name);
		$blob = $this->createBlob();

		$this->processUploadQueue([['id' => $blob->id, 'name' => '../../' . $name]]);

		$this->assertFileDoesNotExist($escaped);
		$this->assertFileExists($this->homeFolder->fsFolder->path() . '/' . $name);
	}

	public function testSubfolderCannotEscapeDestinationFolder(): void
	{
		$name = $this->user->username . '.txt';
		$escaped = [$this->escapedPath(2, $name), $this->escapedPath(1, $name)];
		$blob = $this->createBlob();

		$this->processUploadQueue([['id' => $blob->id, 'name' => $name, 'subfolder' => ['..', '..']]]);

		$this->assertFileDoesNotExist($escaped[0]);
		$this->assertFileDoesNotExist($escaped[1]);
	}

	/**
	 * The attachments of the e-mail that a ticket is made from are temporary files. Their paths come from the client too.
	 */
	public function testTemporaryFileCannotComeFromOutsideTheTemporaryFolder(): void
	{
		$outside = $this->escapedPath(1, 'secret_' . $this->user->username . '.txt');
		file_put_contents($outside, 'secret');
		$relative = str_repeat('../', substr_count(trim(\GO::config()->tmpdir, '/'), '/') + 1) . ltrim($outside, '/');
		$this->assertFileExists(\GO::config()->tmpdir . $relative);

		$user = \GO\Base\Model\User::model()->findByPk($this->user->id);
		$response = [];
		$params = ['tmp_files' => json_encode([['name' => 'x.txt', 'tmp_file' => $relative]])];
		$controller = new class($this->homeFolder->id) extends FolderController {
			public function __construct(private readonly int $folderId)
			{
				parent::__construct();
			}

			public function checkModelFolder($model, $saveModel = false, $mustExist = false)
			{
				return $this->folderId;
			}
		};
		try {
			$controller->processAttachments($response, $user, $params);
			$this->fail('A file outside the temporary folder was added');
		} catch (\Exception $e) {
			$this->assertStringContainsString('invalid', $e->getMessage());
			$this->assertFileExists($outside);
			$this->assertFileDoesNotExist($this->homeFolder->fsFolder->path() . '/' . basename($outside));
		}
	}

	public function testFolderModelRejectsTraversalName(): void
	{
		$folder = new Folder();
		$folder->parent_id = $this->homeFolder->id;
		$folder->name = '../escaped';

		$this->assertFalse($folder->validate());
		$this->assertTrue($folder->hasValidationErrors('name'));
	}

	public function testFilesystemMoveRejectsTraversalName(): void
	{
		$file = \GO\Base\Fs\File::tempFile();
		$file->touch();
		$escaped = $this->escapedPath(1, 'escaped_' . $this->user->username . '.txt');

		try {
			$file->move($this->homeFolder->fsFolder, '../' . basename($escaped));
			$this->fail('File::move() accepted a name with "../"');
		} catch (\InvalidArgumentException $e) {
			$this->assertFileDoesNotExist($escaped);
		} finally {
			$file->delete();
		}
	}
}
