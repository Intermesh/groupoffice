<?php

namespace go\core\controller;

use go\core\auth\TemporaryState;
use go\core\exception\NotFound;
use go\core\fs\Blob as BlobModel;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\User;
use PHPUnit\Framework\TestCase;
use Throwable;
use ZipArchive;

/**
 * Blob/zip: a zip file of the blobs that the user may read
 */
class BlobTest extends TestCase
{
	private static User $owner;
	private static User $stranger;
	private static string $language;

	private $authState;

	/** @var string[] */
	private array $blobIds = [];

	public static function setUpBeforeClass(): void
	{
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$owner = self::newUser();
			self::$stranger = self::newUser();
		} catch (Throwable $e) {
			self::cleanUpUsers();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::cleanUpUsers();
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUpUsers(): void
	{
		foreach (['owner', 'stranger'] as $user) {
			if (isset(self::$$user) && !self::$$user->isNew()) {
				User::delete(['id' => self::$$user->id]);
			}
		}
	}

	private static function newUser(): User
	{
		$name = uniqid('blobzip');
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

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if ($this->blobIds) {
			BlobModel::delete(['id' => $this->blobIds]);
		}
		go()->setAuthState($this->authState);
	}

	/**
	 * A blob that the user uploaded, so only that user may read it
	 */
	private function blob(int $userId, string $name, string $text): BlobModel
	{
		go()->setAuthState(new TemporaryState($userId));
		$blob = BlobModel::fromString($text . ' ' . uniqid());
		$blob->name = $name;
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());
		$this->blobIds[] = $blob->id;

		return $blob;
	}

	public function testZipsTheBlobsWithUniqueNames(): void
	{
		$first = $this->blob(self::$owner->id, 'notes.txt', 'First');
		$second = $this->blob(self::$owner->id, 'Notes.txt', 'Second');
		$third = $this->blob(self::$owner->id, 'other.txt', 'Third');

		$result = (new Blob())->zip(['blobIds' => [$first->id, $second->id, $third->id], 'name' => 'Attachments/of mail'])->getArrayCopy();
		$this->blobIds[] = $result['blobId'];
		$this->assertSame('Attachmentsof mail.zip', $result['name'], 'no slash in the name');

		$zipBlob = BlobModel::findReadable($result['blobId']);
		$this->assertNotNull($zipBlob, 'the user may read the zip file');
		$this->assertSame('application/zip', $zipBlob->type);

		$zip = new ZipArchive();
		$this->assertTrue($zip->open($zipBlob->path()));
		$this->assertSame($first->getFile()->getContents(), $zip->getFromName('notes.txt'));
		$this->assertSame($second->getFile()->getContents(), $zip->getFromName('Notes (1).txt'));
		$this->assertSame($third->getFile()->getContents(), $zip->getFromName('other.txt'));
		$this->assertSame(3, $zip->numFiles);
		$zip->close();
	}

	public function testBlobOfAnotherUserIsNotZipped(): void
	{
		$mine = $this->blob(self::$owner->id, 'mine.txt', 'Mine');
		$theirs = $this->blob(self::$stranger->id, 'theirs.txt', 'Not yours');

		go()->setAuthState(new TemporaryState(self::$owner->id));
		$this->expectException(NotFound::class);
		(new Blob())->zip(['blobIds' => [$mine->id, $theirs->id]]);
	}

	public function testNeedsBlobIds(): void
	{
		go()->setAuthState(new TemporaryState(self::$owner->id));
		$this->expectException(InvalidArguments::class);
		(new Blob())->zip(['blobIds' => []]);
	}
}
