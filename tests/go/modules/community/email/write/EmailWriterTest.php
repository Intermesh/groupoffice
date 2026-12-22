<?php

namespace go\modules\community\email\write;

use go\base\mail\imap\ReplayServer;
use go\core\fs\Blob;
use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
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
		// a requested sync would run when the tests end, for an account that is gone
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		$this->server?->stop();
		$this->tearDownAccount();
	}

	private function addMailbox(string $name, ?string $role): int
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
	private function serve(\Closure $commands, string $capabilities = 'IMAP4rev1 UIDPLUS MOVE'): void
	{
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY $capabilities] Logged in\r\n"]],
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

	private function setUnread(int $mailboxId, int $count): void
	{
		go()->getDbConnection()->update('email_mailbox', ['unreadEmails' => $count], ['id' => $mailboxId])->execute();
	}

	private function unread(int $mailboxId): int
	{
		return (int) go()->getDbConnection()->selectSingleValue('unreadEmails')->from('email_mailbox')->where('id', '=', $mailboxId)->single();
	}

	public function testMarkAsReadIsOneCommandPerMailbox(): void
	{
		// as the sync set them from the server
		$this->setUnread($this->inboxId, 2);
		$this->setUnread($this->archiveId, 1);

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
		// the unread counts of the mailboxes changed, before the next sync reads them from the server
		$this->assertNotSame($mailboxState, Mailbox::getState());
		$this->assertSame([0, 0], [$this->unread($this->inboxId), $this->unread($this->archiveId)], '"second" was read already');

		$this->assertSame(['$seen'], $this->keywords('first'));
		$this->assertSame(['$flagged', '$seen'], $this->keywords('both'));
	}

	public function testMarkAsUnreadCountsInEveryMailbox(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 -FLAGS.SILENT (\Seen)'),
		));

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->emails['second'] => ['keywords/$seen' => null]]]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->emails['second'], $result['updated']);
		$this->assertSame([1, 0], [$this->unread($this->inboxId), $this->unread($this->archiveId)]);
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
		$this->assertSame(0, $this->unread($this->inboxId), 'not unread: the server refused');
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

	/**
	 * @return array<int, int> UID by mailbox ID
	 */
	private function locations(string $email): array
	{
		return array_map('intval', (new \go\core\db\Query())->select('mailboxId, uid')->from('email_map')
			->where('emailId', '=', $this->emails[$email])->orderBy(['mailboxId' => 'ASC'])
			->fetchMode(\PDO::FETCH_KEY_PAIR)->all());
	}

	public function testMoveKeepsTheEmailId(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 5:6 "Archive"', "* OK [COPYUID 1 5:6 10:11] Moved\r\n* 1 EXPUNGE\r\n* 1 EXPUNGE\r\n"),
		));

		$this->actAs('writer');
		$mailboxState = Mailbox::getState();
		$result = $this->set(['update' => [
			$this->emails['first'] => ['mailboxIds' => [$this->archiveId => true]],
			$this->emails['second'] => ['mailboxIds/' . $this->inboxId => null, 'mailboxIds/' . $this->archiveId => true],
		]]);
		$this->assertReplayComplete();

		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->assertCount(2, $result['updated']);
		$this->assertSame([$this->archiveId => 10], $this->locations('first'));
		$this->assertSame([$this->archiveId => 11], $this->locations('second'));
		$this->assertSame([(string) $this->archiveId => true], (array) Email::findById($this->emails['first'])->getMailboxIds());
		$this->assertNotSame($mailboxState, Mailbox::getState());
	}

	/**
	 * Copies come first and expunges last, with UID EXPUNGE only of the messages that leave the mailbox
	 */
	public function testCopyAndExpunge(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID COPY 5 "Archive"', '', 'OK [COPYUID 1 5 12] Copy completed'),
			$this->command('UID STORE 7 +FLAGS.SILENT (\Deleted)'),
			$this->command('UID EXPUNGE 7', "* 3 EXPUNGE\r\n"),
		));

		$this->actAs('writer');
		$state = Email::getState();
		$result = $this->set(['update' => [
			$this->emails['first'] => ['mailboxIds/' . $this->archiveId => true],
			$this->emails['both'] => ['mailboxIds/' . $this->inboxId => null],
		]]);
		$this->assertReplayComplete();
		// the changes are written after the old state is taken, so a client misses none of them
		$this->assertSame($state, $result['oldState']);
		$this->assertNotSame($state, $result['newState']);

		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->assertSame([$this->inboxId => 5, $this->archiveId => 12], $this->locations('first'));
		$this->assertSame([$this->archiveId => 3], $this->locations('both'));
	}

	/**
	 * Without COPYUID the old UID leaves the index and a sync is requested, which indexes the message in its new mailbox
	 */
	public function testMoveWithoutNewUids(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 5 "Archive"', "* 1 EXPUNGE\r\n"),
		));
		// a new account with a password has a row already
		go()->getDbConnection()->delete('email_account_sync', ['emailAccountId' => $this->account->id])->execute();
		go()->getDbConnection()->insert('email_account_sync', ['emailAccountId' => $this->account->id, 'status' => 'ok'])->execute();

		$this->actAs('writer');
		self::chooseClient('writer', 'email');
		$state = Email::getState();
		$result = $this->set(['update' => [$this->emails['first'] => ['mailboxIds' => [$this->archiveId => true]]]]);
		self::chooseClient('writer', 'legacy');
		$this->assertReplayComplete();

		$this->assertSame($state, $result['oldState']);
		$this->assertNotSame($state, $result['newState']);
		$this->assertArrayHasKey($this->emails['first'], $result['updated']);
		$this->assertNull(Email::findById($this->emails['first']));
		$this->assertCount(1, (new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->getValue(PostResponseProcessor::get()));
	}

	/**
	 * When the move fails, the message isn't expunged from its other mailbox either: it stays where it was
	 */
	public function testFailedMoveDoesntExpunge(): void
	{
		$workId = $this->addMailbox('Work', null);
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 7 "Work"', '', 'NO [OVERQUOTA] Quota exceeded'),
		));

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->emails['both'] => ['mailboxIds' => [$workId => true]]]]);
		$this->assertReplayComplete();

		$this->assertSetError($result, 'notUpdated', (string) $this->emails['both'], 'serverFail');
		$this->assertSame([$this->inboxId => 7, $this->archiveId => 3], $this->locations('both'));
	}

	public function testInvalidMailboxes(): void
	{
		$this->actAs('admin');
		$other = new \go\modules\community\email\model\EmailAccount();
		$other->setValues(['userId' => self::$users['writer']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'x', 'password' => 'x',
			'smtpHost' => '127.0.0.1', 'smtpPort' => 1]);
		$this->assertTrue($other->save(), $other->getValidationErrorsAsString());
		go()->getDbConnection()->insert('email_mailbox', ['emailAccountId' => $other->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox'])->execute();
		$otherMailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		$noSelectId = $this->addMailbox('Folders', null);
		go()->getDbConnection()->update('email_mailbox', ['noSelect' => 1], ['id' => $noSelectId])->execute();

		try {
			$this->actAs('writer');
			foreach ([
				['mailboxIds' => [$otherMailboxId => true]],
				['mailboxIds/' . $otherMailboxId => true],
				['mailboxIds' => [$noSelectId => true]],
				['mailboxIds' => []],
				['mailboxIds/' . $this->inboxId => null],
				['mailboxIds' => ['abc' => true]],
				['mailboxIds/' . $this->archiveId => false],
			] as $patch) {
				$result = $this->set(['update' => [$this->emails['first'] => $patch]]);
				$this->assertSetError($result, 'notUpdated', (string) $this->emails['first'], 'invalidProperties');
			}

			$this->actAs('reader');
			$result = $this->set(['update' => [$this->emails['first'] => ['mailboxIds' => [$this->archiveId => true]]]]);
			$this->assertSetError($result, 'notUpdated', (string) $this->emails['first'], 'forbidden');
		} finally {
			$this->actAs('admin');
			\go\modules\community\email\model\EmailAccount::delete(['id' => $other->id]);
		}
		$this->assertSame([$this->inboxId => 5], $this->locations('first'));
	}

	public function testDestroyExpungesFromEveryMailbox(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 7 +FLAGS.SILENT (\Deleted)'),
			$this->command('UID EXPUNGE 7', "* 3 EXPUNGE\r\n"),
			$this->select('Archive'),
			$this->command('UID STORE 3 +FLAGS.SILENT (\Deleted)'),
			$this->command('UID EXPUNGE 3', "* 1 EXPUNGE\r\n"),
		));

		$this->actAs('writer');
		$state = Email::getState();
		$result = $this->set(['destroy' => [(string) $this->emails['both']]]);
		$this->assertReplayComplete();
		$this->assertSame($state, $result['oldState']);

		$this->assertSame([(string) $this->emails['both']], $result['destroyed']);
		$this->assertNull($result['notDestroyed']);
		$this->assertNull(Email::findById($this->emails['both']));
		$this->assertNotSame($result['oldState'], $result['newState']);
	}

	/**
	 * Gmail: an expunge from a label only removes the label, so the message goes to the trash and is expunged there
	 */
	public function testDestroyOnGmailGoesThroughTheTrash(): void
	{
		$trashId = $this->addMailbox('[Gmail]/Trash', 'trash');
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 5,7 "[Gmail]/Trash"', "* OK [COPYUID 9 5,7 40:41] Moved\r\n* 1 EXPUNGE\r\n* 2 EXPUNGE\r\n"),
			$this->select('[Gmail]/Trash'),
			$this->command('UID STORE 40:41 +FLAGS.SILENT (\Deleted)'),
			$this->command('UID EXPUNGE 40:41', "* 1 EXPUNGE\r\n* 1 EXPUNGE\r\n"),
		), 'IMAP4rev1 UIDPLUS MOVE X-GM-EXT-1');

		$this->actAs('writer');
		$result = $this->set(['destroy' => [(string) $this->emails['first'], (string) $this->emails['both']]]);
		$this->assertReplayComplete();

		$this->assertSame([(string) $this->emails['first'], (string) $this->emails['both']], $result['destroyed']);
		$this->assertNull(Email::findById($this->emails['first']));
		// also gone from the Archive label
		$this->assertNull(Email::findById($this->emails['both']));
		$this->assertSame(0, (int) (new \go\core\db\Query())->selectSingleValue('COUNT(*)')->from('email_map')->where('mailboxId', '=', $trashId)->single());
	}

	public function testDestroyRefused(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 5 +FLAGS.SILENT (\Deleted)', '', 'NO Permission denied'),
		));

		$this->actAs('writer');
		$result = $this->set(['destroy' => [(string) $this->emails['first']]]);
		$this->assertReplayComplete();

		$this->assertSetError($result, 'notDestroyed', (string) $this->emails['first'], 'serverFail');
		$this->assertNotNull(Email::findById($this->emails['first']));
	}

	/**
	 * Without UIDPLUS a plain EXPUNGE would remove the messages that other clients marked as deleted: nothing is sent
	 */
	public function testDestroyWithoutUidPlus(): void
	{
		$this->serve(fn() => [], 'IMAP4rev1');

		$this->actAs('writer');
		$result = $this->set(['destroy' => [(string) $this->emails['first']]]);
		$this->assertReplayComplete();

		$this->assertSetError($result, 'notDestroyed', (string) $this->emails['first'], 'serverFail');
	}

	public function testDestroyPermissions(): void
	{
		foreach (['reader' => 'forbidden', 'stranger' => 'notFound'] as $role => $type) {
			$this->actAs($role);
			$result = $this->set(['destroy' => [(string) $this->emails['first']]]);
			$this->assertSetError($result, 'notDestroyed', (string) $this->emails['first'], $type);
			$this->assertNull($result['destroyed']);
		}
		$this->actAs('admin');
		$this->assertNotNull(Email::findById($this->emails['first']));
	}

	/**
	 * Gmail keeps every message in "All Mail": a client that replaces mailboxIds with the new mailbox moves the message,
	 * it doesn't expunge it from "All Mail"
	 */
	public function testMoveLeavesAllMail(): void
	{
		$allMailId = $this->addMailbox('[Gmail]/All Mail', 'all');
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$this->emails['gmail'] = $index->addMessage($this->inboxId, $this->message(8, [], 'gmail-8'));
		$index->addMessage($allMailId, $this->message(20, [], 'gmail-8'));
		$index->flush();

		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 8 "Archive"', "* OK [COPYUID 1 8 30] Moved\r\n* 4 EXPUNGE\r\n"),
		), 'IMAP4rev1 UIDPLUS MOVE X-GM-EXT-1');

		$this->actAs('writer');
		$result = $this->set(['update' => [$this->emails['gmail'] => ['mailboxIds' => [$this->archiveId => true]]]]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->emails['gmail'], $result['updated']);
		$this->assertSame([$this->archiveId => 30, $allMailId => 20], $this->locations('gmail'));
	}

	const IMPORT_SOURCE = "Subject: Imported\r\nFrom: bob@example.com\r\nMessage-ID: <imported@example.com>\r\n\r\nHello\r\n";

	/**
	 * The blob of {@see IMPORT_SOURCE}, uploaded by the writer, who may read it then, like a client that uploads it
	 */
	private function importBlob(): Blob
	{
		$this->actAs('writer');
		$blob = Blob::fromString(self::IMPORT_SOURCE);
		$blob->name = 'imported.eml';
		$blob->type = 'message/rfc822';
		$this->assertTrue($blob->save());
		return $blob;
	}

	/**
	 * The commands of the APPEND of a message, {@see IMPORT_SOURCE} by default, and the FETCH of the new message, UID 9
	 *
	 * The FETCH gives the headers of {@see IMPORT_SOURCE}, so the new message has the subject "Imported".
	 */
	private function append(string $flags, string $date, string $source = self::IMPORT_SOURCE): array
	{
		$tag = 'A' . ++$this->tag;
		$headers = "Subject: Imported\r\nFrom: bob@example.com\r\nMessage-ID: <imported@example.com>\r\n\r\n";
		return array_merge(
			[['C', "$tag APPEND \"INBOX\" ($flags) \"$date\" {" . strlen($source) . "}\r\n"], ['S', "+ Ready for literal data\r\n"],
				['C', $source . "\r\n"], ['S', "$tag OK [APPENDUID 1 9] Append completed.\r\n"]],
			$this->command('UID FETCH 9 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)])',
				"* 4 FETCH (UID 9 FLAGS ($flags) INTERNALDATE \"$date\" RFC822.SIZE " . strlen($source) .
				" BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 7 1 NIL NIL NIL NIL)" .
				" BODY[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)] {" . strlen($headers) . "}\r\n" . $headers . ")\r\n"),
		);
	}

	public function testImport(): void
	{
		$blob = $this->importBlob();
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->append('\\Seen', '01-Dec-2026 09:30:00 +0000'),
		));

		$this->actAs('writer');
		$state = Email::getState();
		$result = (new EmailController())->import(['emails' => ['new' => [
			'blobId' => $blob->id,
			'mailboxIds' => [$this->inboxId => true],
			'keywords' => ['$seen' => true],
			// with fractions, as JavaScript's toISOString() gives
			'receivedAt' => '2026-12-01T09:30:00.123Z',
		]]])->getArrayCopy();
		$this->assertReplayComplete();

		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$this->assertSame($state, $result['oldState']);
		$this->assertNotSame($state, $result['newState']);

		$created = $result['created']['new'];
		$email = Email::findById($created['id']);
		$this->assertSame('Imported', $email->subject);
		$this->assertSame('community-email-message-' . $created['id'], $created['blobId']);
		$this->assertSame((string) $email->threadId, $created['threadId']);
		$this->assertSame(strlen(self::IMPORT_SOURCE), $created['size']);
		$this->assertSame([(string) $this->inboxId => true], (array) $email->getMailboxIds());
		$this->assertSame(['$seen'], array_keys((array) $email->getKeywords()));
		Blob::delete(['id' => $blob->id]);
	}

	/**
	 * Email/set create makes the source of a draft and adds it like Email/import does
	 */
	public function testCreateDraft(): void
	{
		$draft = [
			'from' => [['name' => 'Writer', 'email' => 'writer@example.com']],
			'to' => [['email' => 'bob@example.com']],
			'bcc' => [['email' => 'hidden@example.com']],
			'subject' => 'Draft',
			'sentAt' => '2026-12-01T10:30:00+01:00',
			'messageId' => ['draft@example.com'],
			'textBody' => [['partId' => 't', 'type' => 'text/plain']],
			'bodyValues' => ['t' => ['value' => 'Hello Bob']],
		];
		// the same properties give the same source
		$expected = DraftBuilder::build($draft);
		$source = $expected->getFile()->getContents();
		Blob::delete(['id' => $expected->id]);
		$this->assertStringContainsString("Bcc: hidden@example.com\r\n", $source);

		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->append('\\Seen \\Draft', '01-Dec-2026 09:30:00 +0000', $source),
		));

		$this->actAs('user');
		$result = $this->set(['create' => ['d1' => $draft + [
			'mailboxIds' => [$this->inboxId => true],
			'keywords' => ['$seen' => true, '$draft' => true],
			'receivedAt' => '2026-12-01T09:30:00Z',
		]]]);
		$this->assertReplayComplete();

		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$this->assertNotSame($result['oldState'], $result['newState']);
		$email = Email::findById($result['created']['d1']['id']);
		$this->assertSame([(string) $this->inboxId => true], (array) $email->getMailboxIds());
		$this->assertSame(['$draft', '$seen'], array_keys((array) $email->getKeywords()));
	}

	/**
	 * Only "Use account" may create a message, an invalid one is refused, and neither connects
	 */
	public function testCreatePermissionsAndInvalidDraft(): void
	{
		$draft = [
			'from' => [['email' => 'writer@example.com']],
			'mailboxIds' => [$this->inboxId => true],
			'keywords' => ['$draft' => true],
		];

		$this->actAs('delegate');
		$this->assertSetError($this->set(['create' => ['d1' => $draft]]), 'notCreated', 'd1', 'forbidden');

		$this->actAs('stranger');
		$result = $this->set(['create' => ['d1' => $draft]]);
		$this->assertSetError($result, 'notCreated', 'd1', 'invalidProperties');
		$this->assertSame(['mailboxIds'], $result['notCreated']['d1']->properties);

		$this->actAs('user');
		$result = $this->set(['create' => ['d1' => ['subject' => "Hi\r\nBcc: evil@example.com", 'bodyStructure' => []] + $draft]]);
		$this->assertSetError($result, 'notCreated', 'd1', 'invalidProperties');
		$this->assertSame(['bodyStructure'], $result['notCreated']['d1']->properties);
	}

	/**
	 * Without UIDPLUS the new message can't be found, so it isn't added; a message that is too large isn't sent
	 */
	public function testImportNeedsUidPlusAndAcceptableSize(): void
	{
		$blob = $this->importBlob();
		$params = ['emails' => ['new' => ['blobId' => $blob->id, 'mailboxIds' => [$this->inboxId => true]]]];
		$this->actAs('writer');

		$this->serve(fn() => [], 'IMAP4rev1');
		$result = (new EmailController())->import($params)->getArrayCopy();
		$this->assertReplayComplete();
		$this->assertSetError($result, 'notCreated', 'new', 'serverFail');

		$this->serve(fn() => [], 'IMAP4rev1 UIDPLUS APPENDLIMIT=10');
		$result = (new EmailController())->import($params)->getArrayCopy();
		$this->assertReplayComplete();
		$this->assertSetError($result, 'notCreated', 'new', 'tooLarge');
		Blob::delete(['id' => $blob->id]);
	}

	public static function invalidImports(): array
	{
		return [
			'unknown blob' => [['blobId' => 'ffffffffffffffffffffffffffffffffffffffff'], 'blobId'],
			'no blob' => [['blobId' => null], 'blobId'],
			'no mailbox' => [['mailboxIds' => []], 'mailboxIds'],
			'unknown mailbox' => [['mailboxIds' => [999999999 => true]], 'mailboxIds'],
			'false in mailboxIds' => [['mailboxIds' => ['{inbox}' => false]], 'mailboxIds'],
			'invalid keyword' => [['keywords' => ['a b' => true]], 'keywords'],
			'invalid date' => [['receivedAt' => '1 December 2026'], 'receivedAt'],
			'date without Z' => [['receivedAt' => '2026-12-01T09:30:00'], 'receivedAt'],
			'unknown property' => [['subject' => 'Hi'], 'subject'],
		];
	}

	/**
	 * Invalid imports are refused without connecting
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidImports')]
	public function testInvalidImport(array $import, string $property): void
	{
		$blob = $this->importBlob();
		$import += ['blobId' => $blob->id, 'mailboxIds' => ['{inbox}' => true]];
		if (is_array($import['mailboxIds']) && isset($import['mailboxIds']['{inbox}'])) {
			$import['mailboxIds'] = [$this->inboxId => $import['mailboxIds']['{inbox}']];
		}

		$this->actAs('writer');
		$result = (new EmailController())->import(['emails' => ['new' => $import]])->getArrayCopy();
		$this->assertSetError($result, 'notCreated', 'new', 'invalidProperties');
		$this->assertSame([$property], $result['notCreated']['new']->properties);
		Blob::delete(['id' => $blob->id]);
	}

	/**
	 * A blob that another user uploaded isn't imported: knowing its ID isn't enough to read it. Nothing connects.
	 */
	public function testImportOnlyAReadableBlob(): void
	{
		// another message than the other tests, so the writer has no grant from uploading it
		$this->actAs('stranger');
		$blob = Blob::fromString(str_replace('Subject: Imported', 'Subject: ' . uniqid('Not yours'), self::IMPORT_SOURCE));
		$blob->name = 'other.eml';
		$blob->type = 'message/rfc822';
		$this->assertTrue($blob->save());

		$this->actAs('writer');
		try {
			$result = (new EmailController())->import(['emails' => ['new' => ['blobId' => $blob->id, 'mailboxIds' => [$this->inboxId => true]]]])->getArrayCopy();
			$this->assertSetError($result, 'notCreated', 'new', 'invalidProperties');
			$this->assertSame(['blobId'], $result['notCreated']['new']->properties);
		} finally {
			Blob::delete(['id' => $blob->id]);
		}
	}

	/**
	 * A reader may not import, a stranger doesn't learn that the mailbox exists, and a stranger can't import a message
	 * of an account they can't read by its blob ID into their own account. Nothing connects.
	 */
	public function testImportPermissions(): void
	{
		$blob = $this->importBlob();
		$import = ['blobId' => $blob->id, 'mailboxIds' => [$this->inboxId => true]];

		$this->actAs('reader');
		$this->assertSetError((new EmailController())->import(['emails' => ['new' => $import]])->getArrayCopy(), 'notCreated', 'new', 'forbidden');
		// a routed blob ID would connect to the server of the message: the permission is checked first
		$this->assertSetError((new EmailController())->import(['emails' => ['new' => ['blobId' => 'community-email-message-' . $this->emails['first']] + $import]])->getArrayCopy(), 'notCreated', 'new', 'forbidden');

		$this->actAs('stranger');
		$result = (new EmailController())->import(['emails' => ['new' => $import]])->getArrayCopy();
		$this->assertSetError($result, 'notCreated', 'new', 'invalidProperties');
		$this->assertSame(['mailboxIds'], $result['notCreated']['new']->properties);

		// the stranger's own account
		$account = new EmailAccount();
		$account->setValues(['userId' => self::$users['stranger']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'stranger',
			'password' => 'secret', 'smtpHost' => '127.0.0.1', 'smtpPort' => 1]);
		$this->assertTrue($account->save(), $account->getValidationErrorsAsString());
		try {
			go()->getDbConnection()->insert('email_mailbox', ['emailAccountId' => $account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox'])->execute();
			$strangerInbox = (int) go()->getDbConnection()->getPDO()->lastInsertId();

			$result = (new EmailController())->import(['emails' => ['new' => [
				'blobId' => 'community-email-message-' . $this->emails['first'],
				'mailboxIds' => [$strangerInbox => true],
			]]])->getArrayCopy();
			$this->assertSetError($result, 'notCreated', 'new', 'invalidProperties');
			$this->assertSame(['blobId'], $result['notCreated']['new']->properties);
		} finally {
			$this->actAs('admin');
			EmailAccount::delete(['id' => $account->id]);
			Blob::delete(['id' => $blob->id]);
		}
	}

	/**
	 * "Delegated" may flag and mark as read, as in the old e-mail module, but not mark as unread, move or delete. The
	 * refused changes don't connect.
	 */
	public function testDelegateMayOnlyFlagAndMarkAsRead(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 5 +FLAGS.SILENT (\\Flagged \\Seen)'),
		));

		$this->actAs('delegate');
		$result = $this->set([
			'update' => [
				$this->emails['first'] => ['keywords/$seen' => true, 'keywords/$flagged' => true],
				$this->emails['second'] => ['keywords/$seen' => null],
				$this->emails['both'] => ['mailboxIds' => [$this->archiveId => true]],
			],
			'destroy' => [(string) $this->emails['both']],
		]);
		$this->assertReplayComplete();

		$this->assertArrayHasKey($this->emails['first'], $result['updated']);
		$this->assertSetError($result, 'notUpdated', (string) $this->emails['second'], 'forbidden');
		$this->assertSetError($result, 'notUpdated', (string) $this->emails['both'], 'forbidden');
		$this->assertSetError($result, 'notDestroyed', (string) $this->emails['both'], 'forbidden');

		$rights = Mailbox::findById($this->inboxId)->getMyRights();
		$this->assertTrue($rights['maySetKeywords']);
		$this->assertFalse($rights['mayRemoveItems']);
		$this->assertFalse($rights['maySubmit']);
	}

	/**
	 * "Use account" may move and mark as unread, as in the old e-mail module
	 */
	public function testUserMayMoveAndMarkAsUnread(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 -FLAGS.SILENT (\\Seen)'),
			$this->command('UID MOVE 5 "Archive"', "* OK [COPYUID 1 5 20] Moved\r\n* 1 EXPUNGE\r\n"),
		));

		$this->actAs('user');
		$result = $this->set(['update' => [
			$this->emails['second'] => ['keywords/$seen' => null],
			$this->emails['first'] => ['mailboxIds' => [$this->archiveId => true]],
		]]);
		$this->assertReplayComplete();

		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->assertSame([], $this->keywords('second'));
		$this->assertTrue(Mailbox::findById($this->inboxId)->getMyRights()['maySubmit']);
	}
}
