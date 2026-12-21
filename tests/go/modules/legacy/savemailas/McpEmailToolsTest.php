<?php

namespace go\modules\legacy\savemailas;

use go\core\event\Listeners;
use go\core\fs\Blob;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\model\Acl;
use go\core\orm\EntityType;
use go\core\util\DateTime;
use go\modules\business\ModuleRightsTrait;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\mcp\EmailToolProvider;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\tool\Tool;
use go\modules\community\mcp\tool\ToolError;
use GO\Savemailas\Mcp\Link;
use GO\Savemailas\Mcp\LinkedAttachment;
use GO\Savemailas\Mcp\LinkedGet;
use GO\Savemailas\Model\LinkedEmail;
use GO\Savemailas\SavemailasModule;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../community/email/fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../community/email/fixtures/ImapReplayTrait.php';
require_once __DIR__ . '/../../community/mcp/McpFixtureTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * The e-mail tools of the savemailas module for AI assistants: link messages to items, and read linked e-mails through
 * the items, without a picked e-mail account
 *
 * The tools are called directly, as savemailas needs a license that the tests don't have.
 */
class McpEmailToolsTest extends TestCase
{
	use AccountFixtureTrait {
		actAs as private actAsUser;
	}
	use ImapReplayTrait;
	use ModuleRightsTrait;
	use \go\modules\community\mcp\McpFixtureTrait;

	const MESSAGE_ID = 'mcplinked@example.com';

	const SOURCE = "From: Sender <sender@example.com>\r\n"
		. "To: Receiver <receiver@example.com>\r\n"
		. "Subject: Linked test\r\n"
		. "Date: Mon, 14 Dec 2026 10:00:00 +0100\r\n"
		. "Message-ID: <" . self::MESSAGE_ID . ">\r\n"
		. "MIME-Version: 1.0\r\n"
		. "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
		. "--b1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nHello from a linked e-mail\r\n"
		. "--b1\r\nContent-Type: text/plain; name=\"notes.txt\"\r\nContent-Disposition: attachment; filename=\"notes.txt\"\r\n\r\nAttached notes\r\n"
		. "--b1--\r\n";

	private string $emailId;

	private static AddressBook $book;

