<?php

namespace go\modules\community\email\mcp;

use go\core\event\Listeners;
use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\orm\EntityType;
use go\core\util\ActiveItem;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\Module;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\Server;
use go\modules\community\mcp\tool\ToolError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../fixtures/ImapReplayTrait.php';
require_once __DIR__ . '/../../mcp/McpFixtureTrait.php';

/**
 * The e-mail tools of the MCP server only use the e-mail accounts that are picked for the key, at the level the user
 * has on the account now
 *
 * The account points to a closed port unless a test serves a transcript, so a call that gets past its checks without
 * a transcript fails on the IMAP connection.
 */
class EmailToolsTest extends TestCase
{
	use AccountFixtureTrait;
	use ImapReplayTrait;
	use \go\modules\community\mcp\McpFixtureTrait;

	private int $inboxId;

	private int $archiveId;

	private int $draftsId;

	/**
	 * @var array<int, string> E-mail IDs by INBOX UID
	 */
	private array $emails = [];

	public static function setUpBeforeClass(): void
	{
		self::setUpMcp();
		try {
			self::setUpUsers();
		} catch (\Throwable $e) {
			self::tearDownMcp();
			throw $e;
		}
		// The module only adds the tools when the MCP module is installed. Listeners added at runtime last until the
		// listeners are loaded again.
		Server::on(Server::EVENT_TOOL_PROVIDERS, Module::class, 'onMcpToolProviders');
	}

	public static function tearDownAfterClass(): void
	{
		Listeners::get()->clear();
		self::tearDownUsers();
		self::tearDownMcp();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();

		$this->inboxId = $this->addMailbox('INBOX', 'inbox');
		$this->archiveId = $this->addMailbox('Archive', 'archive');
		$this->draftsId = $this->addMailbox('Drafts', 'drafts');
		go()->getDbConnection()->insert('em_labels', ['account_id' => $this->account->id, 'name' => 'Important', 'flag' => '$label1', 'color' => 'ff0000'])->execute();

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		foreach ([5 => [], 6 => ['\Seen', '$label1'], 7 => ['\Seen', '\Flagged']] as $uid => $flags) {
			$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
			$message->flags = $flags;
			$message->internaldate = new DateTime('2026-12-0' . $uid . ' 10:00:00');
			$message->size = 100;
			$message->subject = 'Message ' . $uid;
			$message->from = new Address('alice@example.com', 'Alice');
			$message->to = [new Address('owner@example.com')];
			$message->messageId = 'm' . $uid . '@example.com';
			$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
			$this->emails[$uid] = (string) $index->addMessage($this->inboxId, $message);
		}
		$index->flush();
	}

	protected function tearDown(): void
	{
		// Email/query with inMailbox requests a sync after the response, for an account that is gone by then
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		$this->stopServer();
		go()->getDbConnection()->delete('em_labels', ['account_id' => $this->account->id])->execute();
		ActiveItem::clear(self::$users['reader']->id);
		$this->tearDownAccount();
	}

