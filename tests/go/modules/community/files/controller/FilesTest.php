<?php

namespace go\modules\community\files\controller;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\service\FilesService;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Files/addBlob and Files/entityFolder, like the e-mail module saves an attachment with them. The folders are the folders
 * of note books: the owner may delete in a book, the reader may only read and the stranger has no access.
 */
class FilesTest extends TestCase
{
	private static User $owner;
	private static User $reader;
	private static User $stranger;
	private static string $language;

	private $authState;

	/** @var int[] */
	private array $noteBookIds = [];

	/** @var string[] */
	private array $blobIds = [];

	public static function setUpBeforeClass(): void
	{
		// Acting as a new user switches to the language of that user
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::$owner = self::newUser();
			self::$reader = self::newUser();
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
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::cleanUpUsers();
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUpUsers(): void
	{
		foreach (['owner', 'reader', 'stranger'] as $user) {
			if (isset(self::$$user) && !self::$$user->isNew()) {
				User::delete(['id' => self::$$user->id]);
			}
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if ($this->noteBookIds) {
			NoteBook::delete(['id' => $this->noteBookIds]);
		}
		if ($this->blobIds) {
			Blob::delete(['id' => $this->blobIds]);
		}
		go()->setAuthState($this->authState);
	}

	private static function newUser(): User
	{
		$name = uniqid('filescontroller');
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

	/**
	 * Act as a user, also in the session of the old framework, which the old files module reads
	 */
	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function noteBook(): NoteBook
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$noteBook = new NoteBook();
		$noteBook->name = uniqid('filescontroller');
		$noteBook->setAcl([
			self::$owner->getPersonalGroup()->id => Acl::LEVEL_DELETE,
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ
		]);
		$this->assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());
		$this->noteBookIds[] = $noteBook->id;

		return $noteBook;
	}

	/**
	 * A blob that the user uploaded, so only that user may read it
	 */
	private function blob(int $userId, string $text): Blob
	{
		self::actAs($userId);
		$blob = Blob::fromString($text . ' ' . uniqid());
		$blob->name = 'attachment.txt';
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());
		$this->blobIds[] = $blob->id;

		return $blob;
	}

	public function testOwnerSavesABlobInAFolderUnderAFreeName(): void
	{
		$folderId = FilesService::system()->entityFolder($this->noteBook())->id;
		$blob = $this->blob(self::$owner->id, 'Invoice');

		$first = (new Files())->addBlob(['folderId' => $folderId, 'blobId' => $blob->id])->getArrayCopy();
		$this->assertSame('attachment.txt', $first['name'], 'the name of the blob');
		$this->assertSame($folderId, $first['folderId']);
		$this->assertSame($blob->getFile()->getContents(), FilesService::get()->contents($first['fileId']));

		$second = (new Files())->addBlob(['folderId' => $folderId, 'blobId' => $blob->id, 'name' => 'attachment.txt'])->getArrayCopy();
		$this->assertNotSame('attachment.txt', $second['name'], 'the first file is kept');

		$other = $this->blob(self::$owner->id, 'Replaced');
		$third = (new Files())->addBlob(['folderId' => $folderId, 'blobId' => $other->id, 'name' => 'attachment.txt', 'replace' => true])->getArrayCopy();
		$this->assertSame($first['fileId'], $third['fileId'], 'the user chose to replace it');
		$this->assertSame($other->getFile()->getContents(), FilesService::get()->contents($first['fileId']));
	}

	public function testReaderMayNotSaveInAFolder(): void
	{
		$folderId = FilesService::system()->entityFolder($this->noteBook())->id;
		$blob = $this->blob(self::$reader->id, 'Invoice');

		$this->expectException(Forbidden::class);
		(new Files())->addBlob(['folderId' => $folderId, 'blobId' => $blob->id]);
	}

	public function testBlobOfAnotherUserIsNotFound(): void
	{
		$folderId = FilesService::system()->entityFolder($this->noteBook())->id;
		$blob = $this->blob(self::$stranger->id, 'Not yours');

		self::actAs(self::$owner->id);
		$this->expectException(NotFound::class);
		(new Files())->addBlob(['folderId' => $folderId, 'blobId' => $blob->id]);
	}

	public function testEntityFolderNeedsPermissionOnTheItem(): void
	{
		$noteBook = $this->noteBook();

		self::actAs(self::$stranger->id);
		try {
			(new Files())->entityFolder(['entity' => 'NoteBook', 'entityId' => $noteBook->id]);
			$this->fail('A user without access to the item got its folder');
		} catch (Forbidden) {
		}

		self::actAs(self::$reader->id);
		try {
			(new Files())->entityFolder(['entity' => 'NoteBook', 'entityId' => $noteBook->id]);
			$this->fail('A reader of the item created its folder');
		} catch (Forbidden) {
		}

		self::actAs(self::$owner->id);
		$folderId = (new Files())->entityFolder(['entity' => 'NoteBook', 'entityId' => $noteBook->id])['folderId'];
		$this->assertSame(FilesService::system()->entityFolder(NoteBook::findById($noteBook->id), false)->id, $folderId);
	}

	public function testEntityFolderOfAnUnknownItem(): void
	{
		self::actAs(self::$owner->id);
		try {
			(new Files())->entityFolder(['entity' => 'NoSuchEntity', 'entityId' => 1]);
			$this->fail('An unknown entity type was accepted');
		} catch (InvalidArguments) {
		}

		$this->expectException(NotFound::class);
		(new Files())->entityFolder(['entity' => 'NoteBook', 'entityId' => 999999999]);
	}
}
