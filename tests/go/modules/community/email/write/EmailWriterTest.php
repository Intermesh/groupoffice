<?php

namespace go\modules\community\email\write;

use go\base\mail\imap\ReplayServer;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\Mailbox;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Email/set: changes go to the IMAP server first, then to the index
 *
 * The account of the fixture points to a closed port, so a test without {@see serve()} proves that nothing connects.
 */
class EmailWriterTest extends TestCase
{
	use AccountFixtureTrait;

	const GREETING = "* OK IMAP test server ready\r\n";

	private int $inboxId;

	private int $archiveId;

	/**
	 * @var array<string, int> E-mail IDs: "first" (INBOX UID 5), "second" (INBOX UID 6, $seen) and "both" (INBOX UID 7
	 *   and Archive UID 3, $flagged)
	 */
	private array $emails = [];

	private ?ReplayServer $server = null;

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

		$this->inboxId = $this->addMailbox('INBOX', 'inbox');
		$this->archiveId = $this->addMailbox('Archive', 'archive');

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$this->emails['first'] = $index->addMessage($this->inboxId, $this->message(5, []));
		$this->emails['second'] = $index->addMessage($this->inboxId, $this->message(6, ['\Seen']));
		$this->emails['both'] = $index->addMessage($this->inboxId, $this->message(7, ['\Flagged'], 'server-7'));
		$index->addMessage($this->archiveId, $this->message(3, ['\Flagged'], 'server-7'));
		$index->flush();
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->tearDownAccount();
	}

	private function addMailbox(string $name, string $role): int
	{
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => $name, 'imapName' => $name, 'role' => $role,
		])->execute();
		return (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	private function message(int $uid, array $flags, ?string $serverId = null): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = $flags;
		$message->internaldate = new DateTime('2026-12-01 10:00:0' . ($uid % 10));
		$message->size = 100;
		$message->subject = 'Message ' . $uid;
		$message->from = new Address('alice@example.com');
		$message->emailId = $serverId;
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		return $message;
	}

	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	private function select(string $name): array
	{
		return $this->command('SELECT "' . $name . '"', "* 3 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed');
	}

	/**
	 * Let the account connect to a server that plays the transcript after the login
	 *
	 * @param \Closure(): array $commands The commands after the login, see {@see command()}
	 */
	private function serve(\Closure $commands): void
	{
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 UIDPLUS MOVE] Logged in\r\n"]],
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
		return (new EmailController())->set($params)->getArrayCopy();
	}

	private function keywords(string $email): array
	{
		return array_keys((array) Email::findById($this->emails[$email])->getKeywords());
	}

	public function testMarkAsReadIsOneCommandPerMailbox(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 5,7 +FLAGS.SILENT (\Seen)'),
			$this->select('Archive'),
			$this->command('UID STORE 3 +FLAGS.SILENT (\Seen)'),
		));

		$this->actAs('writer');
		$emailState = Email::getState();
		$mailboxState = Mailbox::getState();
		$result = $this->set(['update' => [
			$this->emails['first'] => ['keywords/$seen' => true],
			$this->emails['second'] => ['keywords/$seen' => true],
			$this->emails['both'] => ['keywords/$seen' => true],
		]]);
		$this->assertReplayComplete();

		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		// "second" was read already: nothing to send, but it's updated as asked
		$this->assertSame([$this->emails['first'], $this->emails['second'], $this->emails['both']], array_keys($result['updated']));
		$this->assertSame($emailState, $result['oldState']);
		$this->assertNotSame($result['oldState'], $result['newState']);
		$this->assertSame(Email::getState(), $result['newState']);
		// the unread counts of the mailboxes changed
		$this->assertNotSame($mailboxState, Mailbox::getState());

		$this->assertSame(['$seen'], $this->keywords('first'));
		$this->assertSame(['$flagged', '$seen'], $this->keywords('both'));
	}

	public function testKeywordsAsAWhole(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 7 +FLAGS.SILENT ($label1)'),
			$this->command('UID STORE 7 -FLAGS.SILENT (\Flagged)'),
			$this->select('Archive'),
			$this->command('UID STORE 3 +FLAGS.SILENT ($label1)'),
			$this->command('UID STORE 3 -FLAGS.SILENT (\Flagged)'),
		));

		$this->actAs('writer');
		// keywords are case-insensitive
		$result = $this->set(['update' => [$this->emails['both'] => ['keywords' => ['$Label1' => true]]]]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->emails['both'], $result['updated']);
		$this->assertSame(['$label1'], $this->keywords('both'));
	}

	public function testRefusedCommandGivesAnErrorPerEmail(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 -FLAGS.SILENT (\Seen)', '', 'NO Mailbox is read-only'),
			$this->command('UID STORE 5 +FLAGS.SILENT (\Flagged)'),
		));

		$this->actAs('writer');
		$result = $this->set(['update' => [
			$this->emails['second'] => ['keywords/$seen' => null],
			$this->emails['first'] => ['keywords/$flagged' => true],
		]]);
		$this->assertReplayComplete();

		$this->assertSetError($result, 'notUpdated', (string) $this->emails['second'], 'serverFail');
		$this->assertSame([$this->emails['first']], array_keys($result['updated']));
		$this->assertSame(['$seen'], $this->keywords('second'));
		$this->assertSame(['$flagged'], $this->keywords('first'));
	}

	/**
	 * A user without write permission can't change a message, and a user without read permission doesn't learn that
	 * it exists. Neither connects to the server: the port of the account is closed, which would give "serverFail".
	 */
	public function testPermissions(): void
	{
		foreach (['reader' => 'forbidden', 'stranger' => 'notFound'] as $role => $type) {
			$this->actAs($role);
			$state = Email::getState();
			$result = $this->set(['update' => [$this->emails['first'] => ['keywords/$seen' => true]]]);
			$this->assertSetError($result, 'notUpdated', (string) $this->emails['first'], $type);
			$this->assertNull($result['updated']);
			$this->assertSame($state, $result['newState']);
		}

		$this->actAs('writer');
		$result = $this->set(['update' => ['999999999' => ['keywords/$seen' => true], 'abc' => ['keywords/$seen' => true]]]);
		$this->assertSetError($result, 'notUpdated', '999999999', 'notFound');
		$this->assertSetError($result, 'notUpdated', 'abc', 'notFound');

		$this->actAs('admin');
		$this->assertSame([], $this->keywords('first'));
	}

	public static function invalidPatches(): array
	{
		return [
			'subject' => [['subject' => 'Changed'], 'subject'],
			'receivedAt' => [['receivedAt' => '2026-01-01T00:00:00Z'], 'receivedAt'],
			'space in keyword' => [['keywords/a b' => true], 'keywords/a b'],
			'special character' => [['keywords/a(b' => true], 'keywords/a(b'],
			'false' => [['keywords/$seen' => false], 'keywords/$seen'],
			'not an object' => [['keywords' => '$seen'], 'keywords'],
			'value of keywords' => [['keywords' => ['$seen' => 1]], 'keywords'],
		];
	}

	/**
	 * Only keywords can be changed, and only to valid IMAP flags. Nothing connects.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidPatches')]
	public function testInvalidPatch(array $patch, string $property): void
	{
		$this->actAs('writer');
		$result = $this->set(['update' => [$this->emails['first'] => $patch]]);
		$this->assertSetError($result, 'notUpdated', (string) $this->emails['first'], 'invalidProperties');
		$this->assertSame([$property], $result['notUpdated'][$this->emails['first']]->properties);
	}
}
