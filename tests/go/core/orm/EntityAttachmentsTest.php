<?php
namespace go\core\orm;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\User;
use go\core\validate\ErrorCode;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\FolderInfo;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

/**
 * Blobs set with Entity::setAttachments() are added to the files folder of the entity by the files module. So they get
 * a database record and are checked for write permission on the folder, the quota and a valid name.
 */
class EntityAttachmentsTest extends TestCase
{
	private $authState;

	/*
	 * The users that only act and the address book are created once for the class. Tests change the contact, so every
	 * test gets a new one.
	 */
	private static User $reader;
	private static User $writer;
	private static AddressBook $addressBook;
	private Contact $contact;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::$reader = self::createUser('eareader');
			self::$writer = self::createUser('eawriter');

			self::$addressBook = new AddressBook();
			self::$addressBook->name = uniqid('eabook');
			self::$addressBook->setAcl([
				self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ,
				self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE
			]);
			self::assertTrue(self::$addressBook->save(), self::$addressBook->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		if (isset(self::$addressBook) && isset(self::$addressBook->id)) {
			AddressBook::delete(['id' => self::$addressBook->id]);
		}
		$userIds = [];
		foreach (['reader', 'writer'] as $prop) {
			if (isset(self::$$prop)) {
				$userIds[] = self::$$prop->id;
			}
		}
		if ($userIds) {
			Contact::delete(['goUserId' => $userIds]);
			User::delete(['id' => $userIds]);
		}
		go()->setAuthState($authState);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);

		$this->contact = new Contact();
		$this->contact->addressBookId = self::$addressBook->id;
		$this->contact->firstName = 'Entity';
		$this->contact->lastName = uniqid('Attachments');
		$this->assertTrue($this->contact->save(), $this->contact->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$contact = Contact::findById($this->contact->id);
		if ($contact) {
			$folder = FilesService::system()->entityFolder($contact, false);
			if ($folder) {
				FilesService::system()->deleteFolders([$folder->id]);
			}
		}
		Contact::delete(['id' => $this->contact->id]);
		go()->setAuthState($this->authState);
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
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		// The legacy session switches PHP to the timezone of the user. Keep the timezone, or later tests write local
		// times into UTC columns.
		$timezone = date_default_timezone_get();
		\GO::session()->setCurrentUser($userId);
		date_default_timezone_set($timezone);
	}

	/**
	 * Upload a blob as the given user. Only that user may attach it, see Blob::mayRead().
	 */
	private function createBlob(string $name, string $content, int $userId): Blob
	{
		self::actAs($userId);
		$blob = Blob::fromString($content);
		$blob->name = $name;
		$blob->type = 'text/markdown';
		$this->assertTrue($blob->save(), $blob->getValidationErrorsAsString());
		return $blob;
	}

	/**
	 * Save the contact with attachments as the given user
	 *
	 * @return Contact The contact that was saved, to check its validation errors
	 */
	private function saveWithAttachments(int $userId, array $attachments): Contact
	{
		self::actAs($userId);
		$contact = Contact::findById($this->contact->id);
		$contact->setAttachments($attachments);
		$contact->save();
		return $contact;
	}

	private function filesFolder(): ?FolderInfo
	{
		return FilesService::system()->entityFolder(Contact::findById($this->contact->id), false);
	}

	/**
	 * The content of a file in a folder, null when there is no such file
	 */
	private static function contentOf(FolderInfo $folder, string $name): ?string
	{
		$file = FilesService::system()->findFileInFolder($folder->id, $name);
		return $file ? FilesService::system()->contents($file->id) : null;
	}

	public function testWriterAddsAFileWithADatabaseRecord(): void
	{
		$content = uniqid('# Functional design ');
		$blob = $this->createBlob('design.md', $content, self::$writer->id);

		$contact = $this->saveWithAttachments(self::$writer->id, [['blobId' => $blob->id]]);
		$this->assertFalse($contact->hasValidationErrors(), $contact->getValidationErrorsAsString());

		$folder = $this->filesFolder();
		$this->assertNotNull($folder);
		$this->assertEquals($folder->id, Contact::findById($this->contact->id)->filesFolderId);

		$this->assertEquals($content, self::contentOf($folder, 'design.md'));

		// A second save doesn't add the same attachments again
		$contact->jobTitle = 'Changed';
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		$this->assertNull(FilesService::system()->findFileInFolder($folder->id, 'design (1).md'));
	}

	public function testReaderMayNotAddAFile(): void
	{
		$blob = $this->createBlob('design.md', uniqid('reader '), self::$reader->id);

		$contact = $this->saveWithAttachments(self::$reader->id, [['blobId' => $blob->id]]);

		$this->assertEquals(ErrorCode::FORBIDDEN, $contact->getValidationError('attachments')['code'] ?? null);
		$this->assertNotOnDiskOrRecorded('design.md');
	}