	private function addMailbox(string $name, ?string $role): int
	{
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => $name, 'imapName' => $name, 'role' => $role,
		])->execute();
		return (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	/**
	 * A key of a user of the account, not saved
	 *
	 * @param string $role The user, see {@see AccountFixtureTrait::ACCOUNT_LEVELS}
	 * @param bool|null $mayWrite Whether the account is picked with write access, null when it isn't picked
	 * @param array<string, bool> $entityTypes Entity name => may write, of picked entity types like "Link"
	 */
	private function key(string $role, ?bool $mayWrite, array $entityTypes = []): McpKey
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

	private function toolNames(McpKey $key): array
	{
		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], []);
		return array_column($response['body']['result']['tools'], 'name');
	}

	/**
	 * Call a tool through the server
	 *
	 * @return array{0: bool, 1: mixed} Whether it is an error, and the structured result or the error text
	 */
	private function call(McpKey $key, string $tool, array $arguments): array
	{
		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], []);
		if (isset($response['body']['error'])) {
			// like an unknown tool
			return [true, $response['body']['error']['message']];
		}
		$result = $response['body']['result'];
		$isError = !empty($result['isError']);
		$content = json_decode($result['content'][0]['text'], true);
		return [$isError, $isError ? ($content['error'] ?? $result['content'][0]['text']) : ($result['structuredContent'] ?? $content)];
	}

	private function assertToolError(array $result, string $contains): void
	{
		$this->assertTrue($result[0], 'Expected an error, got ' . var_export($result[1], true));
		$this->assertStringContainsString($contains, $result[1]);
	}

	private function assertToolResult(array $result): array
	{
		$this->assertFalse($result[0], 'Unexpected error: ' . var_export($result[1], true));
		return $result[1];
	}

	public function testToolsOnlyForPickedAccounts(): void
	{
		$names = $this->toolNames($this->key('reader', null));
		$this->assertNotContains('email_query', $names);

		$names = $this->toolNames($this->key('reader', false));
		$this->assertContains('email_mailboxes', $names);
		$this->assertContains('email_query', $names);
		$this->assertContains('email_get', $names);
		$this->assertContains('email_attachment', $names);
		$this->assertNotContains('email_draft', $names);
		$this->assertNotContains('email_move', $names);

		$names = $this->toolNames($this->key('user', true));
		foreach (['email_draft', 'email_templates', 'email_flag', 'email_label', 'email_move'] as $name) {
			$this->assertContains($name, $names);
		}
		// one provider for the entity type of the accounts, so every tool once
		$this->assertSame(array_unique($names), $names);
	}

	public function testPickableAccounts(): void
	{
		$provider = new EmailToolProvider();

		$this->actAs('reader');
		$this->assertContains((string) $this->account->id, array_column($provider->getPickableItems(), 'entityId'));
		$this->assertTrue($provider->mayPick((string) $this->account->id, false));
		$this->assertFalse($provider->mayPick((string) $this->account->id, true), 'Picking with write access needs "Use account"');

		$this->actAs('delegate');
		$this->assertFalse($provider->mayPick((string) $this->account->id, true));

		$this->actAs('user');
		$this->assertTrue($provider->mayPick((string) $this->account->id, true));

		$this->actAs('stranger');
		$this->assertNotContains((string) $this->account->id, array_column($provider->getPickableItems(), 'entityId'));
		$this->assertFalse($provider->mayPick((string) $this->account->id, false));
		$this->assertFalse($provider->mayPick('1 OR 1', false));
	}

	/**
	 * E-mail accounts hold passwords, so they can't be picked as a whole entity type, also not by a key that picked it
	 * before, and a picked account gives no JMAP access to accounts
	 */
	public function testAccountIsNoJmapEntity(): void
	{
		$this->assertFalse(McpKey::isPickable(EmailAccount::entityType()));

		$key = $this->key('owner', true);
		$this->assertNull($key->findEntity('EmailAccount'));

		$entity = new McpKeyEntity($key);
		$entity->entityTypeId = (string) EmailAccount::entityType()->getId();
		$entity->mayWrite = true;
		$key->entities = [$entity];
		$this->assertNull($key->findEntity('EmailAccount'));
		$this->assertSame([], array_filter($key->getAllEntities(), fn($e) => (string) $e->entityTypeId === (string) EmailAccount::entityType()->getId()));
		$this->assertFalse($key->save(), 'a new key with the entity type');
	}

	/**
	 * Saving a key checks the picked accounts with the level of the user now
	 */
	public function testPickingIsValidated(): void
	{
		$key = $this->key('reader', true);
		$this->assertFalse($key->save(), 'write access needs "Use account"');

		$key = $this->key('reader', false);
		$this->assertTrue($key->save(), var_export($key->getValidationErrors(), true));
		try {
			$row = ['entityTypeId' => (string) EmailAccount::entityType()->getId(), 'entityId' => (string) $this->account->id];

			// write access added later is checked too
			$key = McpKey::findById($key->id);
			$key->setValues(['entities' => [$row + ['mayWrite' => true]]]);
			$this->assertFalse($key->save(), 'write access needs "Use account"');

			// access that was revoked later doesn't block saving the key: the tools refuse the account
			$this->revokeAccess('reader');
			$key = McpKey::findById($key->id);
			$key->name = 'renamed';
			$this->assertTrue($key->save(), var_export($key->getValidationErrors(), true));

			// also when the dialog or an OAuth consent sends the same items again
			$key = McpKey::findById($key->id);
			$key->setValues(['entities' => [$row + ['mayWrite' => false]]]);
			$this->assertTrue($key->save(), var_export($key->getValidationErrors(), true));

			$other = $this->key('reader', null);
			$other->setValues(['entities' => [['entityTypeId' => $row['entityTypeId'], 'entityId' => '999999999', 'mayWrite' => false]]]);
			$this->assertFalse($other->save(), 'an account that doesn\'t exist');
		} finally {
			$this->actAs('admin');
			McpKey::delete(['id' => $key->id]);
		}
	}

	public function testMailboxes(): void
	{
		$result = $this->assertToolResult($this->call($this->key('reader', false), 'email_mailboxes', []));

		$this->assertCount(1, $result['accounts']);
		$account = $result['accounts'][0];
		$this->assertSame((string) $this->account->id, $account['accountId']);
		$this->assertSame('owner@example.com', $account['name']);
		$this->assertFalse($account['mayWrite']);
		$this->assertEqualsCanonicalizing(['INBOX', 'Archive', 'Drafts'], array_column($account['mailboxes'], 'name'));
		$this->assertSame([['name' => 'Important', 'keyword' => '$label1']], $account['labels']);
		$this->assertSame("Regards,\nOwner", $account['identities'][0]['signature']);
		$this->assertArrayNotHasKey('password', $account);
	}

	public function testQueryUsesTheIndex(): void
	{
		$key = $this->key('reader', false);

		$result = $this->assertToolResult($this->call($key, 'email_query', ['accountId' => (string) $this->account->id]));
		$this->assertSame(3, $result['total']);
		$this->assertSame([$this->emails[7], $this->emails[6], $this->emails[5]], array_column($result['messages'], 'emailId'));
		$this->assertSame('Alice <alice@example.com>', $result['messages'][0]['from']);
		$this->assertTrue($result['messages'][0]['flagged']);
		$this->assertSame(['Important'], $result['messages'][1]['labels']);

		$result = $this->assertToolResult($this->call($key, 'email_query', ['accountId' => (string) $this->account->id, 'unreadOnly' => true]));
		$this->assertSame([$this->emails[5]], array_column($result['messages'], 'emailId'));

		$result = $this->assertToolResult($this->call($key, 'email_query', ['accountId' => (string) $this->account->id, 'label' => 'important']));
		$this->assertSame([$this->emails[6]], array_column($result['messages'], 'emailId'));

		$result = $this->assertToolResult($this->call($key, 'email_query', ['accountId' => (string) $this->account->id, 'flagged' => true]));
		$this->assertSame([$this->emails[7]], array_column($result['messages'], 'emailId'));

		$result = $this->assertToolResult($this->call($key, 'email_query', ['accountId' => (string) $this->account->id, 'after' => '2026-12-06']));
		$this->assertSame([$this->emails[7], $this->emails[6]], array_column($result['messages'], 'emailId'));
	}

	public function testQueryTextSearchesTheBodiesOnTheServer(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID SEARCH BODY "invoice"', "* SEARCH 5\r\n"),
		));

		$result = $this->assertToolResult($this->call($this->key('reader', false), 'email_query', ['accountId' => (string) $this->account->id, 'text' => 'invoice']));
		$this->assertReplayComplete();

		$this->assertSame([$this->emails[5]], array_column($result['messages'], 'emailId'));
	}

	public function testOnlyPickedAccounts(): void
	{
		// The reader may read the account, but it isn't picked for the key
		$key = $this->key('reader', null);
		$key->entities = [];
		$other = new McpKeyEntity($key);
		$other->entityTypeId = (string) EmailAccount::entityType()->getId();
		$other->entityId = '999999';
		$other->mayWrite = false;
		$key->entities = [$other];

		$this->assertToolError($this->call($key, 'email_query', ['accountId' => (string) $this->account->id]), 'isn\'t allowed for this key');
		$this->assertToolError($this->call($key, 'email_get', ['emailId' => $this->emails[5]]), 'wasn\'t found in the e-mail accounts of this key');
		$this->assertToolError($this->call($key, 'email_attachment', ['emailId' => $this->emails[5], 'partId' => '2']), 'wasn\'t found');
		$result = $this->assertToolResult($this->call($key, 'email_mailboxes', []));
		$this->assertSame([], $result['accounts']);
	}

	public function testLostAccessAfterPicking(): void
	{
		$key = $this->key('reader', false);
		$this->revokeAccess('reader');

		$this->assertToolError($this->call($key, 'email_query', ['accountId' => (string) $this->account->id]), 'You don\'t have access');
		$this->assertToolError($this->call($key, 'email_get', ['emailId' => $this->emails[5]]), 'You don\'t have access');
	}

	public function testGetReadsTheBodyWithoutMarkingItRead(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 5 (BODYSTRUCTURE)', "* 1 FETCH (UID 5 BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 10 1 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 5 BODY.PEEK[1]', "* 1 FETCH (UID 5 BODY[1] {10}\r\nHello Bob!)\r\n"),
		));

		$result = $this->assertToolResult($this->call($this->key('reader', false), 'email_get', ['emailId' => $this->emails[5]]));
		$this->assertReplayComplete();

		$this->assertSame($this->emails[5], $result['emailId']);
		$this->assertSame('Message 5', $result['subject']);
		$this->assertSame('Hello Bob!', $result['text']);
		$this->assertFalse($result['textTruncated']);
		$this->assertTrue($result['unread']);
		$this->assertSame('m5@example.com', $result['messageId']);
		$this->assertSame([], $result['attachments']);
	}

	public function testReadOnlyKeyCanNotChangeMail(): void
	{
		$key = $this->key('owner', false);
		// the tools aren't there, so calling them fails
		$this->assertToolError($this->call($key, 'email_flag', ['emailIds' => [$this->emails[5]], 'flagged' => true]), 'Unknown tool');
		$this->assertToolError($this->call($key, 'email_move', ['emailIds' => [$this->emails[5]], 'toMailboxId' => (string) $this->archiveId]), 'Unknown tool');
		$this->assertToolError($this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi']), 'Unknown tool');

		// with another account picked with write access they are there, but not for this account
		$other = new McpKeyEntity($key);
		$other->entityTypeId = (string) EmailAccount::entityType()->getId();
		$other->entityId = '999999';
		$other->mayWrite = true;
		$key->entities = array_merge($key->entities, [$other]);
		$this->assertToolError($this->call($key, 'email_flag', ['emailIds' => [$this->emails[5]], 'flagged' => true]), 'may only read');
		$this->assertToolError($this->call($key, 'email_move', ['emailIds' => [$this->emails[5]], 'toMailboxId' => (string) $this->archiveId]), 'may only read');
		$this->assertToolError($this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi']), 'may only read');
	}

	/**
	 * A key picked with write access before the user lost "Use account" or "Delegated"
	 */
	public function testWriteNeedsTheLevelOfTheUser(): void
	{
		$key = $this->key('reader', true);
		$this->assertToolError($this->call($key, 'email_flag', ['emailIds' => [$this->emails[5]], 'flagged' => true]), 'You don\'t have access');

		$key = $this->key('delegate', true);
		$this->assertToolError($this->call($key, 'email_move', ['emailIds' => [$this->emails[5]], 'toMailboxId' => (string) $this->archiveId]), 'You don\'t have access');
		$this->assertToolError($this->call($key, 'email_draft', ['accountId' => (string) $this->account->id, 'text' => 'Hi']), 'You don\'t have access');
	}

	public function testFlagAsDelegate(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 5 +FLAGS.SILENT (\Flagged)'),
		));

		$result = $this->assertToolResult($this->call($this->key('delegate', true), 'email_flag', ['emailIds' => [$this->emails[5]], 'flagged' => true]));
		$this->assertReplayComplete();

		$this->assertSame([$this->emails[5]], $result['emailIds']);
		$this->assertArrayHasKey('$flagged', (array) Email::findById($this->emails[5])->getKeywords());
	}

	public function testLabelOnlyLabelsOfTheAccount(): void
	{
		$key = $this->key('delegate', true);
		$this->assertToolError($this->call($key, 'email_label', ['emailIds' => [$this->emails[5]], 'label' => '$draft', 'add' => true]), '"label" must be the name of a label');
		$this->assertToolError($this->call($key, 'email_label', ['emailIds' => [$this->emails[5]], 'label' => '$seen', 'add' => false]), '"label" must be the name of a label');

		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 -FLAGS.SILENT ($label1)'),
		));
		$result = $this->assertToolResult($this->call($key, 'email_label', ['emailIds' => [$this->emails[6]], 'label' => 'Important', 'add' => false]));
		$this->assertReplayComplete();
		$this->assertSame('Important', $result['label']);
	}

	public function testMove(): void
	{
		$key = $this->key('user', true);
		$this->assertToolError($this->call($key, 'email_move', ['emailIds' => [$this->emails[5]], 'toMailboxId' => '']), '"toMailboxId" must be');
		$this->assertToolError($this->call($key, 'email_move', ['emailIds' => [$this->emails[5], '999999999'], 'toMailboxId' => (string) $this->archiveId]), 'wasn\'t found');

		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 5:6 "Archive"', "* OK [COPYUID 1 5:6 10:11] Moved\r\n* 1 EXPUNGE\r\n* 1 EXPUNGE\r\n"),
		));
		$result = $this->assertToolResult($this->call($key, 'email_move', ['emailIds' => [$this->emails[5], $this->emails[6]], 'toMailboxId' => (string) $this->archiveId]));
		$this->assertReplayComplete();

		$this->assertSame('Archive', $result['mailbox']);
		$this->assertSame([(string) $this->archiveId => true], (array) Email::findById($this->emails[5])->getMailboxIds());
	}

	public function testDraftProperties(): void
	{
		$draft = (new Draft($this->key('user', true)))->properties([
			'accountId' => (string) $this->account->id,
			'to' => ['Bob <bob@example.com>'],
			'html' => '<p onclick="steal()">Hi Bob</p><script>alert(1)</script>',
			'templateId' => '0',
			'inReplyTo' => $this->emails[6]
		]);
		$email = $draft['email'];

		$this->assertSame([$this->draftsId => true], $email['mailboxIds']);
		$this->assertSame([['name' => 'Owner', 'email' => 'owner@example.com']], $email['from']);
		$this->assertSame([['name' => 'Bob', 'email' => 'bob@example.com']], $email['to']);
		$this->assertSame('Re: Message 6', $email['subject']);
		$this->assertSame(['m6@example.com'], $email['inReplyTo']);
		$this->assertSame(['m6@example.com'], $email['references']);
		$this->assertSame([], $email['autoLinks']);

		$html = $email['bodyValues']['html']['value'];
		$this->assertStringStartsWith('<div data-template="1"><p>Hi Bob</p></div>', $html);
		$this->assertStringNotContainsString('script', $html);
		$this->assertStringNotContainsString('onclick', $html);
		$this->assertStringContainsString('<div data-signature="1"><br>Regards,<br', $html);
	}

	public function testDraftPlainTextWithSignature(): void
	{
		$draft = (new Draft($this->key('user', true)))->properties([
			'accountId' => (string) $this->account->id,
			'text' => "Hi Bob\n",
			'subject' => 'Hello'
		]);
		$this->assertArrayNotHasKey('htmlBody', $draft['email']);
		$this->assertSame("Hi Bob\n\nRegards,\nOwner\n", $draft['email']['bodyValues']['text']['value']);
		$this->assertSame('Hello', $draft['email']['subject']);
	}

	/**
	 * The message goes where the template has {body}, in the block the composer replaces when another template is picked
	 */
	public function testDraftBodyInTheTemplate(): void
	{
		$body = Draft::body("Hi <Bob>", null, $this->identity, '<p>Dear John,</p>{body}<p>Kind regards</p>');
		$this->assertSame('<div data-template="1"><p>Dear John,</p>Hi &lt;Bob&gt;<p>Kind regards</p></div>'
			. '<div data-signature="1"><br>Regards,<br>' . "\n" . 'Owner</div>', $body['bodyValues']['html']['value']);

		// without {body} the message goes before the template
		$body = Draft::body(null, '<b>Hi</b>', null, '<p>Footer</p>');
		$this->assertSame('<div data-template="1"><b>Hi</b><p>Footer</p></div>', $body['bodyValues']['html']['value']);
		$this->assertArrayNotHasKey('textBody', $body);
	}

	public function testDraftChecksItsArguments(): void
	{
		$tool = new Draft($this->key('user', true));
		$account = (string) $this->account->id;

		$cases = [
			[['accountId' => $account, 'subject' => 'No body'], 'Give the message'],
			[['accountId' => $account, 'text' => 'Hi', 'to' => ["bob@example.com\r\nBcc: eve@example.com"]], '"to" must be'],
			[['accountId' => $account, 'text' => 'Hi', 'to' => ['not an address']], 'Invalid e-mail address'],
			[['accountId' => $account, 'text' => 'Hi', 'subject' => "Hi\r\nBcc: eve@example.com"], '"subject" must be'],
			[['accountId' => $account, 'text' => 'Hi', 'identityId' => '999999999'], '"identityId" must be'],
			[['accountId' => $account, 'text' => 'Hi', 'templateId' => '999999999'], 'wasn\'t found'],
			[['accountId' => $account, 'text' => 'Hi', 'attachments' => ['unknown']], 'Unknown blobId'],
			[['accountId' => $account, 'text' => 'Hi', 'inReplyTo' => '999999999'], 'wasn\'t found'],
			// links need "Link" with write access
			[['accountId' => $account, 'text' => 'Hi', 'links' => [['toEntity' => 'User', 'toId' => '1']]], '"Link" with write access'],
		];
		foreach ($cases as [$arguments, $error]) {
			try {
				$tool->properties($arguments);
				$this->fail('Expected an error for ' . json_encode($arguments));
			} catch (ToolError $e) {
				$this->assertStringContainsString($error, $e->getMessage(), json_encode($arguments));
			}
		}
	}

	public function testDraftLinksOnlyToPickedEntities(): void
	{
		$tool = new Draft($this->key('user', true, ['Link' => true]));
		try {
			$tool->properties(['accountId' => (string) $this->account->id, 'text' => 'Hi', 'links' => [['toEntity' => 'User', 'toId' => '1']]]);
			$this->fail('User isn\'t picked for the key');
		} catch (ToolError $e) {
			$this->assertStringContainsString('isn\'t allowed for this key', $e->getMessage());
		}
	}

	public function testActiveItem(): void
	{
		$provider = new EmailToolProvider();
		$key = $this->key('reader', false);
		$this->assertSame(['emailId' => $this->emails[5]], $provider->resolveActiveItem($key, 'Email', $this->emails[5]));
		// as the old e-mail module's client sets it
		$this->assertSame(['emailId' => $this->emails[6]], $provider->resolveActiveItem($key, 'Email', ['accountId' => (int) $this->account->id, 'mailbox' => 'INBOX', 'uid' => 6]));
		$this->assertNull($provider->resolveActiveItem($key, 'Email', ['accountId' => (int) $this->account->id, 'mailbox' => 'Archive', 'uid' => 6]));
		$this->assertNull($provider->resolveActiveItem($key, 'Email', ['accountId' => (int) $this->account->id, 'mailbox' => 'INBOX', 'uid' => '6 OR 1']));
		$this->assertNull($provider->resolveActiveItem($this->key('reader', null), 'Email', $this->emails[5]));

		// get_active_item asks the provider, as Email isn't an entity a key can use
		ActiveItem::set(self::$users['reader']->id, 'Email', $this->emails[5], 'Message 5');
		$result = $this->assertToolResult($this->call($key, 'get_active_item', []));
		$this->assertSame('Email', $result['activeItem']['entity'] ?? null, var_export($result, true));
		$this->assertSame(['emailId' => $this->emails[5]], $result['activeItem']['id']);

		$result = $this->assertToolResult($this->call($this->key('reader', null), 'get_active_item', []));
		$this->assertNull($result['activeItem']);
	}
}
