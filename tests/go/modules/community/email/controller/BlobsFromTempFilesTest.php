<?php

namespace go\modules\community\email\controller;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Email/blobsFromTempFiles turns the temporary files that a module of the old framework made for the composer into
 * blobs. The paths come from the client, so only files in the user's own temporary folder may be taken.
 */
class BlobsFromTempFilesTest extends TestCase
{
	/** @var array<string, User> */
	private static array $users = [];

	private static $authState;

	/** @var string[] Paths that a test made */
	private array $paths = [];

	/** @var string[] */
	private array $blobIds = [];

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			foreach (['user', 'other'] as $role) {
				$name = uniqid('emtmp' . $role);
				$user = new User();
				$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$role] = $user;
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (self::$users as $user) {
			User::delete(['id' => $user->id]);
		}
		self::$users = [];
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(self::$users['user']->id));
	}

	protected function tearDown(): void
	{
		foreach (array_reverse($this->paths) as $path) {
			if (is_link($path) || is_file($path)) {
				unlink($path);
			}
		}
		if ($this->blobIds) {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Blob::delete(['id' => $this->blobIds]);
		}
	}

	/**
	 * A file in the temporary folder of a user, as File::tempFile() makes it
	 *
	 * @return string The path relative to the temporary folder, like the old framework gives it
	 */
	private function tempFile(string $role, string $name, string $content): string
	{
		$path = \GO::config()->getTempFolder(true, self::$users[$role]->id)->path() . '/' . $name;
		file_put_contents($path, $content);
		$this->paths[] = $path;
		return substr($path, strlen(\GO::config()->tmpdir));
	}

	private function call(array $files): array
	{
		$result = (new Email())->blobsFromTempFiles(['files' => $files])->getArrayCopy();
		foreach ($result['created'] ?? [] as $blob) {
			$this->blobIds[] = $blob['blobId'];
		}
		return $result;
	}

	public function testOwnFileBecomesABlob(): void
	{
		$content = '%PDF-1.4 ' . uniqid();
		$tmpFile = $this->tempFile('user', uniqid('invoice') . '.pdf', $content);

		$result = $this->call([['tmpFile' => $tmpFile, 'name' => 'Invoice 12.pdf']]);

		$this->assertNull($result['notCreated']);
		$blob = $result['created'][0];
		$this->assertSame('Invoice 12.pdf', $blob['name']);
		$this->assertSame('application/pdf', $blob['type']);
		$this->assertSame(strlen($content), $blob['size']);
		$this->assertSame($content, Blob::findById($blob['blobId'])->getFile()->getContents());
		$this->assertFileDoesNotExist(\GO::config()->tmpdir . $tmpFile, 'the temporary file is taken');
	}

	public function testFileOfAnotherUserIsRefused(): void
	{
		$tmpFile = $this->tempFile('other', uniqid('secret') . '.txt', 'secret');

		$result = $this->call([['tmpFile' => $tmpFile, 'name' => 'secret.txt']]);

		$this->assertNull($result['created']);
		$this->assertSame('notFound', $result['notCreated'][0]->type);
		$this->assertFileExists(\GO::config()->tmpdir . $tmpFile);
	}

	public function testPathOutOfTheFolderIsRefused(): void
	{
		$other = $this->tempFile('other', uniqid('secret') . '.txt', 'secret');
		$own = $this->tempFile('user', uniqid('mine') . '.txt', 'mine');
		$ownFolder = dirname($own);

		// a symbolic link in the user's own folder to the file of the other user
		$link = \GO::config()->tmpdir . $ownFolder . '/' . uniqid('link') . '.txt';
		symlink(\GO::config()->tmpdir . $other, $link);
		$this->paths[] = $link;

		$result = $this->call([
			['tmpFile' => $ownFolder . '/../' . $other, 'name' => 'a.txt'],
			['tmpFile' => substr($link, strlen(\GO::config()->tmpdir)), 'name' => 'b.txt'],
			['tmpFile' => $ownFolder, 'name' => 'folder'],
			['tmpFile' => '/etc/passwd', 'name' => 'passwd'],
			['tmpFile' => '../../etc/passwd', 'name' => 'passwd'],
		]);

		$this->assertNull($result['created']);
		$this->assertSame([0, 1, 2, 3, 4], array_keys($result['notCreated']));
		$this->assertFileExists(\GO::config()->tmpdir . $other);
	}

	public static function invalidFiles(): array
	{
		return [
			'not a list' => [['tmpFile' => 'a', 'name' => 'a']],
			'no name' => [[['tmpFile' => 'a']]],
			'path not a string' => [[['tmpFile' => ['a'], 'name' => 'a']]],
			'too many' => [array_fill(0, Email::MAX_TEMP_FILES + 1, ['tmpFile' => 'a', 'name' => 'a'])],
		];
	}

	#[DataProvider('invalidFiles')]
	public function testInvalidFiles(array $files): void
	{
		$this->expectException(InvalidArguments::class);
		$this->call($files);
	}
}