	private static Contact $contact;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(SavemailasModule::class)) {
			self::markTestSkipped('The savemailas module is not available');
		}
		self::setUpMcp();
		try {
			self::setUpUsers();
			self::installModuleTables(null, 'savemailas', go()->getEnvironment()->getInstallPath() . '/promodules/savemailas/install/install.sql');
			// the delegate may not read the contact
			foreach (['reader', 'delegate'] as $role) {
				self::grantModuleRights('legacy', 'savemailas', self::$users[$role], ['mayRead']);
			}
			self::$book = new AddressBook();
			self::$book->name = uniqid('mcplinked');
			self::$book->setAcl([self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			self::assertTrue(self::$book->save(), self::$book->getValidationErrorsAsString());
			self::$contact = new Contact();
			self::$contact->addressBookId = self::$book->id;
			self::$contact->firstName = 'Bob';
			self::$contact->lastName = uniqid();
			self::assertTrue(self::$contact->save(), self::$contact->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
		// SavemailasModule only listens with a license. Listeners added at runtime last until the listeners are loaded again.
		EmailToolProvider::on(EmailToolProvider::EVENT_TOOLS, SavemailasModule::class, 'onMcpEmailTools');
		EmailToolProvider::on(EmailToolProvider::EVENT_KEY_TOOLS, SavemailasModule::class, 'onMcpEmailKeyTools');
	}

	public static function tearDownAfterClass(): void
	{
		Listeners::get()->clear();
		go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
		if (isset(self::$book)) {
			AddressBook::delete(['id' => self::$book->id]);
		}
		foreach (['reader', 'delegate'] as $role) {
			if (isset(self::$users[$role]) && go()->getModule(null, 'savemailas')) {
				self::revokeModuleRights('legacy', 'savemailas', self::$users[$role]);
			}
		}
		self::tearDownUsers();
		// the module tables of savemailas too
		self::tearDownMcp();
	}

	/**
	 * Act as a user, also in the legacy code, see LinkedEmailLinkTest::actAs()
	 */
	private function actAs(string $role): void
	{
		$this->actAsUser($role);
		\GO::session()->setCurrentUser(go()->getAuthState()->getUserId());
		\GO::modelCache()->remove(LinkedEmail::class);
	}

	protected function setUp(): void
	{
		$this->setUpAccount();

		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox',
		])->execute();
		$mailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 5);
		$message->flags = [];
		$message->internaldate = new DateTime('2026-12-14 10:00:00');
		$message->size = strlen(self::SOURCE);
		$message->subject = 'Linked test';
		$message->from = new Address('sender@example.com');
		$message->messageId = self::MESSAGE_ID;
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '6', '1']);
		$this->emailId = (string) (new EmailIndex((int) $this->account->id, (int) $this->account->getAclId()))->addMessage($mailboxId, $message);
	}

	protected function tearDown(): void
	{
		$this->stopServer();
		$this->actAs('admin');
		foreach (LinkedEmail::model()->findByAttribute('uid', self::MESSAGE_ID) as $linkedEmail) {
			$file = new \GO\Base\Fs\File(\GO::config()->file_storage_path . $linkedEmail->path);
			$linkedEmail->delete(true);
			if ($file->exists()) {
				$file->delete();
			}
		}
		Blob::delete(['id' => sha1(self::SOURCE)]);
		$this->tearDownAccount();
	}

	/**
	 * A key of a user, not saved
	 *
	 * @param bool|null $mayWrite Whether the account is picked with write access, null when it isn't picked
	 * @param array<string, bool> $entityTypes Entity name => may write
	 */
	private function key(string $role, ?bool $mayWrite, array $entityTypes): McpKey
	{
		$key = new McpKey();
		$key->userId = (string) self::$users[$role]->id;
		$key->name = 'test';
		$entities = [];
		if (isset($mayWrite)) {
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) EmailAccount::entityType()->getId();
			$entity->entityId = (string) $this->account->id;
			$entity->mayWrite = $mayWrite;
			$entities[] = $entity;
		}
		foreach ($entityTypes as $name => $write) {
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) EntityType::findByName($name)->getId();
			$entity->mayWrite = $write;
			$entities[] = $entity;
		}
		$key->entities = $entities;
		$this->actAs($role);
		return $key;
	}

	/**
	 * @return string[] The names of the e-mail tools of a key
	 */
	private static function toolNames(McpKey $key): array
	{
		$provider = new EmailToolProvider();
		$items = $key->getItems(EmailAccount::entityType()->getId());
		$tools = array_merge($items ? $provider->getTools($key, $items) : [], $provider->getKeyTools($key));
		return array_map(fn(Tool $tool) => $tool->getName(), $tools);
	}

	/**
	 * @return array|string The result, or the error
	 */
	private static function call(Tool $tool, array $arguments): array|string
	{
		try {
			return $tool->call($arguments);
		} catch (ToolError $e) {
			return $e->getMessage();
		}
	}

	/**
	 * The serve the source of the message once, for linking it
	 */
	private function serveSource(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX', 1),
			$this->command('UID FETCH 5 (BODYSTRUCTURE)', "* 1 FETCH (UID 5 BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 6 1 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 5 BODY.PEEK[]', "* 1 FETCH (UID 5 BODY[] {" . strlen(self::SOURCE) . "}\r\n" . self::SOURCE . ")\r\n"),
		), 'IMAP4rev1');
	}

	/**
	 * Link the message to the contact as the reader, with the tool
	 */
	private function linkToContact(): string
	{
		$this->serveSource();
		$result = self::call(new Link($this->key('reader', false, ['Link' => true, 'Contact' => false])), [
			'emailIds' => [$this->emailId], 'toEntity' => 'Contact', 'toId' => (string) self::$contact->id
		]);
		$this->assertIsArray($result, (string) (is_string($result) ? $result : ''));
		$this->assertReplayComplete();
		return $result['linked'][0]['linkedEmailId'];
	}

	public function testTools(): void
	{
		$this->assertNotContains('email_link', self::toolNames($this->key('reader', false, ['Link' => false])), 'linking needs write access to links');
		$this->assertNotContains('email_linked_get', self::toolNames($this->key('reader', null, ['Contact' => false])), 'reading needs links');

		$names = self::toolNames($this->key('reader', false, ['Link' => true]));
		$this->assertContains('email_link', $names, 'a read-only account will do');

		$names = self::toolNames($this->key('reader', null, ['Link' => false]));
		$this->assertContains('email_linked_get', $names, 'no e-mail account is needed');
		$this->assertContains('email_linked_attachment', $names);
		$this->assertNotContains('email_link', $names);
	}

	public function testLinkChecks(): void
	{
		$tool = new Link($this->key('reader', false, ['Link' => true]));
		$this->assertStringContainsString('isn\'t allowed for this key', self::call($tool, ['emailIds' => [$this->emailId], 'toEntity' => 'Contact', 'toId' => (string) self::$contact->id]));
		$this->assertStringContainsString('"toEntity" must be', self::call($tool, ['emailIds' => [$this->emailId], 'toEntity' => 'Contact', 'toId' => '1 OR 1']));

		// the delegate may not read the contact
		$tool = new Link($this->key('delegate', false, ['Link' => true, 'Contact' => false]));
		$this->assertStringContainsString('may not link', self::call($tool, ['emailIds' => [$this->emailId], 'toEntity' => 'Contact', 'toId' => (string) self::$contact->id]));

		// the account must be picked
		$tool = new Link($this->key('reader', null, ['Link' => true, 'Contact' => false]));
		$this->assertStringContainsString('wasn\'t found in the e-mail accounts of this key', self::call($tool, ['emailIds' => [$this->emailId], 'toEntity' => 'Contact', 'toId' => (string) self::$contact->id]));
	}

	public function testLinkedEmailIsReadThroughTheItem(): void
	{
		$linkedEmailId = $this->linkToContact();

		// without a picked account
		$key = $this->key('reader', null, ['Link' => false, 'Contact' => false]);
		$result = self::call(new LinkedGet($key), ['linkedEmailId' => $linkedEmailId]);
		$this->assertIsArray($result, is_string($result) ? $result : '');
		$this->assertSame('Linked test', $result['subject']);
		$this->assertSame('Sender <sender@example.com>', $result['from']);
		$this->assertSame('Hello from a linked e-mail', $result['text']);
		$this->assertSame(self::MESSAGE_ID, $result['messageId']);
		$this->assertSame('notes.txt', $result['attachments'][0]['name']);
		$this->assertSame([['entity' => 'Contact', 'id' => (string) self::$contact->id]], $result['linkedTo']);

		$attachment = self::call(new LinkedAttachment($key), ['linkedEmailId' => $linkedEmailId, 'partId' => $result['attachments'][0]['partId']]);
		$this->assertIsArray($attachment, is_string($attachment) ? $attachment : '');
		$this->assertSame('notes.txt', $attachment['name']);
		$blob = Blob::findById($attachment['blobId']);
		$this->assertSame('Attached notes', trim($blob->getFile()->getContents()));

		$this->assertStringContainsString('"partId" must be', self::call(new LinkedAttachment($key), ['linkedEmailId' => $linkedEmailId, 'partId' => '../1']));
		$this->assertStringContainsString('has no attachment 7', self::call(new LinkedAttachment($key), ['linkedEmailId' => $linkedEmailId, 'partId' => '7']));
		$this->assertStringContainsString('"linkedEmailId" must be', self::call(new LinkedGet($key), ['linkedEmailId' => '1 OR 1=1']));
	}

	public function testLinkedEmailTheUserMayNotReadIsRefused(): void
	{
		$linkedEmailId = $this->linkToContact();

		$key = $this->key('delegate', null, ['Link' => false, 'Contact' => false]);
		$this->assertStringContainsString('you may not read it', self::call(new LinkedGet($key), ['linkedEmailId' => $linkedEmailId]));
		$this->assertStringContainsString('you may not read it', self::call(new LinkedAttachment($key), ['linkedEmailId' => $linkedEmailId, 'partId' => '2']));
	}

	/**
	 * The user may read it, but the key may only read e-mail of items of its entity types
	 */
	public function testLinkedEmailOfEntityNotPickedForTheKeyIsRefused(): void
	{
		$linkedEmailId = $this->linkToContact();

		$key = $this->key('reader', true, ['Link' => false]);
		$this->assertStringContainsString('isn\'t linked to an item', self::call(new LinkedGet($key), ['linkedEmailId' => $linkedEmailId]));
		$this->assertStringContainsString('isn\'t linked to an item', self::call(new LinkedAttachment($key), ['linkedEmailId' => $linkedEmailId, 'partId' => '2']));
	}
}
