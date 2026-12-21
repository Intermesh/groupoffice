<?php

namespace go\modules\community\email\write;

use go\base\mail\imap\ReplayServer;
use go\core\db\Query;
use go\core\fs\Blob;
use go\core\sieve\Script;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Mailbox as MailboxController;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\Mailbox;
use go\modules\community\email\model\SieveScript;
use go\modules\community\email\sieve\ScriptIndex;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Mailbox/set: mailboxes are changed on the IMAP server first, then in the index
 *
 * The account of the fixture points to a closed port, so a test without {@see serve()} proves that nothing connects.
 */
class MailboxWriterTest extends TestCase
{
	use AccountFixtureTrait;

	const GREETING = "* OK IMAP test server ready\r\n";

	/**
	 * @var array<string, int> Mailbox IDs by IMAP name: INBOX, Projects and Projects/2026, which has a message
	 */
	private array $mailboxes = [];

	private int $emailId;

	private ?ReplayServer $server = null;

	/** The ManageSieve server, see {@see serveSieve()} */
	private ?ReplayServer $sieveServer = null;

	private int $tag = 1;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();

		$this->addMailbox('INBOX', 'INBOX', null, 'inbox');
		$this->addMailbox('Projects', 'Projects', null, null);
		$this->addMailbox('Projects/2026', '2026', 'Projects', null);

		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 5);
		$message->flags = [];
		$message->internaldate = new DateTime('2026-12-01 10:00:00');
		$message->size = 100;
		$message->subject = 'Plan';
		$message->from = new Address('alice@example.com');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$this->emailId = $index->addMessage($this->mailboxes['Projects/2026'], $message);
		$index->flush();
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->sieveServer?->stop();
		$this->tearDownAccount();
	}

	private function addMailbox(string $imapName, string $name, ?string $parent, ?string $role): void
	{
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => $name, 'imapName' => $imapName, 'delimiter' => '/',
			'parentId' => isset($parent) ? $this->mailboxes[$parent] : null, 'role' => $role, 'isSubscribed' => 1,
		])->execute();
		$this->mailboxes[$imapName] = (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	/**
	 * The commands of a rename: RENAME, then the subscription of the new name of every subscribed mailbox
	 *
	 * @param array<string, string> $subscribed The new names by the old names
	 */
	private function rename(string $from, string $to, array $subscribed): array
	{
		$commands = $this->command('RENAME "' . $from . '" "' . $to . '"');
		foreach ($subscribed as $old => $new) {
			$commands = array_merge($commands, $this->command('SUBSCRIBE "' . $new . '"'), $this->command('UNSUBSCRIBE "' . $old . '"'));
		}
		return $commands;
	}

	/**
	 * The commands of {@see Connection::createMailbox()}
	 *
	 * @param string $name The UTF-7 name
	 */
	private function create(string $name): array
	{
		return array_merge(
			$this->command('CREATE "' . $name . '"'),
			$this->command('LIST "" "' . $name . '"', "* LIST (\\HasNoChildren) \"/\" \"$name\"\r\n"),
			$this->command('SUBSCRIBE "' . $name . '"'),
		);
	}

	/**
	 * @param \Closure(): array $commands The commands after the login, see {@see command()}
	 */
	private function serve(\Closure $commands): void
	{
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 UIDPLUS] Logged in\r\n"]],
			$commands(),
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

	private function set(array $params): array
	{
		return (new MailboxController())->set($params)->getArrayCopy();
	}

	/**
	 * @return array<string, mixed>
	 */
	private function row(int $id): array
	{
		return (new Query())->select('*')->from('email_mailbox')->where('id', '=', $id)->fetchMode(\PDO::FETCH_ASSOC)->single() ?: [];
	}

	public function testCreate(): void
	{
		$this->serve(fn() => array_merge(
			$this->create('Projects/Clients'),
			$this->create('Caf&AOk-'),
			$this->create('Projects/Clients/Sub'),
		));

		// "Use account" is enough, as in the old e-mail module
		$this->actAs('user');
		$state = Mailbox::getState();
		$result = $this->set(['create' => [
			'clients' => ['name' => 'Clients', 'parentId' => (string) $this->mailboxes['Projects']],
			// the server sets the role and the counts, so they're ignored, as read-only properties of other entities
			'top' => ['name' => "Caf\u{e9}", 'emailAccountId' => (string) $this->account->id, 'role' => 'trash', 'totalEmails' => 5],
			'sub' => ['name' => 'Sub', 'parentId' => '#clients'],
		]]);
		$this->assertReplayComplete();

		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$this->assertSame($state, $result['oldState']);
		$this->assertNotSame($state, $result['newState']);

		$clients = $this->row((int) $result['created']['clients']['id']);
		$this->assertSame('Projects/Clients', $clients['imapName']);
		$this->assertSame($this->mailboxes['Projects'], (int) $clients['parentId']);
		$this->assertSame('/', $clients['delimiter']);
		$this->assertSame(0, $result['created']['clients']['totalEmails']);
		$this->assertTrue($result['created']['clients']['myRights']['mayRename']);

		$this->assertSame("Caf\u{e9}", $this->row((int) $result['created']['top']['id'])['imapName']);
		$this->assertNull($this->row((int) $result['created']['top']['id'])['parentId']);
		$this->assertNull($this->row((int) $result['created']['top']['id'])['role']);
		$this->assertNull($result['created']['top']['role']);
		$this->assertSame(0, $result['created']['top']['totalEmails']);

		$sub = $this->row((int) $result['created']['sub']['id']);
		$this->assertSame('Projects/Clients/Sub', $sub['imapName']);
		$this->assertSame((int) $clients['id'], (int) $sub['parentId']);
	}

	public function testRefusedCreate(): void
	{
		$this->serve(fn() => $this->command('CREATE "Projects/Clients"', '', 'NO [OVERQUOTA] Too many mailboxes'));

		$this->actAs('writer');
		$result = $this->set(['create' => ['c' => ['name' => 'Clients', 'parentId' => (string) $this->mailboxes['Projects']]]]);
		$this->assertReplayComplete();

		$this->assertSetError($result, 'notCreated', 'c', 'serverFail');
		$this->assertNull((new Query())->selectSingleValue('id')->from('email_mailbox')->where('imapName', '=', 'Projects/Clients')->single());
	}

	/**
	 * The mailboxes in a renamed mailbox are renamed in the index too, so they keep their IDs and messages
	 */
	public function testRenameRenamesTheChildren(): void
	{
		$this->serve(fn() => $this->rename('Projects', 'Work', ['Projects' => 'Work', 'Projects/2026' => 'Work/2026']));

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->mailboxes['Projects'] => ['name' => 'Work']]]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->mailboxes['Projects'], $result['updated']);
		$this->assertSame('Work', $this->row($this->mailboxes['Projects'])['imapName']);
		$this->assertSame('Work', $this->row($this->mailboxes['Projects'])['name']);
		$this->assertSame('Work/2026', $this->row($this->mailboxes['Projects/2026'])['imapName']);
		$this->assertSame([(string) $this->mailboxes['Projects/2026'] => true], (array) Email::findById($this->emailId)->getMailboxIds());
	}

	/**
	 * The filter rules that file into a renamed mailbox, or into a mailbox in it, get the new name on the ManageSieve
	 * server, and the index of the scripts is updated
	 */
	public function testRenameUpdatesTheFilters(): void
	{
		$filters = "require \"fileinto\";\r\n"
			. "if header :contains \"subject\" \"plan\" { fileinto \"Projects\"; }\r\n"
			. "if header :contains \"subject\" \"2026\" { fileinto \"Projects/2026\"; }\r\n"
			. "if header :contains \"subject\" \"other\" { fileinto \"INBOX\"; }\r\n";
		$renamed = Script::parse($filters);
		$renamed->renameMailbox('Projects', 'Work', '/');
		$renamed = $renamed->toString();

		// the account has filters in the index, so its server has ManageSieve
		$this->actAs('admin');
		$script = new SieveScript();
		$script->applyServerState((int) $this->account->id, 'filters', ScriptIndex::storeContent($filters, 'filters'), true);
		$this->assertTrue($script->save());

		$this->serve(fn() => $this->rename('Projects', 'Work', ['Projects' => 'Work', 'Projects/2026' => 'Work/2026']));
		$this->serveSieve(
			self::sieveCommand('LISTSCRIPTS', "\"filters\" ACTIVE\r\nOK\r\n"),
			self::sieveCommand('GETSCRIPT "filters"', '{' . strlen($filters) . "}\r\n" . $filters . "\r\nOK\r\n"),
			self::sieveCommand("PUTSCRIPT \"filters\" {" . strlen($renamed) . "+}\r\n" . $renamed),
			// the sync of the index
			self::sieveCommand('LISTSCRIPTS', "\"filters\" ACTIVE\r\nOK\r\n"),
			self::sieveCommand('GETSCRIPT "filters"', '{' . strlen($renamed) . "}\r\n" . $renamed . "\r\nOK\r\n"),
		);

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->mailboxes['Projects'] => ['name' => 'Work']]]);
		$this->assertReplayComplete();
		$log = $this->sieveServer->finish();
		$this->sieveServer = null;
		$this->assertStringContainsString('replay complete', $log, $log);

		$this->assertArrayHasKey($this->mailboxes['Projects'], $result['updated']);
		$stored = Blob::findById(SieveScript::findById($script->id)->getBlobId())->getFile()->getContents();
		$this->assertStringContainsString('fileinto "Work";', $stored);
		$this->assertStringContainsString('fileinto "Work/2026";', $stored);
		$this->assertStringContainsString('fileinto "INBOX";', $stored);
	}

	/**
	 * A ManageSieve session with these commands, see {@see sieveCommand()}
	 */
	private function serveSieve(array ...$commands): void
	{
		$this->sieveServer = ReplayServer::forTranscript(array_merge(
			[['S', "\"IMPLEMENTATION\" \"Dovecot Pigeonhole\"\r\n\"SIEVE\" \"fileinto\"\r\n\"SASL\" \"PLAIN\"\r\n\"VERSION\" \"1.0\"\r\nOK \"Ready.\"\r\n"],
				['C', "AUTHENTICATE \"PLAIN\" \"" . base64_encode("\0owner\0imap-secret") . "\"\r\n"], ['S', "OK \"Logged in.\"\r\n"]],
			...$commands,
			...[[['C', "LOGOUT\r\n"], ['S', "OK \"Logout completed.\"\r\n"], ['wait', '']]]
		));
		go()->getDbConnection()->update('em_accounts', ['sieve_port' => $this->sieveServer->port, 'sieve_usetls' => 0], ['id' => $this->account->id])->execute();
	}

	private static function sieveCommand(string $command, string $response = "OK\r\n"): array
	{
		return [['C', $command . "\r\n"], ['S', $response]];
	}

	/**
	 * RENAME doesn't move the subscription on most servers: the subscribed mailboxes are subscribed under their new name,
	 * the others stay unsubscribed, and a server that refuses to unsubscribe the old name doesn't stop the rename
	 */
	public function testRenameKeepsTheSubscriptions(): void
	{
		go()->getDbConnection()->update('email_mailbox', ['isSubscribed' => 0], ['id' => $this->mailboxes['Projects/2026']])->execute();
		$this->serve(fn() => array_merge(
			$this->command('RENAME "Projects" "Work"'),
			$this->command('SUBSCRIBE "Work"'),
			$this->command('UNSUBSCRIBE "Projects"', '', 'NO Mailbox doesn\'t exist'),
		));

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->mailboxes['Projects'] => ['name' => 'Work']]]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->mailboxes['Projects'], $result['updated']);
		$this->assertSame(1, (int) $this->row($this->mailboxes['Projects'])['isSubscribed']);
		$this->assertSame(0, (int) $this->row($this->mailboxes['Projects/2026'])['isSubscribed']);
	}

	public function testMoveToAnotherParent(): void
	{
		$this->serve(fn() => $this->rename('Projects/2026', 'INBOX/2026', ['Projects/2026' => 'INBOX/2026']));

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->mailboxes['Projects/2026'] => ['parentId' => (string) $this->mailboxes['INBOX']]]]);
		$this->assertReplayComplete();
		$this->assertArrayHasKey($this->mailboxes['Projects/2026'], $result['updated']);
		$this->assertSame('INBOX/2026', $this->row($this->mailboxes['Projects/2026'])['imapName']);
		$this->assertSame($this->mailboxes['INBOX'], (int) $this->row($this->mailboxes['Projects/2026'])['parentId']);
	}

	public function testMoveToTheRoot(): void
	{
		$this->serve(fn() => $this->rename('Projects/2026', '2026', ['Projects/2026' => '2026']));

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->mailboxes['Projects/2026'] => ['parentId' => null]]]);
		$this->assertReplayComplete();
		$this->assertArrayHasKey($this->mailboxes['Projects/2026'], $result['updated']);
		$this->assertSame('2026', $this->row($this->mailboxes['Projects/2026'])['imapName']);
		$this->assertNull($this->row($this->mailboxes['Projects/2026'])['parentId']);
	}

	public function testSubscribe(): void
	{
		$this->serve(fn() => $this->command('UNSUBSCRIBE "INBOX"'));

		$this->actAs('writer');
		// a mailbox with a role can't be renamed, but it can be unsubscribed
		$result = $this->set(['update' => [$this->mailboxes['INBOX'] => ['isSubscribed' => false]]]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->mailboxes['INBOX'], $result['updated']);
		$this->assertSame(0, (int) $this->row($this->mailboxes['INBOX'])['isSubscribed']);
	}

	public function testDestroy(): void
	{
		$this->serve(fn() => array_merge(
			$this->command('UNSUBSCRIBE "Projects/2026"'),
			$this->command('DELETE "Projects/2026"'),
		));

		$this->actAs('writer');
		$result = $this->set(['destroy' => [(string) $this->mailboxes['Projects'], (string) $this->mailboxes['Projects/2026'], (string) $this->mailboxes['INBOX']]]);
		$this->assertSetError($result, 'notDestroyed', (string) $this->mailboxes['Projects'], 'mailboxHasChild');
		$this->assertSetError($result, 'notDestroyed', (string) $this->mailboxes['Projects/2026'], 'mailboxHasEmail');
		$this->assertSetError($result, 'notDestroyed', (string) $this->mailboxes['INBOX'], 'forbidden');

		$state = Mailbox::getState();
		$result = $this->set(['destroy' => [(string) $this->mailboxes['Projects/2026']], 'onDestroyRemoveEmails' => true]);
		$this->assertReplayComplete();

		$this->assertSame([(string) $this->mailboxes['Projects/2026']], $result['destroyed']);
		$this->assertSame($state, $result['oldState']);
		$this->assertSame([], $this->row($this->mailboxes['Projects/2026']));
		// it was in no other mailbox
		$this->assertNull(Email::findById($this->emailId));
	}

	public static function invalidChanges(): array
	{
		return [
			'delimiter in name' => [['create' => ['c' => ['name' => 'a/b', 'parentId' => 'Projects']]], 'notCreated', 'c', 'invalidProperties'],
			'wildcard in name' => [['create' => ['c' => ['name' => 'a*', 'parentId' => 'Projects']]], 'notCreated', 'c', 'invalidProperties'],
			'empty name' => [['create' => ['c' => ['name' => ' ', 'parentId' => 'Projects']]], 'notCreated', 'c', 'invalidProperties'],
			'no name' => [['create' => ['c' => ['parentId' => 'Projects']]], 'notCreated', 'c', 'invalidProperties'],
			'existing name' => [['create' => ['c' => ['name' => 'Projects', 'emailAccountId' => 'account']]], 'notCreated', 'c', 'invalidProperties'],
			'unknown property' => [['create' => ['c' => ['name' => 'X', 'color' => 'red', 'emailAccountId' => 'account']]], 'notCreated', 'c', 'invalidProperties'],
			'invalid name' => [['create' => ['c' => ['name' => ['X'], 'emailAccountId' => 'account']]], 'notCreated', 'c', 'invalidProperties'],
			'unknown account' => [['create' => ['c' => ['name' => 'X', 'emailAccountId' => '999999']]], 'notCreated', 'c', 'invalidProperties'],
			'no account' => [['create' => ['c' => ['name' => 'X']]], 'notCreated', 'c', 'invalidProperties'],
			'unknown parent' => [['create' => ['c' => ['name' => 'X', 'parentId' => '#missing']]], 'notCreated', 'c', 'invalidProperties'],
			'rename a role' => [['update' => ['INBOX' => ['name' => 'In']]], 'notUpdated', 'INBOX', 'forbidden'],
			'move into itself' => [['update' => ['Projects' => ['parentId' => 'Projects/2026']]], 'notUpdated', 'Projects', 'invalidProperties'],
			// the permission is checked on the new account, as in defaultSet()
			'other account' => [['update' => ['Projects' => ['emailAccountId' => '999999']]], 'notUpdated', 'Projects', 'forbidden'],
			'unknown property' => [['update' => ['Projects' => ['color' => 'red']]], 'notUpdated', 'Projects', 'invalidProperties'],
			'rename to existing' => [['update' => ['Projects/2026' => ['name' => '2026', 'parentId' => null]]], 'notUpdated', 'Projects/2026', 'invalidProperties'],
		];
	}

	/**
	 * Invalid changes are refused without connecting to the server
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidChanges')]
	public function testInvalidChange(array $params, string $key, string $id, string $type): void
	{
		// a top-level "2026" exists, for "rename to existing"
		$this->addMailbox('2026', '2026', null, null);

		// mailbox names stand for their IDs, "account" for the account ID
		$resolve = fn(string $value) => (string) ($this->mailboxes[$value] ?? ($value === 'account' ? $this->account->id : $value));
		array_walk_recursive($params, function (&$value, $property) use ($resolve) {
			if (in_array($property, ['parentId', 'emailAccountId'], true) && is_string($value)) {
				$value = $resolve($value);
			}
		});
		if (isset($params['update'])) {
			$params['update'] = [$resolve(array_key_first($params['update'])) => reset($params['update'])];
		}

		$this->actAs('writer');
		$result = $this->set($params);
		$this->assertSetError($result, $key, $key === 'notCreated' ? $id : $resolve($id), $type);
	}

	/**
	 * A reader may not change mailboxes, and a stranger doesn't learn that they exist. Nothing connects.
	 */
	public function testPermissions(): void
	{
		$projects = (string) $this->mailboxes['Projects'];
		foreach (['delegate' => ['forbidden', 'forbidden'], 'reader' => ['forbidden', 'forbidden'], 'stranger' => ['invalidProperties', 'notFound']] as $role => [$createError, $error]) {
			$this->actAs($role);
			$result = $this->set([
				'create' => [
					'top' => ['name' => 'X', 'emailAccountId' => (string) $this->account->id],
					'child' => ['name' => 'Y', 'parentId' => $projects],
				],
				'update' => [$projects => ['name' => 'Work']],
				'destroy' => [(string) $this->mailboxes['Projects/2026']],
			]);
			$this->assertSetError($result, 'notCreated', 'top', $createError);
			$this->assertSetError($result, 'notCreated', 'child', $createError);
			$this->assertSetError($result, 'notUpdated', $projects, $error);
			$this->assertSetError($result, 'notDestroyed', (string) $this->mailboxes['Projects/2026'], $error);
		}

		$this->actAs('admin');
		$this->assertSame('Projects', $this->row($this->mailboxes['Projects'])['imapName']);
		$this->assertNotSame([], $this->row($this->mailboxes['Projects/2026']));
	}

	/**
	 * A new mailbox is created in the account of its parent, so the permission is checked there: an emailAccountId of
	 * another account, where the user may change mailboxes, doesn't help. Nothing connects.
	 */
	public function testParentInAnotherAccount(): void
	{
		$this->actAs('admin');
		$other = new \go\modules\community\email\model\EmailAccount();
		$other->setValues([
			'userId' => self::$users['reader']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'reader', 'password' => 'imap-secret',
			'acl' => [self::$users['reader']->getPersonalGroup()->id => \go\modules\community\email\model\EmailAccount::LEVEL_USE],
		]);
		$this->assertTrue($other->save(), $other->getValidationErrorsAsString());

		try {
			// "reader" may only read the account of "Projects"
			$this->actAs('reader');
			$projects = (string) $this->mailboxes['Projects'];
			$result = $this->set(['create' => [
				'other' => ['name' => 'X', 'parentId' => $projects, 'emailAccountId' => (string) $other->id],
				'parent' => ['name' => 'Y', 'parentId' => $projects],
			]]);
			$this->assertSetError($result, 'notCreated', 'other', 'invalidProperties');
			$this->assertSetError($result, 'notCreated', 'parent', 'forbidden');
			$this->assertNull((new Query())->selectSingleValue('id')->from('email_mailbox')->where('name', 'IN', ['X', 'Y'])->single());
		} finally {
			$this->actAs('admin');
			\go\modules\community\email\model\EmailAccount::delete(['id' => $other->id]);
		}
	}

	/**
	 * The index may not have all messages of a mailbox, eg. while it fills: the server is asked before a mailbox is
	 * deleted without onDestroyRemoveEmails
	 */
	public function testDestroyAsksTheServerForMessages(): void
	{
		$this->addMailbox('Projects/Filling', 'Filling', 'Projects', null);
		$this->addMailbox('Projects/Empty', 'Empty', 'Projects', null);
		$this->serve(fn() => array_merge(
			$this->command('STATUS "Projects/Filling" (MESSAGES)', "* STATUS \"Projects/Filling\" (MESSAGES 3)\r\n"),
			$this->command('STATUS "Projects/Empty" (MESSAGES)', "* STATUS \"Projects/Empty\" (MESSAGES 0)\r\n"),
			$this->command('UNSUBSCRIBE "Projects/Empty"'),
			$this->command('DELETE "Projects/Empty"'),
		));

		$this->actAs('writer');
		$result = $this->set(['destroy' => [(string) $this->mailboxes['Projects/Filling'], (string) $this->mailboxes['Projects/Empty']]]);
		$this->assertReplayComplete();

		$this->assertSetError($result, 'notDestroyed', (string) $this->mailboxes['Projects/Filling'], 'mailboxHasEmail');
		$this->assertSame([(string) $this->mailboxes['Projects/Empty']], $result['destroyed']);
		$this->assertNotSame([], $this->row($this->mailboxes['Projects/Filling']));
	}
}