	public function testNoFileIsAddedWhenALaterAttachmentFails(): void
	{
		$blob = $this->createBlob('first.md', uniqid('first '), self::$writer->id);

		$contact = $this->saveWithAttachments(self::$writer->id, [
			['blobId' => $blob->id],
			['blobId' => str_repeat('0', 40)]
		]);

		$this->assertEquals(ErrorCode::NOT_FOUND, $contact->getValidationError('attachments')['code'] ?? null);
		$this->assertNotOnDiskOrRecorded('first.md');
	}

	public function testCreateWithAttachments(): void
	{
		$content = uniqid('# Created ');
		$blob = $this->createBlob('created.md', $content, self::$writer->id);

		self::actAs(self::$writer->id);
		$contact = new Contact();
		$contact->addressBookId = self::$addressBook->id;
		$contact->firstName = 'Created';
		$contact->lastName = uniqid('WithAttachments');
		$contact->setAttachments([['blobId' => $blob->id]]);
		$saved = $contact->save();

		self::actAs(User::ID_SUPER_ADMIN);
		try {
			$this->assertTrue($saved, $contact->getValidationErrorsAsString());
			$folder = FilesService::system()->entityFolder(Contact::findById($contact->id), false);
			$this->assertNotNull($folder);
			$this->assertSame((int) Contact::findById($contact->id)->filesFolderId, $folder->id);
			$this->assertEquals($content, self::contentOf($folder, 'created.md'));
		} finally {
			$folder = isset($contact->id) ? FilesService::system()->entityFolder(Contact::findById($contact->id), false) : null;
			if ($folder) {
				FilesService::system()->deleteFolders([$folder->id]);
			}
			if (isset($contact->id)) {
				Contact::delete(['id' => $contact->id]);
			}
		}
	}

	/**
	 * The file isn't in the folder of the contact. Its content is a blob, so a save that rolls back leaves nothing.
	 */
	private function assertNotOnDiskOrRecorded(string $name): void
	{
		$folder = $this->filesFolder();
		if (!$folder) {
			return;
		}
		$this->assertNull(FilesService::system()->findFileInFolder($folder->id, $name), "$name is in the folder");
	}

	public function testInvalidNameIsRefused(): void
	{
		$blob = $this->createBlob('../escape.md', uniqid('escape '), self::$writer->id);

		$contact = $this->saveWithAttachments(self::$writer->id, [['blobId' => $blob->id]]);

		$this->assertEquals(ErrorCode::INVALID_INPUT, $contact->getValidationError('attachments')['code'] ?? null);
		$folderPath = rtrim(\GO::config()->file_storage_path, '/') . '/' . Contact::findById($this->contact->id)->buildFilesPath();
		$this->assertFileDoesNotExist(dirname($folderPath) . '/escape.md', 'The file was written outside the folder');
	}

	public function testQuotaIsChecked(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		// in MB; the files in the home folder of the user who adds the attachment count
		go()->getDbConnection()->update('core_user', ['disk_quota' => 1], ['id' => self::$writer->id])->execute();

		try {
			// each fits, together they don't
			$first = $this->createBlob('design.md', str_repeat('q', 600 * 1024) . uniqid(), self::$writer->id);
			$second = $this->createBlob('plan.md', str_repeat('p', 600 * 1024) . uniqid(), self::$writer->id);
			$contact = $this->saveWithAttachments(self::$writer->id, [['blobId' => $first->id], ['blobId' => $second->id]]);

			$this->assertEquals(ErrorCode::INVALID_INPUT, $contact->getValidationError('attachments')['code'] ?? null);
			$this->assertNotOnDiskOrRecorded('design.md');
			$this->assertNotOnDiskOrRecorded('plan.md');
		} finally {
			go()->getDbConnection()->update('core_user', ['disk_quota' => null], ['id' => self::$writer->id])->execute();
		}
	}

	/**
	 * Knowing the ID of a blob someone else uploaded isn't enough to attach it
	 */
	public function testBlobOfOtherUserIsRefused(): void
	{
		$blob = $this->createBlob('secret.md', uniqid('secret '), self::$reader->id);

		$contact = $this->saveWithAttachments(self::$writer->id, [['blobId' => $blob->id]]);

		$this->assertEquals(ErrorCode::NOT_FOUND, $contact->getValidationError('attachments')['code'] ?? null);
		$this->assertNotOnDiskOrRecorded('secret.md');
	}

	public function testUnknownBlobIsRefused(): void
	{
		$contact = $this->saveWithAttachments(self::$writer->id, [['blobId' => str_repeat('0', 40)]]);

		$this->assertEquals(ErrorCode::NOT_FOUND, $contact->getValidationError('attachments')['code'] ?? null);
	}
}
