<?php
namespace go\core\fs;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Field;
use go\core\model\FieldSet;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A blob may only be read by the user who created it, by users who may read an entity that references it, and by
 * administrators. Knowing the blob ID isn't enough: it would stay readable after access to the entity is revoked.
 */
class BlobAccessTest extends TestCase
{
	private static User $owner;
	private static User $other;
	private static User $admin;

	/** A note book only $owner may write */
	private static NoteBook $ownerBook;
	/** A note book only $other may write */
	private static NoteBook $otherBook;
	/** An address book only $other may write */
	private static AddressBook $otherAddressBook;

	/** Attachments custom field on contacts */
	private static FieldSet $fieldSet;
	private static Field $attachmentsField;

	private $authState;
	private array $noteIds = [];
	private array $contactIds = [];
	private array $noteBookIds = [];

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::$owner = self::newUser();
			self::$other = self::newUser();
			self::$admin = self::newUser([Group::ID_ADMINS]);

			self::$ownerBook = self::noteBookFor(self::$owner);
			self::$otherBook = self::noteBookFor(self::$other);

			self::$otherAddressBook = new AddressBook();
			self::$otherAddressBook->name = uniqid('blobaccess');
			self::$otherAddressBook->setAcl([self::$other->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			self::assertTrue(self::$otherAddressBook->save());

			self::$fieldSet = new FieldSet();
			self::$fieldSet->setEntity("Contact");
			self::$fieldSet->name = uniqid('blobaccess');
			self::assertTrue(self::$fieldSet->save());

			self::$attachmentsField = new Field();
			self::$attachmentsField->fieldSetId = self::$fieldSet->id;
			self::$attachmentsField->name = "Attachments";
			self::$attachmentsField->databaseName = uniqid('blobaccess');
			self::$attachmentsField->type = "Attachments";
			self::assertTrue(self::$attachmentsField->save(), var_export(self::$attachmentsField->getValidationErrors(), true));
		} catch (Throwable $e) {
			self::cleanUpFixtures();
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
			self::cleanUpFixtures();
		} finally {
			go()->setAuthState($authState);
		}
	}

	private static function cleanUpFixtures(): void
	{
		if (isset(self::$fieldSet) && !self::$fieldSet->isNew()) {
			FieldSet::delete(['id' => self::$fieldSet->id]);
		}
		if (isset(self::$otherAddressBook) && !self::$otherAddressBook->isNew()) {
			AddressBook::delete(['id' => self::$otherAddressBook->id]);
		}
		foreach (['ownerBook', 'otherBook'] as $book) {
			if (isset(self::$$book) && !self::$$book->isNew()) {
				NoteBook::delete(['id' => self::$$book->id]);
			}
		}
		foreach (['owner', 'other', 'admin'] as $user) {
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
		if ($this->noteIds) {
			Note::delete(['id' => $this->noteIds]);
		}
		if ($this->contactIds) {
			Contact::delete(['id' => $this->contactIds]);
		}
		if ($this->noteBookIds) {
			NoteBook::delete(['id' => $this->noteBookIds]);
		}
		go()->setAuthState($this->authState);
	}

	private static function newUser(array $groups = []): User
	{
		$name = uniqid('blobaccess');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if ($groups) {
			$user->groups = array_merge([Group::ID_EVERYONE], $groups);
		}
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));

