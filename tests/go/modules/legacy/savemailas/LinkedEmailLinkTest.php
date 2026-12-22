<?php

namespace go\modules\legacy\savemailas;

use go\base\mail\imap\ReplayServer;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\Address;
use go\core\model\Acl;
use go\core\model\Link;
use go\core\util\DateTime;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\addressbook\model\Settings as AddressBookSettings;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\write\AutoLinkTags;
use go\modules\community\files\service\FilesService;
use GO\Savemailas\Controller\LinkedEmail as LinkedEmailController;
use GO\Savemailas\Model\LinkedEmail;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../community/email/fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * Linking messages of the new e-mail module to items: the copy has the permissions of the item, and only readable
 * messages can be linked to readable items
 */
class LinkedEmailLinkTest extends TestCase
{
	use AccountFixtureTrait {
		actAs as private actAsUser;
	}
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	const GREETING = "* OK IMAP test server ready\r\n";

	const SOURCE = "Message-ID: <linked@example.com>\r\nSubject: Order\r\nFrom: alice@example.com\r\n\r\nHello\r\n";

	private string $emailId;

	private int $mailboxId;

	/**
	 * @var string[] The sources the mail server gave, whose blobs are removed
	 */
	private array $sources = [];

	/**
	 * @var int[] Contacts a test made
	 */
	private array $contactIds = [];

	/**
	 * @var int[] Address books a test made
	 */
	private array $bookIds = [];

	/**
	 * @var array{string, array}|null The setting "autoLink" of the address book and its books before a test changed it
	 */
	private ?array $autoLinkSetting = null;

	private ?ReplayServer $server = null;

	private int $tag = 1;

	private static AddressBook $book;

	private static Contact $contact;

	private static AddressBook $privateBook;

