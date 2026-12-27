<?php

namespace go\modules\legacy\email;

use go\core\event\Listeners;
use go\core\mail\Message;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use GO\Email\EmailModule;
use GO\Email\Mcp\Draft;
use GO\Email\Mcp\LinkedAttachment;
use GO\Email\Mcp\LinkedGet;
use GO\Email\Mcp\Link;
use GO\Email\Mcp\Query;
use GO\Email\Model\Account;
use GO\Email\Util\AutoLinkTags;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\Server;
use go\modules\community\mcp\tool\ToolError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/SharedAccountTrait.php';
require_once __DIR__ . '/../../../community/mcp/McpFixtureTrait.php';
require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The e-mail tools of the MCP server only use e-mail accounts that are picked for the key and that the user may use
 *
 * The shared account points to a closed port, so a call that gets past its checks fails on the IMAP connection.
 */
class EmailToolsTest extends TestCase
{
	use SharedAccountTrait;
	use \go\modules\community\mcp\McpFixtureTrait;
	use \go\modules\business\ModuleTablesTrait;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Server::class)) {
			self::markTestSkipped('The MCP module is required');
		}
		self::setUpMcp();

		// The savemailas module needs a license, so only its tables are created, for the linked e-mails. It clears the
		// listeners, so it goes before the listener below.
		if (class_exists(\GO\Savemailas\SavemailasModule::class)) {
			try {
				self::installModuleTables(null, 'savemailas', \GO::config()->root_path . 'promodules/savemailas/install/install.sql');
			} catch (\Throwable $e) {
				self::tearDownMcp();
				throw $e;
			}
		}

		// EmailModule only adds the e-mail tools with a license, which the tests don't have. Listeners added at runtime
		// last until the listeners are loaded again.
		Server::on(Server::EVENT_TOOL_PROVIDERS, EmailModule::class, 'onMcpToolProviders');
	}

	public static function tearDownAfterClass(): void
	{
		Listeners::get()->clear();
		self::uninstallModuleTables();
		if (class_exists(Server::class)) {
			self::tearDownMcp();
		}
	}

	protected function setUp(): void
	{
		$this->setUpSharedAccount(Acl::LEVEL_READ);
		$this->actAs($this->other->id);
	}

	protected function tearDown(): void
	{
		if (isset($this->authState)) {
			$this->tearDownSharedAccount();
		}
	}

	/**
	 * A key of the other user, not saved
	 *
	 * @param array $items [accountId, mayWrite] of the picked accounts
	 * @param array<string, bool> $entityTypes Entity name => may write, of picked entity types like "Link"
	 */
	private function key(array $items, array $entityTypes = []): McpKey
	{
		$key = new McpKey();
		$key->userId = (string) $this->other->id;
		$key->name = 'test';
		$entities = [];
		foreach ($items as [$accountId, $mayWrite]) {
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) Account::entityType()->getId();
			$entity->entityId = (string) $accountId;
			$entity->mayWrite = $mayWrite;
			$entities[] = $entity;
		}
		foreach ($entityTypes as $name => $mayWrite) {
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) EntityType::findByName($name)->getId();
			$entity->mayWrite = $mayWrite;
			$entities[] = $entity;
		}
		$key->entities = $entities;
		return $key;
	}

	private function toolNames(McpKey $key): array
	{
		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], []);
		return array_column($response['body']['result']['tools'], 'name');
	}

	private function call(McpKey $key, string $tool, array $arguments): array
	{
		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], []);
		return $response['body']['result'];
	}

	public function testToolsOnlyForPickedAccounts(): void
	{
		$names = $this->toolNames($this->key([]));
		$this->assertNotContains('email_query', $names);

		$names = $this->toolNames($this->key([[$this->account->id, false]]));
		$this->assertContains('email_mailboxes', $names);
		$this->assertContains('email_query', $names);
		$this->assertContains('email_get', $names);
		$this->assertContains('email_attachment', $names, 'reading attachments only needs read access');
		$this->assertNotContains('email_draft', $names, 'drafts need write access');
		$this->assertNotContains('email_templates', $names);
		$this->assertNotContains('email_flag', $names, 'flagging needs write access');
		$this->assertNotContains('email_label', $names, 'labelling needs write access');
		$this->assertNotContains('email_move', $names, 'moving needs write access');

		$names = $this->toolNames($this->key([[$this->account->id, true]]));
		$this->assertContains('email_draft', $names);
		$this->assertContains('email_templates', $names, 'templates are only for drafts');
		$this->assertContains('email_flag', $names);
		$this->assertContains('email_label', $names);
		$this->assertContains('email_move', $names);
		$this->assertContains('create_blob', $names, 'for attachments of drafts');
		$this->assertNotContains('jmap_write', $names, 'an e-mail account gives no write access to JMAP entities');
	}

	public function testAccountIsNoJmapEntity(): void
	{
		$key = $this->key([[$this->account->id, true]]);
		$this->assertNull($key->findEntity('Account'));
		$this->assertNotContains((string) Account::entityType()->getId(), array_map(fn($e) => (string) $e->entityTypeId, $key->getAllEntities()));
	}

	/**
	 * E-mail accounts hold passwords, so they can't be picked as a whole entity type, also not by a key that picked it
	 * before
	 */
	public function testAccountsCanNotBePickedAsEntityType(): void
	{
		$this->assertFalse(McpKey::isPickable(Account::entityType()));

		$key = $this->key([]);
		$entity = new McpKeyEntity($key);
		$entity->entityTypeId = (string) Account::entityType()->getId();
		$entity->mayWrite = true;
		$key->entities = [$entity];
		$this->assertNull($key->findEntity('Account'));
		$this->assertSame([], array_filter($key->getAllEntities(), fn($e) => (string) $e->entityTypeId === (string) Account::entityType()->getId()));
		$this->assertFalse($key->save(), 'a new key with the entity type');
	}

	public function testAccountThatIsNotPickedIsRefused(): void
	{
		$result = $this->call($this->key([[$this->account->id + 1000, false]]), 'email_query', ['accountId' => (string) $this->account->id]);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString("isn't allowed for this key", $result['structuredContent']['error']);
	}

	public function testAttachmentOfAccountThatIsNotPickedIsRefused(): void
	{
		$result = $this->call($this->key([[$this->account->id + 1000, false]]), 'email_attachment', [
			'accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uid' => 1, 'number' => '2'
		]);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString("isn't allowed for this key", $result['structuredContent']['error']);
	}

	public function testAttachmentNumberIsValidated(): void
	{
		$key = $this->key([[$this->account->id, false]]);
		foreach (['', '2/../1', '2 BODY[]', '1.', 2] as $number) {
			$result = $this->call($key, 'email_attachment', [
				'accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uid' => 1, 'number' => $number
			]);
			$this->assertTrue($result['isError'], var_export($number, true));
			$this->assertStringContainsString('"number" must be', $result['structuredContent']['error']);
		}
	}

	public function testDraftNeedsCreatePermission(): void
	{
		// Picked with write access, but the user may only read the account
		$result = $this->call($this->key([[$this->account->id, true]]), 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi']);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString("don't have access", $result['structuredContent']['error']);
	}

	public function testDraftNeedsWriteAccessOnTheKey(): void
	{
		$key = $this->key([[$this->account->id, false]]);
		$key->entities[] = (function () use ($key) {
			// Another account with write access, so email_draft is listed
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) Account::entityType()->getId();
			$entity->entityId = (string) ($this->account->id + 1000);
			$entity->mayWrite = true;
			return $entity;
		})();
		$result = $this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi']);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString('may only read', $result['structuredContent']['error']);
	}

	/**
	 * Give the other user create permission on the account, so email_draft gets past its permission checks
	 */
	private function mayCreate(): void
	{
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$acl = Acl::findById($this->account->acl_id);
		$acl->addGroup($this->other->getPersonalGroup()->id, Acl::LEVEL_CREATE);
		$this->assertTrue($acl->save());
		$this->actAs($this->other->id);
	}

	public function testDraftOnlySendsFromAliasesOfTheAccount(): void
	{
		$this->mayCreate();

		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$otherAccount = new Account();
		$otherAccount->user_id = $this->owner->id;
		$otherAccount->host = '127.0.0.1';
		$otherAccount->port = 1;
		$otherAccount->imap_encryption = '';
		$otherAccount->smtp_encryption = '';
		$otherAccount->username = 'other';
		$otherAccount->password = 'secret';
		$otherAccount->smtp_host = '127.0.0.1';
		$otherAccount->smtp_port = 1;
		$otherAccount->checkImapConnectionOnSave = false;
		$this->assertTrue($otherAccount->save(true), var_export($otherAccount->getValidationErrors(), true));
		try {
			$foreignAlias = $otherAccount->addAlias('ceo@example.com', 'CEO');
			$this->actAs($this->other->id);

			$key = $this->key([[$this->account->id, true]]);
			foreach ([(string) $foreignAlias->id, '999999999', 'x', ['1']] as $aliasId) {
				$result = $this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'aliasId' => $aliasId, 'text' => 'Hi']);
				$this->assertTrue($result['isError'], var_export($aliasId, true));
				$this->assertStringContainsString('"aliasId" must be', $result['structuredContent']['error']);
			}
		} finally {
			$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
			$otherAccount->delete(true);
			$this->actAs($this->other->id);
		}
	}

	public function testDraftAttachmentOfBlobOfOtherUser(): void
	{
		$this->mayCreate();
		$key = $this->key([[$this->account->id, true]]);

		// Created by the administrator, without a reference the user of the key may read
		$this->actAs(User::ID_SUPER_ADMIN);
		$blob = \go\core\fs\Blob::fromString(uniqid('secret', true));
		$blob->name = 'secret.txt';
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());
		$this->actAs($this->other->id);

		try {
			$result = $this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi', 'attachments' => [$blob->id]]);
			$this->assertTrue($result['isError']);
			$this->assertStringContainsString('Unknown blobId', $result['structuredContent']['error']);
		} finally {
			\go\core\fs\Blob::delete(['id' => $blob->id]);
		}
	}

	public function testDraftNeedsTextOrHtml(): void
	{
		$this->mayCreate();
		$key = $this->key([[$this->account->id, true]]);
		$result = $this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'subject' => 'Hi']);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString('Give the message as "text" or "html"', $result['structuredContent']['error']);

		$result = $this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi', 'signature' => 'yes']);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString('"signature" must be', $result['structuredContent']['error']);
	}

	public function testDraftTextGetsSignature(): void
	{
		$message = new Message();
		Draft::setBody($message, "Hello\n\n", null, "John <john@example.com>\n");
		$this->assertSame('text/plain', $message->getContentType());
		$this->assertSame("Hello\n\nJohn <john@example.com>\n", $message->getBody());

		$message = new Message();
		Draft::setBody($message, 'Hello', null, '');
		$this->assertSame('Hello', $message->getBody());
	}

	public function testDraftHtmlIsSanitizedAndGetsEscapedSignature(): void
	{
		$message = new Message();
		Draft::setBody($message, null, '<p style="color:red" onclick="steal()">Hello</p><script>alert(1)</script><img src="x" onerror="alert(2)">', "John <b>Doe</b>\nhttps://example.com");
		$html = $message->getBody();
		$this->assertSame('text/html', $message->getContentType());
		$this->assertStringContainsString('<p style="color:red">Hello</p>', $html);
		$this->assertStringNotContainsString('<script', $html);
		$this->assertStringNotContainsString('onclick', $html);
		$this->assertStringNotContainsString('onerror', $html);
		$this->assertStringContainsString('<div id="EmailSignature">John &lt;b&gt;Doe&lt;/b&gt;<br />', $html, 'the signature is plain text');
		$this->assertStringContainsString('href="https://example.com"', $html);

		$this->assertStringContainsString('Hello', $message->getAlternateBody());
		$this->assertStringContainsString('John <b>Doe</b>', $message->getAlternateBody());
		$this->assertStringNotContainsString('<p', $message->getAlternateBody());
	}

	public function testDraftHtmlWithOwnTextVersion(): void
	{
		$message = new Message();
		Draft::setBody($message, 'Hello', '<p>Hello</p>', 'John');
		$this->assertSame("Hello\n\nJohn\n", $message->getAlternateBody());
		$this->assertStringContainsString('<div id="EmailSignature">John</div>', $message->getBody());
	}

	/**
	 * An e-mail template with the message in the middle, tags and an inline image
	 *
	 * @param bool $shared Whether the other user may read it
	 */
	private function createTemplate(bool $shared): \GO\Base\Model\Template
	{
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$template = new \GO\Base\Model\Template();
		$template->name = 'MCP test template';
		$template->type = \GO\Base\Model\Template::TYPE_EMAIL;
		$template->content = implode("\r\n", [
			'Subject: Template subject',
			'MIME-Version: 1.0',
			'Content-Type: multipart/related; boundary="b1"',
			'',
			'--b1',
			'Content-Type: text/html; charset=UTF-8',
			'',
			'<p>{salutation},</p>{body}<p>Regards {user:email}</p><img src="cid:logo123" alt="logo">',
			'--b1',
			'Content-Type: image/png; name="logo.png"',
			'Content-Transfer-Encoding: base64',
			'Content-ID: <logo123>',
			'Content-Disposition: inline; filename="logo.png"',
			'',
			base64_encode('not really a png'),
			'--b1--',
			''
		]);
		$this->assertTrue($template->save(), var_export($template->getValidationErrors(), true));
		if ($shared) {
			$acl = Acl::findById($template->acl_id);
			$acl->addGroup($this->other->getPersonalGroup()->id, Acl::LEVEL_READ);
			$this->assertTrue($acl->save());
		}
		$this->actAs($this->other->id);
		return $template;
	}

	private function deleteTemplate(\GO\Base\Model\Template $template): void
	{
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$template->delete(true);
		$this->actAs($this->other->id);
	}

	/**
	 * Tags in the text of the model stay as they are: only the tags of the template are filled in
	 */
	public function testTemplateIsFilledAndKeepsTagsOfTheModel(): void
	{
		$template = $this->createTemplate(true);
		try {
			$template = \GO\Base\Model\Template::model()->findByPk($template->id);
			// The static model that fills the tags keeps the salutation in the language of the test that used it first
			\GO\Base\Model\Template::model()->addDefaultTag('salutation', 'Dear sir/madam');
			$message = new Message();
			[$html, $subject] = Draft::loadTemplate($message, $template, $this->account->getDefaultAlias(), null);
			Draft::setBody($message, null, '<p>About {user:email} and {contact:first_name}</p>', 'John', $html);

			$this->assertSame('Template subject', $subject);
			$this->assertSame('text/html', $message->getContentType());
			$body = $message->getBody();
			$this->assertStringContainsString('<p>About {user:email} and {contact:first_name}</p>', $body);
			$this->assertStringContainsString('Regards ' . $this->other->email, $body, 'tags of the template are filled for the user');
			$this->assertStringContainsString('Dear sir/madam', $body);
			$this->assertStringContainsString('<div id="EmailSignature">John</div>', $body);
			$this->assertStringNotContainsString(Draft::bodyPlaceholder(), $body);
			$this->assertLessThan(strpos($body, 'Regards'), strpos($body, 'About'), 'the message is where {body} is');

			$this->assertStringContainsString('src="cid:logo123"', $body);
			$attachments = $message->getAttachments();
			$this->assertCount(1, $attachments);
			$this->assertSame('logo123', $attachments[0]->getId());
			$this->assertTrue($attachments[0]->getInline());
			$this->assertSame('not really a png', $attachments[0]->getString());

			$this->assertStringContainsString('About {user:email}', $message->getAlternateBody());
		} finally {
			$this->deleteTemplate($template);
		}
	}

	public function testDraftRefusesTemplateTheUserCannotRead(): void
	{
		$this->mayCreate();
		$template = $this->createTemplate(false);
		try {
			$key = $this->key([[$this->account->id, true]]);
			foreach ([(string) $template->id, 'x'] as $templateId) {
				$result = $this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'templateId' => $templateId, 'text' => 'Hi']);
				$this->assertTrue($result['isError'], $templateId);
				$this->assertStringContainsString('template', $result['structuredContent']['error']);
			}

			$result = $this->call($key, 'email_templates', ['templateId' => (string) $template->id]);
			$this->assertTrue($result['isError']);

			$result = $this->call($key, 'email_templates', []);
			$this->assertNotContains((string) $template->id, array_column($result['structuredContent']['templates'], 'templateId'));
		} finally {
			$this->deleteTemplate($template);
		}
	}

	public function testTemplatesAreListed(): void
	{
		$this->mayCreate();
		$template = $this->createTemplate(true);
		try {
			$key = $this->key([[$this->account->id, true]]);
			$result = $this->call($key, 'email_templates', []);
			$this->assertContains((string) $template->id, array_column($result['structuredContent']['templates'], 'templateId'));
			$this->assertSame([['accountId' => (string) $this->account->id, 'email' => $this->owner->email, 'templateId' => '0']], $result['structuredContent']['defaults']);

			$result = $this->call($key, 'email_templates', ['templateId' => (string) $template->id]);
			$this->assertFalse($result['isError'] ?? false, var_export($result, true));
			$text = $result['structuredContent']['templates'][0]['text'];
			$this->assertStringContainsString('{body}', $text, 'the model sees where its message goes');
			$this->assertStringContainsString('{salutation}', $text);
			$this->assertSame('Template subject', $result['structuredContent']['templates'][0]['subject']);
		} finally {
			$this->deleteTemplate($template);
		}
	}

	public function testAccountTheUserLostAccessToIsRefused(): void
	{
		$key = $this->key([[$this->account->id, false]]);

		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$acl = Acl::findById($this->account->acl_id);
		$acl->removeGroup($this->other->getPersonalGroup()->id);
		$this->assertTrue($acl->save());
		$this->actAs($this->other->id);

		$result = $this->call($key, 'email_query', ['accountId' => (string) $this->account->id]);
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString("don't have access", $result['structuredContent']['error']);
	}

	public function testPickingIsValidated(): void
	{
		$key = $this->key([[$this->account->id, true]]);
		$this->assertFalse($key->save(), 'write access needs create permission on the account');

		$key = $this->key([[$this->account->id, false]]);
		$this->assertTrue($key->save(), var_export($key->getValidationErrors(), true));
		try {
			// Write access added later is checked too
			$key = McpKey::findById($key->id);
			$key->setValues(['entities' => [['entityTypeId' => (string) Account::entityType()->getId(), 'entityId' => (string) $this->account->id, 'mayWrite' => true]]]);
			$this->assertFalse($key->save(), 'write access needs create permission on the account');

			$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
			$acl = Acl::findById($this->account->acl_id);
			$acl->removeGroup($this->other->getPersonalGroup()->id);
			$this->assertTrue($acl->save());
			$this->actAs($this->other->id);

			// Access that was revoked later doesn't block saving the key: the tools refuse the account
			$key = McpKey::findById($key->id);
			$key->name = 'renamed';
			$this->assertTrue($key->save(), var_export($key->getValidationErrors(), true));

			// Also when the dialog or an OAuth consent sends the same items again
			$row = ['entityTypeId' => (string) Account::entityType()->getId(), 'entityId' => (string) $this->account->id, 'mayWrite' => false];
			$key = McpKey::findById($key->id);
			$key->setValues(['entities' => [$row]]);
			$this->assertTrue($key->save(), var_export($key->getValidationErrors(), true));

			$other = $this->key([[$this->account->id + 1000, false]]);
			$this->assertFalse($other->save(), 'an account that doesn\'t exist');
		} finally {
			McpKey::delete(['id' => $key->id]);
		}
	}

	public function testPickerListsReadableAccounts(): void
	{
		$accounts = (new \GO\Email\Mcp\EmailToolProvider())->getPickableItems();
		$this->assertSame([(string) $this->account->id], array_column($accounts, 'entityId'));
		$this->assertSame($this->owner->email, $accounts[0]['name']);

		$outsider = $this->createUser('emoutsider');
		try {
			$this->actAs($outsider->id);
			$this->assertSame([], (new \GO\Email\Mcp\EmailToolProvider())->getPickableItems(), 'a user without access to the account');
		} finally {
			$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
			\go\core\model\User::delete(['id' => $outsider->id]);
		}
	}

	/**
	 * A key with read access on the account and write access on another one, so the tools that change mail are listed
	 */
	private function readOnlyKey(): McpKey
	{
		$key = $this->key([[$this->account->id, false], [$this->account->id + 1000, true]]);
		$this->assertContains('email_move', $this->toolNames($key));
		return $key;
	}

	/**
	 * Arguments of the tools that change mail
	 */
	private function changes(): array
	{
		$message = ['accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uids' => [1, 2]];
		return [
			'email_flag' => $message + ['flagged' => true],
			'email_label' => $message + ['label' => 'Label 1', 'add' => true],
			'email_move' => $message + ['toMailbox' => 'Archive']
		];
	}

	/**
	 * Give the other user a permission level on the account
	 */
	private function setLevel(int $level): void
	{
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$acl = Acl::findById($this->account->acl_id);
		$acl->addGroup($this->other->getPersonalGroup()->id, $level);
		$this->assertTrue($acl->save());
		$this->actAs($this->other->id);
	}

	public function testChangingMailNeedsWriteAccessOnTheKey(): void
	{
		$this->setLevel(Acl::LEVEL_MANAGE);
		$key = $this->readOnlyKey();
		foreach ($this->changes() as $tool => $arguments) {
			$result = $this->call($key, $tool, $arguments);
			$this->assertTrue($result['isError'], $tool);
			$this->assertStringContainsString('may only read', $result['structuredContent']['error'], $tool);
		}
	}

	public function testChangingMailNeedsPermissionOnTheAccount(): void
	{
		// The user may only read the account
		$key = $this->key([[$this->account->id, true]]);
		foreach ($this->changes() as $tool => $arguments) {
			$result = $this->call($key, $tool, $arguments);
			$this->assertTrue($result['isError'], $tool);
			$this->assertStringContainsString("don't have access", $result['structuredContent']['error'], $tool);
		}
	}

	/**
	 * Flagging and labelling need "Delegated", like in the web client. Moving needs "Use account".
	 */
	public function testMoveNeedsCreatePermission(): void
	{
		$this->setLevel(Account::ACL_DELEGATED_PERMISSION);
		$key = $this->key([[$this->account->id, true]]);
		$changes = $this->changes();

		$result = $this->call($key, 'email_move', $changes['email_move']);
		$this->assertStringContainsString("don't have access", $result['structuredContent']['error']);

		// Gets past the checks and fails on the closed IMAP port
		$result = $this->call($key, 'email_flag', $changes['email_flag']);
		$this->assertStringContainsString('Could not flag', $result['structuredContent']['error']);
		$result = $this->call($key, 'email_label', $changes['email_label']);
		$this->assertStringContainsString('Could not label', $result['structuredContent']['error']);
	}

	/**
	 * Only labels of the account are set, so the model can't set another IMAP flag like \Deleted
	 */
	public function testOnlyLabelsOfTheAccountAreSet(): void
	{
		$this->setLevel(Acl::LEVEL_CREATE);
		$key = $this->key([[$this->account->id, true]]);
		$this->assertNotEmpty(\GO\Email\Model\Label::model()->getAccountLabels($this->account->id), 'a new account gets default labels');

		$message = ['accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uids' => [1], 'add' => true];
		foreach (['\\Deleted', 'Deleted', '$label1 \\Deleted', 'unknown', ''] as $label) {
			$result = $this->call($key, 'email_label', $message + ['label' => $label]);
			$this->assertTrue($result['isError'], $label);
			$this->assertStringContainsString('"label" must be', $result['structuredContent']['error'], $label);
		}

		$result = $this->call($key, 'email_query', ['accountId' => (string) $this->account->id, 'label' => '\\Deleted']);
		$this->assertStringContainsString('"label" must be', $result['structuredContent']['error'], 'search');

		// By name or keyword, in any case. Fails on the closed IMAP port.
		foreach (['label 1', '$LABEL1'] as $label) {
			$result = $this->call($key, 'email_label', $message + ['label' => $label]);
			$this->assertStringContainsString('Could not label', $result['structuredContent']['error'], $label);
		}
	}

	public function testUidsAreValidated(): void
	{
		$this->setLevel(Acl::LEVEL_CREATE);
		$key = $this->key([[$this->account->id, true]]);
		foreach ([[], ['1 2'], ['1:*'], [-1], range(1, Query::MAX_LIMIT * 3), '1'] as $uids) {
			$result = $this->call($key, 'email_flag', ['accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uids' => $uids, 'flagged' => true]);
			$this->assertTrue($result['isError'], var_export($uids, true));
			$this->assertStringContainsString('"uids" must be', $result['structuredContent']['error'], var_export($uids, true));
		}
	}

	public function testMoveNeedsAnotherFolder(): void
	{
		$this->setLevel(Acl::LEVEL_CREATE);
		$key = $this->key([[$this->account->id, true]]);
		$arguments = ['accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uids' => [1]];
		foreach (['INBOX', '', "Archive\r\nA1 DELETE INBOX"] as $toMailbox) {
			$result = $this->call($key, 'email_move', $arguments + ['toMailbox' => $toMailbox]);
			$this->assertTrue($result['isError'], $toMailbox);
			$this->assertStringContainsString('"toMailbox" must be', $result['structuredContent']['error'], $toMailbox);
		}
	}

	public function testSearchIsEscaped(): void
	{
		$this->assertSame('SUBJECT "say \\"hi\\" \\\\ bye" SINCE 1-Nov-2026 UNSEEN', Query::buildSearch(['subject' => 'say "hi" \\ bye', 'after' => '2026-11-01', 'unreadOnly' => true]));
		$this->assertSame('ALL', Query::buildSearch([]));
		$this->assertSame('KEYWORD $label1 FLAGGED', Query::buildSearch(['label' => '\\Deleted', 'flagged' => true], '$label1'), 'the label argument itself is never used');
		$this->assertSame('UNFLAGGED', Query::buildSearch(['flagged' => false]));

		$this->expectException(ToolError::class);
		Query::buildSearch(['subject' => "x\r\nA1 DELETE INBOX"]);
	}

	/**
	 * A contact in a new address book, which the other user may read or not
	 *
	 * @return array{AddressBook, Contact}
	 */
	private function createContact(bool $readable): array
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$book = new AddressBook();
		$book->name = uniqid('emlink');
		$book->setAcl($readable ? [$this->other->getPersonalGroup()->id => Acl::LEVEL_READ] : []);
		$this->assertTrue($book->save());
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->firstName = 'Linked';
		$this->assertTrue($contact->save());
		$this->actAs($this->other->id);
		return [$book, $contact];
	}

	private function deleteAddressBook(AddressBook $book): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		AddressBook::delete(['id' => $book->id]);
		$this->actAs($this->other->id);
	}

	/**
	 * Call email_link directly. The tool list only has it with the savemailas module, which needs a license.
	 */
	private function link(McpKey $key, array $arguments): string
	{
		try {
			(new Link($key))->call($arguments + ['accountId' => (string) $this->account->id, 'mailbox' => 'INBOX', 'uids' => [1], 'toEntity' => 'Contact', 'toId' => '1']);
		} catch (ToolError $e) {
			return $e->getMessage();
		}
		$this->fail('email_link succeeded');
	}

	public function testLinkNeedsWriteAccessToLinksOnTheKey(): void
	{
		$account = [[$this->account->id, false]];

		$this->assertFalse(Link::keyMayLink($this->key($account)));
		$this->assertFalse(Link::keyMayLink($this->key($account, ['Link' => false])), 'reading links isn\'t enough');
		$this->assertTrue(Link::keyMayLink($this->key($account, ['Link' => true])), 'linking doesn\'t change the mailbox, so a read-only account will do');
	}

	public function testLinkNeedsTheSavemailasModule(): void
	{
		if (class_exists(\GO\Savemailas\SavemailasModule::class) && \GO::modules()->savemailas) {
			$this->assertContains('email_link', $this->toolNames($this->key([[$this->account->id, false]], ['Link' => true])));
		} else {
			$this->assertNotContains('email_link', $this->toolNames($this->key([[$this->account->id, false]], ['Link' => true])));
		}
	}

	public function testLinkRefusesEntityNotPickedForTheKey(): void
	{
		[$book, $contact] = $this->createContact(true);
		try {
			$key = $this->key([[$this->account->id, false]], ['Link' => true]);
			$this->assertStringContainsString('isn\'t allowed for this key', $this->link($key, ['toId' => (string) $contact->id]));
		} finally {
			$this->deleteAddressBook($book);
		}
	}

	public function testLinkRefusesItemTheUserMayNotRead(): void
	{
		[$book, $contact] = $this->createContact(false);
		try {
			$key = $this->key([[$this->account->id, false]], ['Link' => true, 'Contact' => false]);
			$this->assertStringContainsString('you may not read it', $this->link($key, ['toId' => (string) $contact->id]));
		} finally {
			$this->deleteAddressBook($book);
		}
	}

	public function testLinkRefusesAccountThatIsNotPicked(): void
	{
		$key = $this->key([[$this->account->id + 1000000, false]], ['Link' => true, 'Contact' => false]);
		$this->assertStringContainsString('isn\'t allowed for this key', $this->link($key, []));
	}

	public function testLinkToReadableItemGetsPastTheChecks(): void
	{
		[$book, $contact] = $this->createContact(true);
		try {
			$key = $this->key([[$this->account->id, false]], ['Link' => true, 'Contact' => false]);
			// Fails on the closed IMAP port
			$this->assertStringContainsString('Could not read message 1', $this->link($key, ['toId' => (string) $contact->id]));
		} finally {
			$this->deleteAddressBook($book);
		}
	}

	public function testLinkArgumentsAreValidated(): void
	{
		$key = $this->key([[$this->account->id, false]], ['Link' => true, 'Contact' => false]);
		$this->assertStringContainsString('at most ' . Link::MAX_LINK_UIDS, $this->link($key, ['uids' => range(1, Link::MAX_LINK_UIDS + 1)]));
		$this->assertStringContainsString('"toEntity" must be', $this->link($key, ['toEntity' => 'go\\core\\model\\User']));
		$this->assertStringContainsString('"toId" must be', $this->link($key, ['toId' => '1 OR 1=1']));
		$this->assertStringContainsString('"description" must be', $this->link($key, ['description' => str_repeat('a', 191)]));
	}

	/**
	 * Call email_draft directly with links. With $savemailas the savemailas module counts as available, which needs a
	 * license, so the checks of the items run.
	 */
	private function draftWithLinks(McpKey $key, mixed $links, bool $savemailas = true): string
	{
		$draft = $savemailas ? new class($key) extends Draft {
			protected static function savemailasAvailable(): bool
			{
				return true;
			}
		} : new Draft($key);
		try {
			$draft->call(['accountId' => (string) $this->account->id, 'text' => 'Hi', 'links' => $links]);
		} catch (ToolError $e) {
			return $e->getMessage();
		}
		$this->fail('email_draft succeeded');
	}

	public function testDraftLinksNeedWriteAccessToLinksOnTheKey(): void
	{
		$this->mayCreate();
		$links = [['toEntity' => 'Contact', 'toId' => '1']];

		$this->assertStringContainsString('needs "Link" with write access', $this->draftWithLinks($this->key([[$this->account->id, true]], ['Contact' => false]), $links));
		$this->assertStringContainsString('needs "Link" with write access', $this->draftWithLinks($this->key([[$this->account->id, true]], ['Link' => false, 'Contact' => false]), $links));
	}

	public function testDraftLinksNeedTheSavemailasModule(): void
	{
		if (class_exists(\GO\Savemailas\SavemailasModule::class) && \GO::modules()->savemailas) {
			$this->markTestSkipped('The savemailas module is installed');
		}
		$this->mayCreate();
		$key = $this->key([[$this->account->id, true]], ['Link' => true, 'Contact' => false]);
		$this->assertStringContainsString('needs the savemailas module', $this->draftWithLinks($key, [['toEntity' => 'Contact', 'toId' => '1']], false));
	}

	public function testDraftLinksRefuseEntityNotPickedForTheKey(): void
	{
		if (!class_exists(\GO\Savemailas\SavemailasModule::class)) {
			$this->markTestSkipped('The savemailas module is required');
		}
		$this->mayCreate();
		[$book, $contact] = $this->createContact(true);
		try {
			$key = $this->key([[$this->account->id, true]], ['Link' => true]);
			$this->assertStringContainsString('isn\'t allowed for this key', $this->draftWithLinks($key, [['toEntity' => 'Contact', 'toId' => (string) $contact->id]]));
		} finally {
			$this->deleteAddressBook($book);
		}
	}

	public function testDraftLinksRefuseItemTheUserMayNotRead(): void
	{
		if (!class_exists(\GO\Savemailas\SavemailasModule::class)) {
			$this->markTestSkipped('The savemailas module is required');
		}
		$this->mayCreate();
		[$book, $contact] = $this->createContact(false);
		try {
			$key = $this->key([[$this->account->id, true]], ['Link' => true, 'Contact' => false]);
			$this->assertStringContainsString('you may not read it', $this->draftWithLinks($key, [['toEntity' => 'Contact', 'toId' => (string) $contact->id]]));
		} finally {
			$this->deleteAddressBook($book);
		}
	}

	public function testDraftLinksToReadableItemGetPastTheChecks(): void
	{
		if (!class_exists(\GO\Savemailas\SavemailasModule::class)) {
			$this->markTestSkipped('The savemailas module is required');
		}
		$this->mayCreate();
		[$book, $contact] = $this->createContact(true);
		try {
			$key = $this->key([[$this->account->id, true]], ['Link' => true, 'Contact' => false]);
			// Fails on the closed IMAP port
			$this->assertStringContainsString('could not be saved', $this->draftWithLinks($key, [['toEntity' => 'Contact', 'toId' => (string) $contact->id]]));
		} finally {
			$this->deleteAddressBook($book);
		}
	}

	public function testDraftLinksAreValidated(): void
	{
		if (!class_exists(\GO\Savemailas\SavemailasModule::class)) {
			$this->markTestSkipped('The savemailas module is required');
		}
		$this->mayCreate();
		$key = $this->key([[$this->account->id, true]], ['Link' => true, 'Contact' => false]);

		$this->assertStringContainsString('"links" must be a list', $this->draftWithLinks($key, 'Contact:1'));
		$this->assertStringContainsString('"links" must be a list', $this->draftWithLinks($key, ['a' => ['toEntity' => 'Contact', 'toId' => '1']]));
		$this->assertStringContainsString('at most ' . Draft::MAX_LINKS, $this->draftWithLinks($key, array_fill(0, Draft::MAX_LINKS + 1, ['toEntity' => 'Contact', 'toId' => '1'])));
		$this->assertStringContainsString('"links" must be a list', $this->draftWithLinks($key, ['Contact']));
		$this->assertStringContainsString('"toEntity" in "links" must be', $this->draftWithLinks($key, [['toEntity' => 'go\\core\\model\\User', 'toId' => '1']]));
		$this->assertStringContainsString('"toId" in "links" must be', $this->draftWithLinks($key, [['toEntity' => 'Contact', 'toId' => '1 OR 1=1']]));
	}

	public function testDraftLinkTagsAreAddedToBothBodies(): void
	{
		$links = [['toEntity' => 'Contact', 'toId' => '12']];
		$tag = AutoLinkTags::create((int) $this->account->id, 'Contact', 12);

		$message = new Message();
		Draft::setBody($message, 'Hello', '<p>Hello</p>', 'John');
		Draft::addLinkTags($message, (int) $this->account->id, $links);
		$this->assertSame(1, substr_count($message->getBody(), $tag));
		$this->assertSame(1, substr_count($message->getAlternateBody(), $tag));
		// The composer finds them when the user opens the draft
		$this->assertSame([['entity' => 'Contact', 'entityId' => 12]], AutoLinkTags::find($message->getBody(), true, (int) $this->account->id));

		$message = new Message();
		Draft::setBody($message, 'Hello', null, '');
		Draft::addLinkTags($message, (int) $this->account->id, $links);
		$this->assertSame("Hello\n\n" . $tag . "\n", $message->getBody());
	}

	/**
	 * A linked e-mail with an attachment, linked to a contact. Needs the savemailas module.
	 *
	 * @return array{AddressBook, \GO\Savemailas\Model\LinkedEmail}
	 */
	private function createLinkedEmail(bool $readable): array
	{
		if (!class_exists(\GO\Savemailas\SavemailasModule::class) || !\GO::modules()->isInstalled('savemailas')) {
			$this->markTestSkipped('The savemailas module is required');
		}
		[$book, $contact] = $this->createContact($readable);

		$this->actAs(User::ID_SUPER_ADMIN);
		$mime = "From: Sender <sender@example.com>\r\n"
			. "To: Receiver <receiver@example.com>\r\n"
			. "Subject: Linked test\r\n"
			. "Date: Mon, 14 Dec 2026 10:00:00 +0100\r\n"
			. "Message-ID: <" . uniqid('linked') . "@example.com>\r\n"
			. "MIME-Version: 1.0\r\n"
			. "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
			. "--b1\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\nHello from a linked e-mail\r\n"
			. "--b1\r\nContent-Type: text/plain; name=\"notes.txt\"\r\nContent-Disposition: attachment; filename=\"notes.txt\"\r\n\r\nAttached notes\r\n"
			. "--b1--\r\n";
		$file = new \GO\Base\Fs\File(\GO::config()->tmpdir . uniqid('linked') . '.eml');
		$file->parent()->create();
		$file->putContents($mime);
		try {
			$linkedEmail = \GO\Savemailas\Model\LinkedEmail::model()->createFromMimeFile($file, $contact);
			$this->assertNotFalse($linkedEmail);
		} catch (\Throwable $e) {
			$this->actAs($this->other->id);
			$this->deleteAddressBook($book);
			throw $e;
		} finally {
			$file->delete();
		}
		$this->actAs($this->other->id);
		return [$book, $linkedEmail];
	}

	private function deleteLinkedEmail(AddressBook $book, \GO\Savemailas\Model\LinkedEmail $linkedEmail): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$path = \GO::config()->file_storage_path . $linkedEmail->path;
		$linkedEmail = \GO\Savemailas\Model\LinkedEmail::model()->findByPk($linkedEmail->id, false, true);
		if ($linkedEmail) {
			$linkedEmail->delete(true);
		}
		if (is_file($path)) {
			unlink($path);
		}
		$this->deleteAddressBook($book);
	}

	/**
	 * Call a linked e-mail tool directly, because the tool list only has it with the savemailas module, which needs a
	 * license. Returns the error, or the result when $success.
	 */
	private function callLinked(McpKey $key, string $class, array $arguments, bool $success = false): array|string
	{
		try {
			$result = (new $class($key))->call($arguments);
		} catch (ToolError $e) {
			if ($success) {
				$this->fail($e->getMessage());
			}
			return $e->getMessage();
		}
		if (!$success) {
			$this->fail($class . ' succeeded');
		}
		return $result;
	}

	/**
	 * Users without access to the mailbox the message came from read it through the item, so no account is needed
	 *
	 * The tools are only listed when the savemailas module is available, which needs a license that the tests don't
	 * have. ServerTest::testKeyToolsNeedNoPickedItems() checks that tools are listed without picked items.
	 */
	public function testLinkedEmailToolsNeedReadAccessToLinks(): void
	{
		$this->assertNotContains('email_linked_get', $this->toolNames($this->key([], ['Contact' => false])));

		$names = $this->toolNames($this->key([], ['Link' => false]));
		if (class_exists(\GO\Savemailas\SavemailasModule::class) && \GO::modules()->savemailas) {
			$this->assertContains('email_linked_get', $names, 'no e-mail account is needed');
			$this->assertContains('email_linked_attachment', $names);
		} else {
			$this->assertNotContains('email_linked_get', $names);
		}
	}

	/**
	 * Models call LinkedEmail/get after Link/get, because toEntity is "LinkedEmail". The error refers them to the tools.
	 */
	public function testJmapCallOnLinkedEmailRefersToTheTools(): void
	{
		$key = $this->key([], ['Link' => false]);
		$this->assertSame('LinkedEmail', (new LinkedGet($key))->getEntityName());
		$this->assertSame('LinkedEmail', (new LinkedAttachment($key))->getEntityName());

		$result = $this->call($key, 'jmap_read', ['calls' => [['LinkedEmail/get', ['ids' => ['1']], 'g']]]);
		$this->assertTrue($result['isError']);
		if (class_exists(\GO\Savemailas\SavemailasModule::class) && \GO::modules()->savemailas) {
			$this->assertSame('Call 0: LinkedEmail has no JMAP methods. Use the tool email_linked_get or email_linked_attachment instead.', $result['structuredContent']['error']);
		} else {
			$this->assertStringContainsString('unknown entity', $result['structuredContent']['error'], 'the tools are only listed with the savemailas module');
		}
	}

	public function testLinkedEmailIsRead(): void
	{
		[$book, $linkedEmail] = $this->createLinkedEmail(true);
		try {
			$key = $this->key([], ['Link' => false, 'Contact' => false]);
			$result = $this->callLinked($key, LinkedGet::class, ['linkedEmailId' => (string) $linkedEmail->id], true);
			$this->assertSame('Linked test', $result['subject']);
			$this->assertStringContainsString('sender@example.com', $result['from']);
			$this->assertStringContainsString('Hello from a linked e-mail', $result['text']);
			$this->assertFalse($result['textTruncated']);
			$this->assertSame('notes.txt', $result['attachments'][0]['name']);
			$this->assertSame('Contact', $result['linkedTo'][0]['entity']);

			$attachment = $this->callLinked($key, LinkedAttachment::class, ['linkedEmailId' => (string) $linkedEmail->id, 'number' => $result['attachments'][0]['number']], true);
			$this->assertSame('notes.txt', $attachment['name']);
			$blob = \go\core\fs\Blob::findById($attachment['blobId']);
			$this->assertSame('Attached notes', trim(file_get_contents($blob->path())));
			$this->assertSame(hash_file('sha256', $blob->path()), $attachment['sha256']);
		} finally {
			$this->deleteLinkedEmail($book, $linkedEmail);
		}
	}

	public function testLinkedEmailTheUserMayNotReadIsRefused(): void
	{
		[$book, $linkedEmail] = $this->createLinkedEmail(false);
		try {
			$key = $this->key([], ['Link' => false, 'Contact' => false]);
			$this->assertStringContainsString('you may not read it', $this->callLinked($key, LinkedGet::class, ['linkedEmailId' => (string) $linkedEmail->id]));
			$this->assertStringContainsString('you may not read it', $this->callLinked($key, LinkedAttachment::class, ['linkedEmailId' => (string) $linkedEmail->id, 'number' => '1']));
		} finally {
			$this->deleteLinkedEmail($book, $linkedEmail);
		}
	}

	/**
	 * The user may read it, but the key may only read e-mail of items of its entity types
	 */
	public function testLinkedEmailOfEntityNotPickedForTheKeyIsRefused(): void
	{
		[$book, $linkedEmail] = $this->createLinkedEmail(true);
		try {
			$key = $this->key([[$this->account->id, true]], ['Link' => false]);
			$this->assertStringContainsString('isn\'t linked to an item', $this->callLinked($key, LinkedGet::class, ['linkedEmailId' => (string) $linkedEmail->id]));
			$this->assertStringContainsString('isn\'t linked to an item', $this->callLinked($key, LinkedAttachment::class, ['linkedEmailId' => (string) $linkedEmail->id, 'number' => '1']));
		} finally {
			$this->deleteLinkedEmail($book, $linkedEmail);
		}
	}

	public function testLinkedEmailArgumentsAreValidated(): void
	{
		[$book, $linkedEmail] = $this->createLinkedEmail(true);
		try {
			$key = $this->key([], ['Link' => false, 'Contact' => false]);
			$id = (string) $linkedEmail->id;
			$this->assertStringContainsString('"linkedEmailId" must be', $this->callLinked($key, LinkedGet::class, ['linkedEmailId' => '1 OR 1=1']));
			$this->assertStringContainsString('"linkedEmailId" must be', $this->callLinked($key, LinkedGet::class, []));
			$this->assertStringContainsString('wasn\'t found', $this->callLinked($key, LinkedGet::class, ['linkedEmailId' => (string) ($linkedEmail->id + 1000000)]));
			$this->assertStringContainsString('"number" must be', $this->callLinked($key, LinkedAttachment::class, ['linkedEmailId' => $id, 'number' => '../1']));
			$this->assertStringContainsString('has no attachment 7', $this->callLinked($key, LinkedAttachment::class, ['linkedEmailId' => $id, 'number' => '7']));

			unlink(\GO::config()->file_storage_path . $linkedEmail->path);
			$this->assertStringContainsString('is missing', $this->callLinked($key, LinkedGet::class, ['linkedEmailId' => $id]));
		} finally {
			$this->deleteLinkedEmail($book, $linkedEmail);
		}
	}
}