		return $user;
	}

	private static function noteBookFor(User $user): NoteBook
	{
		$noteBook = new NoteBook();
		$noteBook->name = uniqid('blobaccess');
		$noteBook->setAcl([$user->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
		self::assertTrue($noteBook->save());

		return $noteBook;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/**
	 * A new blob, created by the given user
	 */
	private function blobOf(User $user, ?string $content = null): Blob
	{
		self::actAs($user->id);
		$blob = Blob::fromString($content ?? 'blob access test ' . uniqid('', true));
		$blob->name = 'test.txt';
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());

		return $blob;
	}

	/**
	 * Removes the grants of a blob, as if they expired, so only references give access.
	 */
	private function expireGrants(Blob $blob): void
	{
		go()->getDbConnection()->delete('core_blob_grant', ['blobId' => $blob->id])->execute();
	}

	private function noteWithImage(NoteBook $noteBook, Blob $blob): Note
	{
		$note = new Note();
		$note->noteBookId = $noteBook->id;
		$note->name = uniqid('blobaccess');
		$note->content = '<p><img src="' . Blob::url($blob->id) . '"></p>';

		return $note;
	}

	public function testCreatorMayRead(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$owner->id);
		$this->assertTrue($blob->mayRead());

		self::actAs(self::$other->id);
		$this->assertFalse($blob->mayRead());
	}

	/**
	 * Deduplication gives a second creator the existing blob. That creator must be able to read it too.
	 */
	public function testSecondCreatorOfSameContentMayRead(): void
	{
		$content = 'same content ' . uniqid('', true);
		$this->blobOf(self::$owner, $content);
		$blob = $this->blobOf(self::$other, $content);

		self::actAs(self::$other->id);
		$this->assertTrue($blob->mayRead());
	}

	public function testUploadOfExistingContentGrantsUploader(): void
	{
		$content = 'uploaded content ' . uniqid('', true);
		$this->blobOf(self::$owner, $content);

		self::actAs(self::$other->id);
		$tmp = File::tempFile('txt');
		$tmp->putContents($content);
		$blob = Blob::fromUpload($tmp, 'upload.txt', new \go\core\util\DateTime());

		$this->assertTrue($blob->mayRead());
	}

	public function testExpiredGrantNoLongerGivesAccess(): void
	{
		$blob = $this->blobOf(self::$owner);
		$this->expireGrants($blob);

		self::actAs(self::$owner->id);
		$this->assertFalse($blob->mayRead());
	}

	public function testReaderOfReferencingEntityMayRead(): void
	{
		$blob = $this->blobOf(self::$owner);
		$note = $this->noteWithImage(self::$ownerBook, $blob);
		$this->assertTrue($note->save(), var_export($note->getValidationErrors(), true));
		$this->noteIds[] = $note->id;
		$this->expireGrants($blob);

		self::actAs(self::$owner->id);
		$this->assertTrue($blob->mayRead(), "The owner may read the note");

		self::actAs(self::$other->id);
		$this->assertFalse($blob->mayRead(), "The other user may not read the note");
	}

	/**
	 * Uses a note book that is shared from the start: Acl caches permission levels for the whole process, so sharing
	 * $ownerBook during the test wouldn't be seen.
	 */
	public function testReaderOfSharedReferencingEntityMayRead(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$sharedBook = new NoteBook();
		$sharedBook->name = uniqid('blobaccess');
		$sharedBook->setAcl([
			self::$owner->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$other->getPersonalGroup()->id => Acl::LEVEL_READ
		]);
		$this->assertTrue($sharedBook->save());
		$this->noteBookIds[] = $sharedBook->id;

		$blob = $this->blobOf(self::$owner);
		$note = $this->noteWithImage($sharedBook, $blob);
		$this->assertTrue($note->save(), var_export($note->getValidationErrors(), true));
		$this->noteIds[] = $note->id;
		$this->expireGrants($blob);

		self::actAs(self::$other->id);
		$this->assertTrue($blob->mayRead());
	}

	public function testAdminMayRead(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$admin->id);
		$this->assertTrue($blob->mayRead());
	}

	public function testWithoutUserMayRead(): void
	{
		$blob = $this->blobOf(self::$owner);

		go()->setAuthState(new TemporaryState());
		$this->assertTrue($blob->mayRead(), "Server code without a user isn't restricted");
	}

	/**
	 * The guard that matters: without it, a user who knows a blob ID could reference it from their own entity and then
	 * read it through that entity.
	 */
	public function testCannotReferenceUnreadableBlobInImageTable(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$other->id);
		$note = $this->noteWithImage(self::$otherBook, $blob);
		$saved = $note->save();
		if ($saved) {
			$this->noteIds[] = $note->id;
		}

		$this->assertFalse($saved, "A note may not reference a blob its author can't read");
		$this->assertFalse($blob->mayRead());
	}

	public function testCannotReferenceUnreadableBlobInColumn(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$other->id);
		$contact = new Contact();
		$contact->addressBookId = self::$otherAddressBook->id;
		$contact->firstName = uniqid('blobaccess');
		$contact->photoBlobId = $blob->id;
		$saved = $contact->save();
		if ($saved) {
			$this->contactIds[] = $contact->id;
		}

		$this->assertFalse($saved, "A contact may not use a photo its author can't read");
		$this->assertArrayHasKey('photoBlobId', $contact->getValidationErrors());
	}

	private function contactWithAttachment(Blob $blob): Contact
	{
		$contact = new Contact();
		$contact->addressBookId = self::$otherAddressBook->id;
		$contact->firstName = uniqid('blobaccess');
		$contact->setCustomFields([self::$attachmentsField->databaseName => [
			['blobId' => $blob->id, 'name' => 'test.txt', 'description' => '']
		]]);
		return $contact;
	}

	/**
	 * Attachments custom fields store their blobs with raw SQL, outside the ORM tables
	 */
	public function testCannotReferenceUnreadableBlobInAttachmentsField(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$other->id);
		$contact = $this->contactWithAttachment($blob);
		$saved = $contact->save();
		if ($saved) {
			$this->contactIds[] = $contact->id;
		}

		$this->assertFalse($saved, "A contact may not attach a blob its author can't read");
	}

	public function testMayAttachOwnBlobInAttachmentsField(): void
	{
		$blob = $this->blobOf(self::$other);

		self::actAs(self::$other->id);
		$contact = $this->contactWithAttachment($blob);
		$this->assertTrue($contact->save(), var_export($contact->getValidationErrors(), true));
		$this->contactIds[] = $contact->id;
		$this->expireGrants($blob);

		$this->assertTrue($blob->mayRead(), "Readable through the contact");

		self::actAs(self::$owner->id);
		$this->assertFalse($blob->mayRead(), "The owner of the other note book may not read the contact");

		// Saving again keeps the attachment, though the grant expired
		self::actAs(self::$other->id);
		$contact = Contact::findById($contact->id);
		$contact->firstName .= ' changed';
		$contact->setCustomFields([self::$attachmentsField->databaseName => [
			['blobId' => $blob->id, 'name' => 'renamed.txt', 'description' => '']
		]]);
		$this->assertTrue($contact->save(), var_export($contact->getValidationErrors(), true));
	}

	public function testMayReferenceOwnBlob(): void
	{
		$blob = $this->blobOf(self::$other);

		self::actAs(self::$other->id);
		$contact = new Contact();
		$contact->addressBookId = self::$otherAddressBook->id;
		$contact->firstName = uniqid('blobaccess');
		$contact->photoBlobId = $blob->id;
		$this->assertTrue($contact->save(), var_export($contact->getValidationErrors(), true));
		$this->contactIds[] = $contact->id;
	}

	public function testFindReadable(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$owner->id);
		$this->assertNotNull(Blob::findReadable($blob->id));

		self::actAs(self::$other->id);
		$this->assertNull(Blob::findReadable($blob->id));
		$this->assertNull(Blob::findReadable('not a blob id'));
	}

	public function testAvatarIsReadableForEveryUser(): void
	{
		$blob = $this->blobOf(self::$owner);
		self::actAs(User::ID_SUPER_ADMIN);
		$owner = User::findById(self::$owner->id);
		$owner->avatarId = $blob->id;
		$this->assertTrue($owner->save(), var_export($owner->getValidationErrors(), true));
		$this->expireGrants($blob);

		try {
			self::actAs(self::$other->id);
			$this->assertTrue($blob->mayRead());
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			$owner->avatarId = null;
			$owner->save();
		}
	}

	private function blobPath(Blob $blob): string
	{
		return (new \go\core\TemplateParser())->addModel('blobId', $blob->id)->parse('{{blobId|blobPath}}');
	}

	public function testTemplateBlobPathOfUnreadableBlob(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$owner->id);
		$this->assertEquals('file://' . $blob->path(), $this->blobPath($blob));

		self::actAs(self::$other->id);
		$this->assertEquals('', $this->blobPath($blob));
	}

	public function testIcsImportOfUnreadableBlob(): void
	{
		$blob = $this->blobOf(self::$owner, "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nEND:VCALENDAR\r\n");

		self::actAs(self::$other->id);
		$this->expectException(\go\core\exception\NotFound::class);
		\go\modules\community\calendar\model\ICalendarHelper::calendarEventFromFile($blob->id)->current();
	}

	public function testMailAttachmentOfUnreadableBlob(): void
	{
		$blob = $this->blobOf(self::$owner);

		self::actAs(self::$other->id);
		$this->expectException(\go\core\exception\NotFound::class);
		(new \GO\Base\Mail\Message())->handleEmailFormInput([
			'content_type' => 'plain',
			'plainbody' => 'Test',
			'attachments' => json_encode([['blobId' => $blob->id, 'fileName' => 'test.txt']])
		]);
	}

	public function testMailInlineImageOfUnreadableBlobIsNotEmbedded(): void
	{
		$blob = $this->blobOf(self::$owner);
		$body = '<p><img src="' . Blob::url($blob->id) . '"></p>';

		self::actAs(self::$owner->id);
		$message = new \GO\Base\Mail\Message();
		$message->handleEmailFormInput(['content_type' => 'html', 'htmlbody' => $body]);
		$this->assertCount(1, $message->getAttachments());

		self::actAs(self::$other->id);
		$message = new \GO\Base\Mail\Message();
		$message->handleEmailFormInput(['content_type' => 'html', 'htmlbody' => $body]);
		$this->assertCount(0, $message->getAttachments());
	}

	public function testMailInlineAttachmentOfUnreadableBlob(): void
	{
		$blob = $this->blobOf(self::$owner);

		foreach ([['blobId' => $blob->id, 'tmp_file' => 'x'], ['blobId' => null, 'tmp_file' => $blob->id]] as $ia) {
			self::actAs(self::$other->id);
			try {
				(new \GO\Base\Mail\Message())->handleEmailFormInput([
					'content_type' => 'html',
					'htmlbody' => '<p><img src="token123"></p>',
					'inlineAttachments' => json_encode([$ia + ['token' => 'token123', 'from_file_storage' => false]])
				]);
				$this->fail('The blob of another user was embedded');
			} catch (\go\core\exception\NotFound $e) {
				$this->assertTrue(true);
			}
		}
	}

	public function testImportOfUnreadableBlob(): void
	{
		$blob = $this->blobOf(self::$owner, "name\nTest\n");

		self::actAs(self::$other->id);
		$this->expectException(\go\core\exception\NotFound::class);
		(new \go\modules\community\notes\controller\Note())->import(['blobId' => $blob->id, 'values' => ['noteBookId' => self::$otherBook->id]]);
	}
}