	private static Contact $privateContact;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(LinkedEmailController::class)) {
			self::markTestSkipped('The savemailas module is not available');
		}
		self::setUpUsers();
		try {
			self::installModuleTables(null, 'savemailas', go()->getEnvironment()->getInstallPath() . '/promodules/savemailas/install/install.sql');
			// the writer has no access to the module, the delegate has but may not read the contact
			foreach (['reader', 'stranger', 'delegate'] as $role) {
				self::grantModuleRights('legacy', 'savemailas', self::$users[$role], ['mayRead']);
			}

			// a contact the reader and the stranger may change, with files, and one only the administrator may read
			self::$book = self::book([
				self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_WRITE,
				self::$users['stranger']->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			]);
			self::$contact = self::contact(self::$book);
			self::$privateBook = self::book([]);
			self::$privateContact = self::contact(self::$privateBook);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
		foreach (['book', 'privateBook'] as $name) {
			if (isset(self::$$name)) {
				AddressBook::delete(['id' => self::$$name->id]);
			}
		}
		if (isset(self::$users)) {
			foreach (['reader', 'stranger', 'delegate'] as $role) {
				if (isset(self::$users[$role]) && go()->getModule(null, 'savemailas')) {
					self::revokeModuleRights('legacy', 'savemailas', self::$users[$role]);
				}
			}
		}
		self::uninstallModuleTables();
		self::tearDownUsers();
	}

	/**
	 * Act as a user, also in the legacy code: \GO::user() keeps the user it got first from the auth state, and the
	 * legacy model cache the permissions of the user who loaded a model
	 */
	private function actAs(string $role): void
	{
		$this->actAsUser($role);
		\GO::session()->setCurrentUser(go()->getAuthState()->getUserId());
		// a cached model keeps the permission level of the user who loaded it
		\GO::modelCache()->remove(LinkedEmail::class);
	}

	private static function book(array $acl): AddressBook
	{
		$book = new AddressBook();
		$book->name = uniqid('linked');
		$book->setAcl($acl);
		self::assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private static function contact(AddressBook $book): Contact
	{
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->firstName = 'Bob';
		$contact->lastName = uniqid();
		self::assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		return $contact;
	}

	protected function setUp(): void
	{
		$this->setUpAccount();

		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox',
		])->execute();
		$this->mailboxId = $mailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 5);
		$message->flags = [];
		$message->internaldate = new DateTime('2026-12-01 10:00:00');
		$message->size = strlen(self::SOURCE);
		$message->subject = 'Order';
		$message->from = new Address('alice@example.com');
		$message->messageId = 'linked@example.com';
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '6', '1']);
		$this->emailId = (string) (new EmailIndex((int) $this->account->id, (int) $this->account->getAclId()))->addMessage($mailboxId, $message);
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->actAs('admin');
		foreach (LinkedEmail::model()->findByAttribute('uid', 'linked@example.com') as $linkedEmail) {
			$file = new \GO\Base\Fs\File(\GO::config()->file_storage_path . $linkedEmail->path);
			$linkedEmail->delete(true);
			if ($file->exists()) {
				$file->delete();
			}
		}
		foreach (array_unique([self::SOURCE, ...$this->sources]) as $source) {
			Blob::delete(['id' => sha1($source)]);
		}
		if ($this->contactIds) {
			Contact::delete(['id' => $this->contactIds]);
		}
		if ($this->bookIds) {
			AddressBook::delete(['id' => $this->bookIds]);
		}
		if (isset($this->autoLinkSetting)) {
			$this->setAutoLink(...$this->autoLinkSetting);
		}
		$this->tearDownAccount();
	}

	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	/**
	 * The mail server of the account, which gives the source of the message once
	 */
	private function serve(string $source = self::SOURCE): void
	{
		$this->sources[] = $source;
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1] Logged in\r\n"]],
			$this->command('SELECT "INBOX"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID FETCH 5 (BODYSTRUCTURE)', "* 1 FETCH (UID 5 BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 6 1 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 5 BODY.PEEK[]', "* 1 FETCH (UID 5 BODY[] {" . strlen($source) . "}\r\n" . $source . ")\r\n"),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
		));
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
	}

	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	private function link(array $links, ?array $emailIds = null): array
	{
		return (new LinkedEmailController())->link(['emailIds' => $emailIds ?? [$this->emailId], 'links' => $links]);
	}

	public function testReaderLinksAMessageToAContact(): void
	{
		$this->serve();
		$this->actAs('reader');
		$result = $this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]]);
		$this->assertReplayComplete();

		$linkedEmailId = $result['linked'][$this->emailId][0];
		$this->actAs('admin');
		$linkedEmail = LinkedEmail::model()->findByPk($linkedEmailId);
		// the unique ID of the old e-mail module, so both modules link one copy
		$this->assertSame('linked@example.com', $linkedEmail->uid);
		$this->assertSame((int) self::$book->findAclId(), (int) $linkedEmail->acl_id, 'The permissions of the contact');
		$this->assertSame('Order', $linkedEmail->subject);
		$this->assertStringContainsString('alice@example.com', $linkedEmail->from);
		$this->assertSame(self::SOURCE, file_get_contents(\GO::config()->file_storage_path . $linkedEmail->path));
		$this->assertTrue(Link::find()->where([
			'fromEntityTypeId' => LinkedEmail::entityType()->getId(), 'fromId' => $linkedEmailId,
			'toEntityTypeId' => Contact::entityType()->getId(), 'toId' => self::$contact->id,
		])->single() !== false, 'Linked to the contact');

		// the same message to the same contact links the copy that is there
		$this->serve();
		$this->actAs('reader');
		$this->assertSame([$this->emailId => [$linkedEmailId]], $this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]])['linked']);
		$this->assertReplayComplete();
		$this->assertCount(1, LinkedEmail::model()->findByAttribute('uid', 'linked@example.com')->fetchAll());
	}

	/**
	 * The links of a message, which the e-mail module shows under it: only the items the user may read
	 */
	public function testReaderSeesTheReadableLinksOfAMessage(): void
	{
		$this->actAs('reader');
		$this->assertSame([], (new LinkedEmailController())->links(['emailId' => $this->emailId])['list'], 'not linked yet');

		$this->serve();
		$this->actAs('reader');
		$this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]]);
		$this->assertReplayComplete();
		$this->serve();
		$this->actAs('admin');
		$this->link([['entity' => 'Contact', 'entityId' => self::$privateContact->id]]);
		$this->assertReplayComplete();

		$this->actAs('reader');
		$list = (new LinkedEmailController())->links(['emailId' => $this->emailId])['list'];
		$this->assertCount(1, $list, 'not the contact the reader may not read');
		$this->assertSame(['Contact', (string) self::$contact->id, self::$contact->name], [$list[0]['entity'], $list[0]['entityId'], $list[0]['name']]);
		$this->assertSame('isContact', $list[0]['filter'], 'a person, for the icon');
		$this->assertTrue(Link::find()->where(['id' => $list[0]['id']])->single() !== false, 'the ID of the link, to unlink it');

		$this->actAs('admin');
		$this->assertCount(2, (new LinkedEmailController())->links(['emailId' => $this->emailId])['list']);

		$this->actAs('stranger');
		$this->expectException(NotFound::class);
		(new LinkedEmailController())->links(['emailId' => $this->emailId]);
	}

	/**
	 * A linked e-mail as a blob, which the e-mail module shows with Email/parse
	 */
	public function testReaderGetsTheBlobOfALinkedEmail(): void
	{
		$this->serve();
		$this->actAs('reader');
		$linkedEmailId = $this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]])['linked'][$this->emailId][0];
		$this->assertReplayComplete();

		$result = (new LinkedEmailController())->blob(['ids' => [$linkedEmailId]]);
		$this->assertSame([], $result['notFound']);
		$blobId = $result['blobIds'][(string) $linkedEmailId];
		$this->assertSame(sha1(self::SOURCE), $blobId);

		$parsed = (new \go\modules\community\email\controller\Email())->parse(['blobIds' => [$blobId]])->getArrayCopy();
		$this->assertSame('Order', $parsed['parsed'][$blobId]['subject']);
		$this->assertSame(['linked@example.com'], $parsed['parsed'][$blobId]['messageId']);
	}

	/**
	 * Someone who may not read the item the e-mail is linked to gets no blob, nor does a path outside the file storage
	 */
	public function testOnlyReadableLinkedEmailsAsBlob(): void
	{
		$this->serve();
		$this->actAs('reader');
		$linkedEmailId = $this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]])['linked'][$this->emailId][0];
		$this->assertReplayComplete();

		$this->actAs('delegate');
		$this->assertSame([(string) $linkedEmailId], (new LinkedEmailController())->blob(['ids' => [$linkedEmailId]])['notFound']);

		$this->actAs('admin');
		$path = go()->getDbConnection()->selectSingleValue('path')->from('em_links')->where('id', '=', $linkedEmailId)->single();
		go()->getDbConnection()->update('em_links', ['path' => '../../../../etc/hostname'], ['id' => $linkedEmailId])->execute();
		try {
			$this->actAs('reader');
			$this->assertSame([(string) $linkedEmailId], (new LinkedEmailController())->blob(['ids' => [$linkedEmailId]])['notFound']);
		} finally {
			// tearDown() deletes the file of the path
			go()->getDbConnection()->update('em_links', ['path' => $path], ['id' => $linkedEmailId])->execute();
		}
	}

	/**
	 * Save a message as a file in the folder of the contact, as a user
	 */
	private function saveToFiles(string $role, Contact $contact, string $name = 'Order: 1/2.eml'): array
	{
		// the folder is made as the administrator, like the files of the contact are when they're opened
		$this->actAs('admin');
		// the contact as stored, as an earlier test deleted its folder
		$folderId = FilesService::system()->entityFolder(Contact::findById($contact->id))->id;
		$this->actAs($role);
		return (new LinkedEmailController())->saveToFiles(['emailId' => $this->emailId, 'folderId' => $folderId, 'name' => $name]);
	}

	private static function deleteFolder(Contact $contact): void
	{
		go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
		$folder = FilesService::system()->entityFolder(Contact::findById($contact->id), false);
		if ($folder) {
			FilesService::system()->deleteFolders([$folder->id]);
		}
		// the legacy folder model keeps the deleted folder by its path, which the next test would get for the contact
		\GO\Files\Model\Folder::model()->clearFolderCache();
	}

	public function testReaderSavesAMessageInFiles(): void
	{
		try {
			$this->serve();
			$fileId = $this->saveToFiles('reader', self::$contact)['fileId'];
			$this->assertReplayComplete();

			$files = FilesService::system();
			$this->assertSame(self::SOURCE, $files->contents($fileId));
			// a name can't have a slash or a colon
			$this->assertSame('Order 12.eml', $files->getFile($fileId)->name);
		} finally {
			self::deleteFolder(self::$contact);
		}
	}

	/**
	 * Saving in a folder the user may only read is refused before anything connects
	 */
	public function testOnlyInAFolderTheUserMayAddTo(): void
	{
		try {
			$this->expectException(Forbidden::class);
			$this->saveToFiles('delegate', self::$contact);
		} finally {
			self::deleteFolder(self::$contact);
		}
	}

	/**
	 * Someone who may add files to the folder, but has no access to the account, can't save the message
	 */
	public function testStrangerCanNotSaveTheMessage(): void
	{
		try {
			$this->expectException(NotFound::class);
			$this->saveToFiles('stranger', self::$contact);
		} finally {
			self::deleteFolder(self::$contact);
		}
	}

	/**
	 * Linking needs access to the module, which is paid
	 */
	public function testOnlyWithAccessToTheModule(): void
	{
		$this->actAs('writer');
		try {
			$this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]]);
			$this->fail('Linked without access to the module');
		} catch (\go\core\http\Exception $e) {
			$this->assertSame(403, $e->code);
		}
	}

	/**
	 * A message that can't be read stops the call before anything is linked
	 */
	public function testNothingIsLinkedWhenAMessageIsNotFound(): void
	{
		$this->serve();
		$this->actAs('reader');
		try {
			$this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]], [$this->emailId, '999999999']);
			$this->fail('Linked with a message that does not exist');
		} catch (NotFound) {
		}
		$this->assertReplayComplete();
		$this->actAs('admin');
		$this->assertFalse(LinkedEmail::model()->findSingleByAttribute('uid', 'linked@example.com'));
	}

	/**
	 * Someone without access to the account doesn't learn that the message exists, and nothing connects
	 */
	public function testStrangerCanNotLinkTheMessage(): void
	{
		$this->actAs('stranger');
		$this->expectException(NotFound::class);
		$this->link([['entity' => 'Contact', 'entityId' => self::$contact->id]]);
	}

	public static function items(): array
	{
		return [
			'a contact the reader can not read' => ['Contact', 'private'],
			'a class that is no entity type' => ['ArrayObject', 'contact'],
			'an unknown entity type' => ['NoSuchEntity', 'contact'],
		];
	}

	/**
	 * Linking to an item the user may not read is refused before anything connects
	 */
	#[DataProvider('items')]
	public function testOnlyReadableItems(string $entity, string $item): void
	{
		$this->actAs('reader');
		$this->expectException(Forbidden::class);
		$this->link([['entity' => $entity, 'entityId' => $item === 'private' ? self::$privateContact->id : self::$contact->id]]);
	}

	public static function invalidArguments(): array
	{
		return [
			'no e-mails' => [[], [['entity' => 'Contact', 'entityId' => '1']]],
			'too many e-mails' => [array_fill(0, LinkedEmailController::MAX_EMAILS + 1, '1'), [['entity' => 'Contact', 'entityId' => '1']]],
			'no items' => [['1'], []],
			'an item without an ID' => [['1'], [['entity' => 'Contact']]],
			'an e-mail ID that is no number' => [['x'], null],
		];
	}

	#[DataProvider('invalidArguments')]
	public function testInvalidArguments(array $emailIds, ?array $links): void
	{
		$this->actAs('reader');
		$this->expectException(InvalidArguments::class);
		$this->link($links ?? [['entity' => 'Contact', 'entityId' => self::$contact->id]], $emailIds);
	}
	/**
	 * Set the setting "autoLink" of the address book, and remember the old one for tearDown()
	 */
	private function setAutoLink(string $autoLink, array $bookIds = []): void
	{
		$settings = AddressBookSettings::get();
		$this->autoLinkSetting ??= [$settings->autoLink, $settings->getAutoLinkAddressBookIds()];
		$settings->autoLink = $autoLink;
		$settings->setAutoLinkAddressBookIds($bookIds);
		$this->assertTrue($settings->save());
	}

	/**
	 * A contact of the sender, alice@example.com, made by the administrator
	 */
	private function sender(AddressBook $book, bool $isOrganization = false): Contact
	{
		$this->actAs('admin');
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->isOrganization = $isOrganization;
		$contact->firstName = 'Alice';
		$contact->lastName = uniqid();
		if (!$isOrganization) {
			$contact->emailAddresses[] = (new EmailAddress($contact))->setValues(['email' => 'alice@example.com']);
		}
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		$this->contactIds[] = $contact->id;
		return $contact;
	}

	/**
	 * A reply to the message, with the link tags of the items it's linked to
	 */
	private function reply(array $items): string
	{
		$tags = array_map(fn(Contact $contact) => AutoLinkTags::create((int) $this->account->id, 'Contact', $contact->id), $items);
		return "Message-ID: <linked@example.com>\r\nSubject: Re: Order\r\nFrom: alice@example.com\r\n\r\nThanks\r\n" . implode("\r\n", $tags) . "\r\n";
	}

	private function autoLink(): array
	{
		return (new LinkedEmailController())->autoLink(['emailId' => $this->emailId])['linked'];
	}

	/**
	 * The items of the link tags that the reader may read, the contact of the sender and its organization are linked
	 */
	public function testAutoLinkToTheTagsAndTheSender(): void
	{
		$this->setAutoLink('on');
		$sender = $this->sender(self::$book);
		$organization = $this->sender(self::$book, true);
		Link::create($sender, $organization);

		$this->serve($this->reply([self::$contact, self::$privateContact]));
		$this->actAs('reader');
		$expected = [
			['entity' => 'Contact', 'entityId' => (string) self::$contact->id],
			['entity' => 'Contact', 'entityId' => (string) $sender->id],
			['entity' => 'Contact', 'entityId' => (string) $organization->id],
		];
		$this->assertSame($expected, $this->autoLink());
		$this->assertReplayComplete();

		// again, as when the message is opened again: nothing new
		$this->serve($this->reply([self::$contact, self::$privateContact]));
		$this->assertSame($expected, $this->autoLink());
		$this->assertReplayComplete();

		$this->actAs('admin');
		$linkedEmails = LinkedEmail::model()->findByAttribute('uid', 'linked@example.com')->fetchAll();
		$this->assertCount(1, $linkedEmails, 'One copy, as the items have the same permissions');
		$links = Link::find()->where(['fromEntityTypeId' => LinkedEmail::entityType()->getId(), 'fromId' => $linkedEmails[0]->id])->all();
		$this->assertEqualsCanonicalizing([self::$contact->id, $sender->id, $organization->id], array_map(fn(Link $link) => $link->toId, $links));
	}

	public static function autoLinkSettings(): array
	{
		return [
			'off' => ['off', [], false],
			'on' => ['on', [], true],
			'in the address book' => ['incl', ['book'], true],
			'in another address book' => ['incl', ['other'], false],
			'all but the address book' => ['excl', ['book'], false],
			'all but another address book' => ['excl', ['other'], true],
		];
	}

	/**
	 * The setting of the address book decides about the contacts of the sender, not about the link tags
	 */
	#[DataProvider('autoLinkSettings')]
	public function testTheSettingDecidesAboutTheSender(string $autoLink, array $books, bool $linked): void
	{
		$this->setAutoLink($autoLink, array_map(fn(string $book) => $book === 'book' ? self::$book->id : self::$privateBook->id, $books));
		$sender = $this->sender(self::$book);

		$this->serve($this->reply([self::$contact]));
		$this->actAs('reader');
		$items = array_column($this->autoLink(), 'entityId');
		$this->assertReplayComplete();
		$this->assertContains((string) self::$contact->id, $items, 'The tag is linked anyway');
		$this->assertSame($linked, in_array((string) $sender->id, $items));
	}

	/**
	 * A contact the reader may only read isn't changed by a link
	 */
	public function testOnlyContactsTheReaderMayChange(): void
	{
		$this->setAutoLink('on');
		$this->actAs('admin');
		$book = self::book([self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->bookIds[] = $book->id;
		$this->sender($book);

		$this->serve($this->reply([]));
		$this->actAs('reader');
		$this->assertSame([], $this->autoLink());
		$this->assertReplayComplete();
	}

	public static function ownMailboxes(): array
	{
		return [['sent'], ['drafts'], ['trash']];
	}

	/**
	 * Messages in Sent, Drafts and Trash aren't linked, and the mail server isn't asked for them
	 */
	#[DataProvider('ownMailboxes')]
	public function testNotInSentDraftsOrTrash(string $role): void
	{
		$this->setAutoLink('on');
		$this->sender(self::$book);
		go()->getDbConnection()->update('email_mailbox', ['role' => $role], ['id' => $this->mailboxId])->execute();

		$this->actAs('reader');
		$this->assertSame([], $this->autoLink());
	}

	public function testStrangerCanNotAutoLinkTheMessage(): void
	{
		$this->setAutoLink('on');
		$this->sender(self::$book);
		$this->actAs('stranger');
		$this->expectException(NotFound::class);
		$this->autoLink();
	}
}
