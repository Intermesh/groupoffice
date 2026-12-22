<?php

namespace go\modules\community\email\sync;

use go\base\mail\imap\ReplayServer;
use go\core\db\Query;
use go\core\imap\LoginRefusedException;
use go\modules\community\oauth2client\model\Oauth2Client;
use go\core\model\Alert;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Mailbox;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The sync of an account against IMAP servers that follow transcripts written by hand: one like Dovecot, with QRESYNC
 * and LIST-STATUS, and one like Gmail, with CONDSTORE and its own message and thread IDs
 *
 * The account logs in with its own settings on the replay server, so a refused login goes the real way.
 */
class AccountSyncTest extends TestCase
{
	use AccountFixtureTrait;
	use \go\modules\business\ModuleTablesTrait;

	const GREETING = "* OK IMAP test server ready\r\n";

	const DOVECOT_CAPABILITIES = 'IMAP4rev1 ENABLE CONDSTORE QRESYNC LIST-EXTENDED LIST-STATUS SPECIAL-USE UIDPLUS';

	const GMAIL_CAPABILITIES = 'IMAP4rev1 ENABLE CONDSTORE ESEARCH LIST-EXTENDED SPECIAL-USE UIDPLUS X-GM-EXT-1';

	const HEADER_FIELDS = 'BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)]';

	const FETCH = 'FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE MODSEQ ' . self::HEADER_FIELDS;

	const GMAIL_FETCH = 'FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE MODSEQ X-GM-MSGID X-GM-THRID ' . self::HEADER_FIELDS;

	const DOVECOT_LIST = 'LIST "" "*" RETURN (SUBSCRIBED SPECIAL-USE STATUS (MESSAGES UNSEEN UIDNEXT UIDVALIDITY HIGHESTMODSEQ))';

	/**
	 * The tag of the last command of the transcript
	 */
	private int $tag = 1;

	private ?ReplayServer $server = null;

	private static ?int $oauthClientId = null;

	public static function setUpBeforeClass(): void
	{
		try {
			// the OAuth2 tokens of accounts, when the module isn't installed
			self::installModuleTables('community', 'oauth2client', go()->getEnvironment()->getInstallPath() . '/go/modules/community/oauth2client/install/install.sql');
			self::setUpUsers();

			go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
			$client = new Oauth2Client();
			$client->setValues([
				'name' => uniqid('client'),
				'defaultClientId' => 1, // Google
				'clientId' => 'client-id',
				'clientSecret' => 'client-secret',
				'projectId' => 'project'
			]);
			if (!$client->save()) {
				throw new \Exception($client->getValidationErrorsAsString());
			}
			self::$oauthClientId = (int) $client->id;
			go()->setAuthState(self::$authState);
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$oauthClientId)) {
			go()->getDbConnection()->delete('oauth2client_oauth2client', ['id' => self::$oauthClientId])->execute();
			self::$oauthClientId = null;
		}
		self::tearDownUsers();
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->tearDownAccount();
	}

	/**
	 * The next command and its response
	 */
	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	/**
	 * Sync the account against a server that plays the transcript after the login
	 *
	 * @param \Closure(): array $transcript Returns the commands after the login, see {@see command()}
	 */
	private function sync(\Closure $transcript, string $capabilities = self::DOVECOT_CAPABILITIES, float $timeLimit = 60, int $batchSize = 100, ?string $loginStatus = null, string $password = 'imap-secret', ?\Closure $configure = null): bool
	{
		$this->tag = 1;
		$entries = array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"$password\"\r\n"], ['S', "A1 " . ($loginStatus ?? "OK [CAPABILITY $capabilities] Logged in") . "\r\n"]],
			$transcript()
		);
		$this->server = ReplayServer::forTranscript($entries);

		// the account connects to the replay server with its own settings
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
		$account = EmailAccount::findById($this->account->id);

		$this->actAs('admin');
		$sync = new AccountSync($account, null, $batchSize);
		if ($configure) {
			$configure($sync);
		}
		$complete = $sync->run($timeLimit);

		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
		return $complete;
	}

	/**
	 * The FETCH of the start of the text of messages, for their previews, see {@see PreviewReader}
	 */
	private function previews(string $uids): array
	{
		$untagged = '';
		foreach (explode(',', $uids) as $i => $uid) {
			$text = "Preview of $uid";
			$untagged .= '* ' . ($i + 1) . " FETCH (UID $uid BODY[1]<0> {" . strlen($text) . "}\r\n$text)\r\n";
		}
		return $this->command("UID FETCH $uids (BODY.PEEK[1]<0.2048>)", $untagged);
	}

	/**
	 * @param string $day The day it was received, recent by default: the first sync reads the previews of the last days
	 */
	private static function fetch(int $seq, int $uid, string $flags, int $modSeq, string $headers, string $ids = '', string $day = '-1 day'): string
	{
		$headers = str_replace("\n", "\r\n", trim($headers)) . "\r\n\r\n";
		$date = date('d-M-Y', strtotime($day));
		return "* $seq FETCH (UID $uid FLAGS ($flags) INTERNALDATE \"$date 10:0$seq:00 +0000\" RFC822.SIZE 100 " .
			"BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 10 1 NIL NIL NIL NIL) MODSEQ ($modSeq) $ids" .
			"BODY[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)] {" . strlen($headers) . "}\r\n" .
			$headers . ")\r\n";
	}

	private static function dovecotList(string $inboxStatus, string $trashStatus = "MESSAGES 0 UNSEEN 0 UIDNEXT 1 UIDVALIDITY 101 HIGHESTMODSEQ 1"): string
	{
		return "* LIST (\\Subscribed) \"/\" INBOX\r\n* STATUS INBOX ($inboxStatus)\r\n" .
			"* LIST (\\Subscribed \\Trash) \"/\" Trash\r\n* STATUS Trash ($trashStatus)\r\n";
	}

	/**
	 * The first sync of the Dovecot-like server: two messages in the INBOX and an empty Trash
	 */
	private function firstDovecotSync(float $timeLimit = 60, int $batchSize = 100, string $password = 'imap-secret'): bool
	{
		return $this->sync(function () use ($batchSize) {
			$commands = array_merge(
				$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
				$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 1 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10")),
				$this->command('SELECT "INBOX"', "* 2 EXISTS\r\n* OK [UIDVALIDITY 100] Ok\r\n* OK [UIDNEXT 3] Ok\r\n* OK [HIGHESTMODSEQ 10] Ok\r\n", 'OK [READ-WRITE] Select completed'),
				$this->command('UID SEARCH ALL', "* SEARCH 1 2\r\n"),
			);
			$second = self::fetch(2, 2, '', 10, "Subject: Re: Hello\nFrom: Bob <bob@example.com>\nMessage-ID: <m2@x>\nIn-Reply-To: <m1@x>\nX-Forwarded-Message-Id: <f1@x>");
			$first = self::fetch(1, 1, '\\Seen', 9, "Subject: Hello\nFrom: Alice <alice@example.com>\nTo: owner@example.com\nMessage-ID: <m1@x>");
			if ($batchSize === 1) {
				// newest first, and the time is up after the first batch
				return array_merge($commands, $this->command('UID FETCH 2 (' . self::FETCH . ')', $second), $this->previews('2'));
			}
			return array_merge(
				$commands,
				$this->command('UID FETCH 2,1 (' . self::FETCH . ')', $second . $first),
				$this->previews('2,1'),
				$this->command('SELECT "Trash"', "* 0 EXISTS\r\n* OK [UIDVALIDITY 101] Ok\r\n* OK [UIDNEXT 1] Ok\r\n* OK [HIGHESTMODSEQ 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			);
		}, timeLimit: $timeLimit, batchSize: $batchSize, password: $password);
	}

	private function mailbox(string $imapName): array
	{
		return (new Query())->select('*')->from('email_mailbox')
			->where(['emailAccountId' => $this->account->id, 'imapName' => $imapName])->fetchMode(\PDO::FETCH_ASSOC)->single() ?: [];
	}

	/**
	 * @return array<int, array{subject: string, keywords: string, threadId: int}> By UID
	 */
	private function emails(string $imapName): array
	{
		$rows = (new Query())
			->select('m.uid, e.subject, e.threadId, GROUP_CONCAT(k.keyword ORDER BY k.keyword) AS keywords')
			->from('email_map', 'm')
			->join('email_email', 'e', 'e.id = m.emailId')
			->join('email_keyword', 'k', 'k.emailId = e.id', 'LEFT')
			->where('m.mailboxId', '=', $this->mailbox($imapName)['id'] ?? 0)
			->groupBy(['m.uid'])
			->orderBy(['m.uid' => 'ASC'])
			->fetchMode(\PDO::FETCH_ASSOC)
			->all();
		$emails = [];
		foreach ($rows as $row) {
			$emails[(int) $row['uid']] = ['subject' => $row['subject'], 'keywords' => (string) $row['keywords'], 'threadId' => (int) $row['threadId']];
		}
		return $emails;
	}

	public function testFirstSync(): void
	{
		$this->assertTrue($this->firstDovecotSync());

		$inbox = $this->mailbox('INBOX');
		$this->assertSame('inbox', $inbox['role']);
		$this->assertSame(2, (int) $inbox['totalEmails']);
		$this->assertSame(1, (int) $inbox['unreadEmails']);
		$this->assertSame(10, (int) $inbox['highestModSeq']);
		$this->assertNull($inbox['fillUid']);
		$this->assertSame('trash', $this->mailbox('Trash')['role']);

		$emails = $this->emails('INBOX');
		$this->assertSame(['Hello', 'Re: Hello'], array_column($emails, 'subject'));
		$this->assertSame(['$seen', ''], array_column($emails, 'keywords'));
		$previews = (new Query())->selectSingleValue('preview')->from('email_email')
			->where('emailAccountId', '=', $this->account->id)->orderBy(['id' => 'ASC'])->all();
		$this->assertSame(['Preview of 2', 'Preview of 1'], $previews, 'the sync reads the previews, newest first');
		$this->assertSame($emails[1]['threadId'], $emails[2]['threadId'], 'the reply is in the thread');
		$forwarded = (new Query())->selectSingleValue('mi.messageId')->from('email_message_id', 'mi')
			->join('email_email', 'e', 'e.id = mi.emailId')
			->where(['e.emailAccountId' => $this->account->id, 'mi.type' => EmailIndex::FORWARDED_MESSAGE_ID])->all();
		$this->assertSame(['f1@x'], $forwarded);

		$state = AccountSync::findState((int) $this->account->id);
		$this->assertSame(AccountSync::STATUS_OK, $state['status']);
		$this->assertNotNull($state['lastSyncAt']);
	}

	/**
	 * When the time is up, the sync stops after a batch and the next one continues with the older messages
	 */
	/**
	 * The first sync reads the previews of the messages of the last days only, the others get theirs when a list shows
	 * them
	 */
	public function testFirstSyncReadsThePreviewsOfRecentMessages(): void
	{
		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 0 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10")),
			$this->command('SELECT "INBOX"', "* 2 EXISTS\r\n* OK [UIDVALIDITY 100] Ok\r\n* OK [UIDNEXT 3] Ok\r\n* OK [HIGHESTMODSEQ 10] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID SEARCH ALL', "* SEARCH 1 2\r\n"),
			$this->command('UID FETCH 2,1 (' . self::FETCH . ')',
				self::fetch(2, 2, '\\Seen', 10, "Subject: Recent\nMessage-ID: <r@x>") .
				self::fetch(1, 1, '\\Seen', 9, "Subject: Old\nMessage-ID: <o@x>", day: '-' . (MailboxSync::PREVIEW_DAYS + 1) . ' days')),
			// not UID 1
			$this->previews('2'),
			$this->command('SELECT "Trash"', "* 0 EXISTS\r\n* OK [UIDVALIDITY 101] Ok\r\n* OK [UIDNEXT 1] Ok\r\n* OK [HIGHESTMODSEQ 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
		)));

		$previews = (new Query())->select('subject, preview')->from('email_email')
			->where('emailAccountId', '=', $this->account->id)->fetchMode(\PDO::FETCH_KEY_PAIR)->all();
		$this->assertSame(['Recent' => 'Preview of 2', 'Old' => null], $previews);
	}

	public function testFirstSyncContinuesInTheNextRun(): void
	{
		$this->assertFalse($this->firstDovecotSync(0, 1));
		$this->assertSame([2], array_keys($this->emails('INBOX')));
		$this->assertSame(2, (int) $this->mailbox('INBOX')['fillUid']);
		$this->assertSame([], $this->mailbox('Trash') ? $this->emails('Trash') : []);

		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 1 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10")),
			// nothing changed since the first batch
			$this->command('SELECT "INBOX" (QRESYNC (100 10))', "* 2 EXISTS\r\n* OK [UIDVALIDITY 100] Ok\r\n* OK [UIDNEXT 3] Ok\r\n* OK [HIGHESTMODSEQ 10] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			// the fill
			$this->command('UID SEARCH UID 1:1', "* SEARCH 1\r\n"),
			$this->command('UID FETCH 1 (' . self::FETCH . ')', self::fetch(1, 1, '\\Seen', 9, "Subject: Hello\nMessage-ID: <m1@x>")),
			$this->previews('1'),
			$this->command('SELECT "Trash"', "* 0 EXISTS\r\n* OK [UIDVALIDITY 101] Ok\r\n* OK [UIDNEXT 1] Ok\r\n* OK [HIGHESTMODSEQ 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
		)));

		$emails = $this->emails('INBOX');
		$this->assertSame([1, 2], array_keys($emails));
		$this->assertSame($emails[1]['threadId'], $emails[2]['threadId'], 'the reply that came first is in the thread');
		$this->assertNull($this->mailbox('INBOX')['fillUid']);
	}

	/**
	 * A large INBOX doesn't keep the other mailboxes waiting: each gets its newest messages first, then the rest of the
	 * INBOX is indexed
	 */
	public function testLargeMailboxDoesntKeepTheOthersWaiting(): void
	{
		$selectInbox = fn(string $arguments = '') => $this->command('SELECT "INBOX"' . $arguments, "* 2 EXISTS\r\n* OK [UIDVALIDITY 100] Ok\r\n* OK [UIDNEXT 3] Ok\r\n* OK [HIGHESTMODSEQ 10] Ok\r\n", 'OK [READ-WRITE] Select completed');
		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 1 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10", "MESSAGES 1 UNSEEN 0 UIDNEXT 2 UIDVALIDITY 101 HIGHESTMODSEQ 3")),
			// the newest message of the INBOX, and its slice is over
			$selectInbox(),
			$this->command('UID SEARCH ALL', "* SEARCH 1 2\r\n"),
			$this->command('UID FETCH 2 (' . self::FETCH . ')', self::fetch(2, 2, '', 10, "Subject: Newest\nMessage-ID: <m2@x>")),
			$this->previews('2'),
			// the Trash
			$this->command('SELECT "Trash"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 101] Ok\r\n* OK [UIDNEXT 2] Ok\r\n* OK [HIGHESTMODSEQ 3] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID SEARCH ALL', "* SEARCH 1\r\n"),
			$this->command('UID FETCH 1 (' . self::FETCH . ')', self::fetch(1, 1, '\\Seen', 3, "Subject: Deleted\nMessage-ID: <t1@x>")),
			$this->previews('1'),
			// then the rest of the INBOX
			$selectInbox(' (QRESYNC (100 10))'),
			$this->command('UID SEARCH UID 1:1', "* SEARCH 1\r\n"),
			$this->command('UID FETCH 1 (' . self::FETCH . ')', self::fetch(1, 1, '\\Seen', 9, "Subject: Oldest\nMessage-ID: <m1@x>")),
			$this->previews('1'),
		), batchSize: 1, configure: function (AccountSync $sync) {
			$sync->mailboxSlice = 0;
		}));

		$this->assertSame([1, 2], array_keys($this->emails('INBOX')));
		$this->assertSame([1], array_keys($this->emails('Trash')));
		$this->assertNull($this->mailbox('INBOX')['fillUid']);
	}

	/**
	 * The mailbox that a user opened comes first, then the INBOX, then the one that synced longest ago
	 */
	public function testOrderOfTheMailboxes(): void
	{
		$sync = new AccountSync(EmailAccount::findById($this->account->id));
		$sync->priorityMailboxId = 4;
		$rows = [
			['id' => 1, 'role' => 'inbox', 'syncedAt' => '2026-12-22 10:00:00', 'imapName' => 'INBOX'],
			['id' => 2, 'role' => null, 'syncedAt' => '2026-12-22 09:00:00', 'imapName' => 'B'],
			['id' => 3, 'role' => null, 'syncedAt' => null, 'imapName' => 'C'],
			['id' => 4, 'role' => null, 'syncedAt' => '2026-12-22 11:00:00', 'imapName' => 'D'],
		];
		$compare = new \ReflectionMethod(AccountSync::class, 'compareMailboxes');
		usort($rows, fn(array $a, array $b) => $compare->invoke($sync, $a, $b));
		$this->assertSame([4, 1, 3, 2], array_column($rows, 'id'));
	}

	/**
	 * A mailbox that a user opens while the account syncs is synced next, once
	 */
	public function testMailboxOpenedDuringTheSyncComesNext(): void
	{
		AccountSync::enable((int) $this->account->id);
		$sync = new AccountSync(EmailAccount::findById($this->account->id));
		$rows = ['a' => ['row' => ['id' => 1]], 'b' => ['row' => ['id' => 2]], 'c' => ['row' => ['id' => 3]]];
		$queue = ['a', 'c'];
		$incomplete = ['b'];
		$next = new \ReflectionMethod(AccountSync::class, 'nextMailbox');
		$take = function () use ($next, $sync, &$queue, &$incomplete, $rows) {
			return $next->invokeArgs($sync, [&$queue, &$incomplete, $rows]);
		};

		go()->getDbConnection()->update('email_account_sync', ['wantedMailboxId' => 2], ['emailAccountId' => $this->account->id])->execute();
		$this->assertSame('b', $take(), 'the opened one');
		$this->assertSame([], $incomplete);
		$this->assertSame(2, $sync->priorityMailboxId, 'it gets the time that is left');
		$this->assertSame('a', $take(), 'it is taken once');

		go()->getDbConnection()->update('email_account_sync', ['wantedMailboxId' => 3], ['emailAccountId' => $this->account->id])->execute();
		$this->assertSame('c', $take());
		$this->assertSame([], $queue);
	}

	/**
	 * With QRESYNC the server reports what changed when the INBOX is selected: an expunged message, changed flags and a
	 * new message. Unchanged mailboxes aren't selected.
	 */
	public function testChangesWithQresync(): void
	{
		$this->assertTrue($this->firstDovecotSync());
		$modSeq = Mailbox::entityType()->getHighestModSeq();

		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 0 UIDNEXT 4 UIDVALIDITY 100 HIGHESTMODSEQ 13")),
			$this->command('SELECT "INBOX" (QRESYNC (100 10))',
				"* 2 EXISTS\r\n* OK [UIDVALIDITY 100] Ok\r\n* OK [UIDNEXT 4] Ok\r\n* OK [HIGHESTMODSEQ 13] Ok\r\n" .
				// a server may report a large range without known UIDs
				"* VANISHED (EARLIER) 1,4:4000000000\r\n* 1 FETCH (UID 2 FLAGS (\\Seen \\Flagged) MODSEQ (12))\r\n* 2 FETCH (UID 3 FLAGS () MODSEQ (13))\r\n",
				'OK [READ-WRITE] Select completed'),
			$this->command('UID SEARCH UID 3:*', "* SEARCH 3\r\n"),
			$this->command('UID FETCH 3 (' . self::FETCH . ')', self::fetch(2, 3, '', 13, "Subject: New\nMessage-ID: <m3@x>")),
			$this->previews('3'),
		)));

		$emails = $this->emails('INBOX');
		$this->assertSame([2, 3], array_keys($emails));
		$this->assertSame('$flagged,$seen', $emails[2]['keywords']);
		$this->assertSame('New', $emails[3]['subject']);
		$inbox = $this->mailbox('INBOX');
		$this->assertSame(13, (int) $inbox['highestModSeq']);
		$this->assertSame(0, (int) $inbox['unreadEmails']);

		// the counts of the INBOX changed, the Trash wasn't touched
		$changed = (new Query())->selectSingleValue('entityId')->from('core_change')
			->where('entityTypeId', '=', Mailbox::entityType()->getId())->andWhere('modSeq', '>', $modSeq)->all();
		$this->assertSame([(string) $inbox['id']], array_values(array_unique($changed)));
	}

	/**
	 * On a server with ACL the rights of the IMAP user are read for a mailbox without them, and for all every hour
	 */
	/**
	 * The sync stores whether the server searches the bodies with a full-text index, for the client
	 */
	public function testFullTextSearchOfTheServer(): void
	{
		$this->assertTrue($this->firstDovecotSync());
		$this->assertSame(0, (int) AccountSync::findState((int) $this->account->id)['fullTextSearch'], 'Dovecot without its fts plugin');
		$this->assertFalse(EmailAccount::findById($this->account->id)->getFullTextSearch());

		$list = fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 1 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10")),
		);
		$this->assertTrue($this->sync($list, self::DOVECOT_CAPABILITIES . ' XFTS'));
		$this->assertTrue(EmailAccount::findById($this->account->id)->getFullTextSearch(), 'the GroupOffice mail server');

		$this->assertTrue($this->sync($list));
		$this->assertFalse(EmailAccount::findById($this->account->id)->getFullTextSearch(), 'the index was turned off');
	}

	/**
	 * The capabilities of servers with a full-text index
	 */
	public function testFullTextCapabilities(): void
	{
		$connection = new \go\core\imap\Connection();
		foreach (['XFTS' => true, 'SEARCH=FUZZY' => true, 'X-GM-EXT-1' => true, 'SNIPPET=FUZZY' => false] as $capability => $expected) {
			$connection->setCapabilityCheck(fn(string $c) => $c === $capability);
			$this->assertSame($expected, AccountSync::hasFullTextSearch($connection, 'imap.example.com'), $capability);
		}
	}

	public function testRightsOfTheImapUser(): void
	{
		$this->assertTrue($this->firstDovecotSync());
		$this->assertNull($this->mailbox('INBOX')['imapRights'], 'without ACL the user may do everything');

		$list = fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			// nothing changed since the first sync
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 2 UNSEEN 1 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10")),
		);
		$rights = fn(string $trash) => array_merge(
			$this->command('MYRIGHTS "INBOX"', "* MYRIGHTS INBOX lrswipkxtea\r\n"),
			$this->command('MYRIGHTS "Trash"', $trash === '' ? '' : "* MYRIGHTS Trash $trash\r\n", $trash === '' ? 'NO Failed' : 'OK Completed'),
		);
		$capabilities = self::DOVECOT_CAPABILITIES . ' ACL';

		$modSeq = Mailbox::entityType()->getHighestModSeq();
		$this->assertTrue($this->sync(fn() => array_merge($list(), $rights('lr')), $capabilities));
		$this->assertSame('lrswipkxtea', $this->mailbox('INBOX')['imapRights']);
		$this->assertSame('lr', $this->mailbox('Trash')['imapRights']);
		$changed = (new Query())->selectSingleValue('entityId')->from('core_change')
			->where('entityTypeId', '=', Mailbox::entityType()->getId())->andWhere('modSeq', '>', $modSeq)->all();
		$this->assertCount(2, array_unique($changed), 'the clients see the new rights');

		// within the hour the rights aren't read again
		$this->assertTrue($this->sync($list, $capabilities));

		// a failure is read again in the next sync
		go()->getDbConnection()->update('email_account_sync', ['rightsCheckedAt' => new DateTime('-2 hours')], ['emailAccountId' => $this->account->id])->execute();
		$this->assertTrue($this->sync(fn() => array_merge($list(), $rights('')), $capabilities));
		$this->assertNull($this->mailbox('Trash')['imapRights']);
		$this->assertTrue($this->sync(fn() => array_merge($list(), $this->command('MYRIGHTS "Trash"', "* MYRIGHTS Trash lrs\r\n")), $capabilities));
		$this->assertSame('lrs', $this->mailbox('Trash')['imapRights']);
	}

	/**
	 * After the UID validity changed, the UIDs of the index belong to other messages: the mailbox is read again
	 */
	public function testUidValidityChanged(): void
	{
		$this->assertTrue($this->firstDovecotSync());

		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, self::dovecotList("MESSAGES 1 UNSEEN 1 UIDNEXT 2 UIDVALIDITY 200 HIGHESTMODSEQ 2")),
			$this->command('SELECT "INBOX" (QRESYNC (100 10))', "* 1 EXISTS\r\n* OK [UIDVALIDITY 200] Ok\r\n* OK [UIDNEXT 2] Ok\r\n* OK [HIGHESTMODSEQ 2] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('SELECT "INBOX"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 200] Ok\r\n* OK [UIDNEXT 2] Ok\r\n* OK [HIGHESTMODSEQ 2] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID SEARCH ALL', "* SEARCH 1\r\n"),
			$this->command('UID FETCH 1 (' . self::FETCH . ')', self::fetch(1, 1, '', 2, "Subject: Other\nMessage-ID: <other@x>")),
			$this->previews('1'),
		)));

		$this->assertSame([1 => 'Other'], array_map(fn(array $email) => $email['subject'], $this->emails('INBOX')));
		$this->assertSame(200, (int) $this->mailbox('INBOX')['uidValidity']);
		$this->assertSame(0, (int) (new Query())->selectSingleValue('count(*)')->from('email_message_id')
			->where('messageId', '=', 'm1@x')->single(), 'the old messages are gone');
	}

	/**
	 * A mailbox that is gone from the server is removed with its messages
	 */
	public function testMailboxDeletedOnTheServer(): void
	{
		$this->assertTrue($this->firstDovecotSync());
		$trashId = (int) $this->mailbox('Trash')['id'];
		$modSeq = Mailbox::entityType()->getHighestModSeq();

		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE QRESYNC CONDSTORE', "* ENABLED QRESYNC CONDSTORE\r\n"),
			$this->command(self::DOVECOT_LIST, "* LIST (\\Subscribed) \"/\" INBOX\r\n* STATUS INBOX (MESSAGES 2 UNSEEN 1 UIDNEXT 3 UIDVALIDITY 100 HIGHESTMODSEQ 10)\r\n"),
		)));

		$this->assertSame([], $this->mailbox('Trash'));
		$this->assertTrue((bool) (new Query())->selectSingleValue('destroyed')->from('core_change')
			->where(['entityTypeId' => Mailbox::entityType()->getId(), 'entityId' => $trashId])
			->andWhere('modSeq', '>', $modSeq)->single());
	}

	/**
	 * Gmail: CONDSTORE without QRESYNC or LIST-STATUS, and the same message in the INBOX and All Mail is one Email
	 */
	public function testGmail(): void
	{
		$status = 'STATUS "%s" (MESSAGES UNSEEN UIDNEXT UIDVALIDITY HIGHESTMODSEQ)';
		$list = "* LIST (\\HasNoChildren) \"/\" \"INBOX\"\r\n* LIST (\\HasChildren \\Noselect) \"/\" \"[Gmail]\"\r\n" .
			"* LIST (\\All \\HasNoChildren) \"/\" \"[Gmail]/All Mail\"\r\n";
		$ids = 'X-GM-MSGID 1278455344230334865 X-GM-THRID 1278455344230334865 ';

		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE CONDSTORE', "* ENABLED CONDSTORE\r\n"),
			$this->command('LIST "" "*" RETURN (SUBSCRIBED SPECIAL-USE)', $list),
			$this->command(sprintf($status, 'INBOX'), "* STATUS \"INBOX\" (MESSAGES 1 UNSEEN 1 UIDNEXT 6 UIDVALIDITY 1 HIGHESTMODSEQ 500)\r\n"),
			$this->command(sprintf($status, '[Gmail]/All Mail'), "* STATUS \"[Gmail]/All Mail\" (MESSAGES 1 UNSEEN 1 UIDNEXT 813 UIDVALIDITY 11 HIGHESTMODSEQ 500)\r\n"),
			$this->command('SELECT "INBOX"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n* OK [UIDNEXT 6] Ok\r\n* OK [HIGHESTMODSEQ 500] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID SEARCH ALL', "* SEARCH 5\r\n"),
			$this->command('UID FETCH 5 (' . self::GMAIL_FETCH . ')', self::fetch(1, 5, '', 500, "Subject: Labelled\nMessage-ID: <g@x>", $ids)),
			$this->previews('5'),
			$this->command('SELECT "[Gmail]/All Mail"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 11] Ok\r\n* OK [UIDNEXT 813] Ok\r\n* OK [HIGHESTMODSEQ 500] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID SEARCH ALL', "* SEARCH 812\r\n"),
			$this->command('UID FETCH 812 (' . self::GMAIL_FETCH . ')', self::fetch(1, 812, '', 500, "Subject: Labelled\nMessage-ID: <g@x>", $ids)),
			$this->previews('812'),
		), self::GMAIL_CAPABILITIES));

		$inbox = $this->emails('INBOX');
		$all = $this->emails('[Gmail]/All Mail');
		$this->assertCount(1, $inbox);
		$this->assertSame($inbox[5], $all[812], 'one Email in two mailboxes');
		$this->assertSame('all', $this->mailbox('[Gmail]/All Mail')['role']);
		$this->assertSame((int) $this->mailbox('[Gmail]')['id'], (int) $this->mailbox('[Gmail]/All Mail')['parentId']);
		$this->assertSame(1, (int) $this->mailbox('[Gmail]')['noSelect']);

		// the message is read in another client: Gmail reports it in every label
		$this->assertTrue($this->sync(fn() => array_merge(
			$this->command('ENABLE CONDSTORE', "* ENABLED CONDSTORE\r\n"),
			$this->command('LIST "" "*" RETURN (SUBSCRIBED SPECIAL-USE)', $list),
			$this->command(sprintf($status, 'INBOX'), "* STATUS \"INBOX\" (MESSAGES 1 UNSEEN 0 UIDNEXT 6 UIDVALIDITY 1 HIGHESTMODSEQ 501)\r\n"),
			$this->command(sprintf($status, '[Gmail]/All Mail'), "* STATUS \"[Gmail]/All Mail\" (MESSAGES 1 UNSEEN 0 UIDNEXT 813 UIDVALIDITY 11 HIGHESTMODSEQ 501)\r\n"),
			$this->command('SELECT "INBOX" (CONDSTORE)', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n* OK [UIDNEXT 6] Ok\r\n* OK [HIGHESTMODSEQ 501] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID FETCH 1:* (FLAGS) (CHANGEDSINCE 500)', "* 1 FETCH (UID 5 FLAGS (\\Seen) MODSEQ (501))\r\n"),
			$this->command('UID SEARCH RETURN (ALL) UID 5', "* ESEARCH (TAG \"A7\") UID ALL 5\r\n"),
			$this->command('SELECT "[Gmail]/All Mail" (CONDSTORE)', "* 1 EXISTS\r\n* OK [UIDVALIDITY 11] Ok\r\n* OK [UIDNEXT 813] Ok\r\n* OK [HIGHESTMODSEQ 501] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID FETCH 1:* (FLAGS) (CHANGEDSINCE 500)', "* 1 FETCH (UID 812 FLAGS (\\Seen) MODSEQ (501))\r\n"),
			$this->command('UID SEARCH RETURN (ALL) UID 812', "* ESEARCH (TAG \"A10\") UID ALL 812\r\n"),
		), self::GMAIL_CAPABILITIES));

		$this->assertSame('$seen', $this->emails('INBOX')[5]['keywords']);
	}

	/**
	 * A refused login stops the sync: trying again every minute could get the server blocked. The owner gets one alert.
	 * When the login settings change, also outside this module, it's tried once more.
	 */
	public function testRefusedLoginNeedsAttention(): void
	{
		$this->assertFalse($this->sync(fn() => [], loginStatus: 'NO [AUTHENTICATIONFAILED] Authentication failed.'));

		$state = AccountSync::findState((int) $this->account->id);
		$this->assertSame(AccountSync::STATUS_NEEDS_ATTENTION, $state['status']);
		$this->assertNull($state['nextAttemptAt']);
		$this->assertStringContainsString('[AUTHENTICATIONFAILED]', $state['lastError']);

		$account = EmailAccount::findById($this->account->id);
		$this->assertFalse(AccountSync::isDue($state, $account));
		$this->assertSame('needsAttention', $account->getSyncStatus());
		$this->assertSame(1, $this->countAlerts());

		// the password is changed in the old module, which doesn't save this entity
		go()->getDbConnection()->update('em_accounts', ['password' => 'changed'], ['id' => $this->account->id])->execute();
		$this->assertTrue(AccountSync::isDue($state, EmailAccount::findById($this->account->id)));

		// refused again: no second alert, and it waits for the next change
		$this->assertFalse($this->sync(fn() => [], loginStatus: 'NO [AUTHENTICATIONFAILED] Authentication failed.', password: 'changed'));
		$state = AccountSync::findState((int) $this->account->id);
		$this->assertFalse(AccountSync::isDue($state, EmailAccount::findById($this->account->id)));
		$this->assertSame(2, (int) $state['failCount']);
		$this->assertSame(1, $this->countAlerts());

		// it works again: the alert is removed
		$this->assertTrue($this->firstDovecotSync(password: 'changed'));
		$this->assertSame(0, $this->countAlerts());
		$this->assertSame(AccountSync::STATUS_OK, AccountSync::findState((int) $this->account->id)['status']);
	}

	private function countAlerts(): int
	{
		return Alert::find()->where([
			'entityTypeId' => EmailAccount::entityType()->getId(),
			'entityId' => $this->account->id,
			'tag' => AccountSync::ALERT_TAG,
			'userId' => self::$users['owner']->id,
		])->selectSingleValue('count(*)')->single();
	}

	/**
	 * A server that is temporarily unavailable is tried again later, without an alert
	 */
	public function testTemporaryFailureIsRetried(): void
	{
		$this->assertFalse($this->sync(fn() => [], loginStatus: 'NO [UNAVAILABLE] Temporary authentication failure'));

		$state = AccountSync::findState((int) $this->account->id);
		$this->assertSame(AccountSync::STATUS_RETRYING, $state['status']);
		$this->assertSame(1, (int) $state['failCount']);
		$nextAttempt = new DateTime($state['nextAttemptAt'], new \DateTimeZone('UTC'));
		$this->assertGreaterThan(new DateTime('+50 seconds'), $nextAttempt);
		$this->assertLessThan(new DateTime('+70 seconds'), $nextAttempt);
		$this->assertFalse(AccountSync::isDue($state, EmailAccount::findById($this->account->id)));
		$this->assertSame(0, $this->countAlerts());
	}

	/**
	 * Connecting refreshes the OAuth2 token. That's no new login setting: a refused login must not be tried again every
	 * minute.
	 */
	public function testRefreshedOAuthTokenIsNoNewSetting(): void
	{
		go()->getDbConnection()->insert('oauth2client_account', [
			'accountId' => $this->account->id,
			'oauth2ClientId' => self::$oauthClientId,
			'token' => 'old-access-token',
			'refreshToken' => 'refresh-token',
			'expires' => time() - 10,
		])->execute();

		$account = EmailAccount::findById($this->account->id);
		$sync = new AccountSync($account, function () use ($account) {
			go()->getDbConnection()->update('oauth2client_account', ['token' => 'new-access-token', 'expires' => time() + 3600],
				['accountId' => $account->id])->execute();
			throw new LoginRefusedException('Invalid credentials (Failure)', 'AUTHENTICATIONFAILED');
		});
		$this->assertFalse($sync->run());

		$state = AccountSync::findState((int) $this->account->id);
		$this->assertSame(AccountSync::STATUS_NEEDS_ATTENTION, $state['status']);
		$this->assertFalse(AccountSync::isDue($state, EmailAccount::findById($this->account->id)));

		// authorized again: a new refresh token
		go()->getDbConnection()->update('oauth2client_account', ['refreshToken' => 'other-refresh-token'], ['accountId' => $account->id])->execute();
		$this->assertTrue(AccountSync::isDue($state, EmailAccount::findById($this->account->id)));
	}

	/**
	 * The cron job syncs every account of the users of this module that can log in, also those that were never opened
	 */
	public function testAccountsOfUsersAreSynced(): void
	{
		$before = (new Query())->selectSingleValue('emailAccountId')->from('email_account_sync')->all();

		$noPassword = new EmailAccount();
		$noPassword->setValues(['userId' => self::$users['owner']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'nopassword']);
		$this->assertTrue($noPassword->save(), $noPassword->getValidationErrorsAsString());
		$oauth = new EmailAccount();
		$oauth->setValues(['userId' => self::$users['owner']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'oauth']);
		$this->assertTrue($oauth->save(), $oauth->getValidationErrorsAsString());
		go()->getDbConnection()->insert('oauth2client_account', ['accountId' => $oauth->id, 'oauth2ClientId' => self::$oauthClientId, 'token' => 'access-token'])->execute();

		try {
			AccountSync::enableAll();
			$this->assertNull(AccountSync::findState((int) $oauth->id), 'the owner uses the old module');

			self::chooseClient('owner', 'email');
			AccountSync::enableAll();

			$this->assertNotNull(AccountSync::findState((int) $this->account->id));
			$this->assertNotNull(AccountSync::findState((int) $oauth->id));
			$this->assertNull(AccountSync::findState((int) $noPassword->id), 'it can\'t log in');
		} finally {
			self::chooseClient('owner', 'legacy');
			EmailAccount::delete(['id' => [$noPassword->id, $oauth->id]]);
			// the accounts of other tests are left as they were
			go()->getDbConnection()->delete('email_account_sync', (new Query())
				->where('emailAccountId', 'NOT IN', array_merge($before, [$this->account->id])))->execute();
		}
	}

	public function testDueAccounts(): void
	{
		$id = (int) $this->account->id;
		AccountSync::enable($id);
		$set = fn(array $values) => go()->getDbConnection()->update('email_account_sync', $values, ['emailAccountId' => $id])->execute();
		$this->assertNotContains($id, AccountSync::findDue(), 'nobody uses the module');

		self::chooseClient('owner', 'email');
		try {
			$this->assertContains($id, AccountSync::findDue(), 'never synced');

			$set(['lastSyncAt' => new DateTime('-2 minutes')]);
			$this->assertNotContains($id, AccountSync::findDue(), 'nobody is online');

			$set(['lastSyncAt' => new DateTime('-' . (AccountSync::IDLE_MINUTES + 1) . ' minutes')]);
			$this->assertContains($id, AccountSync::findDue());
			$set(['nextAttemptAt' => new DateTime('+5 minutes')]);
			$this->assertNotContains($id, AccountSync::findDue(), 'waits after a failure');

			$set(['lastSyncAt' => new DateTime('-2 minutes'), 'nextAttemptAt' => null]);
			go()->getDbConnection()->insert('email_mailbox', ['emailAccountId' => $id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'fillUid' => 5, 'syncedAt' => new DateTime()])->execute();
			$this->assertContains($id, AccountSync::findDue(), 'not indexed completely');
		} finally {
			self::chooseClient('owner', 'legacy');
		}
	}

	public function testNumberOfProcesses(): void
	{
		$config = go()->getConfig();
		$this->assertSame(1, AccountSync::processCount());
		try {
			foreach ([4 => 4, 0 => 1, 100 => AccountSync::MAX_PROCESSES] as $value => $expected) {
				$changed = $config;
				$changed['community']['email']['syncProcesses'] = $value;
				go()->setConfig($changed);
				$this->assertSame($expected, AccountSync::processCount());
			}
		} finally {
			go()->setConfig($config);
		}
	}

	public function testRetryMinutes(): void
	{
		$this->assertSame([1, 2, 4, 8, 16, 32, 60, 60], array_map([AccountSync::class, 'retryMinutes'], range(1, 8)));
	}

	/**
	 * Errors of GroupOffice itself, like a database error, aren't shown to the users of the account
	 */
	public function testInternalErrorsAreNotShown(): void
	{
		$sync = new AccountSync(EmailAccount::findById($this->account->id), function () {
			throw new \PDOException("SQLSTATE[42S02]: Base table or view not found: secret_table");
		});
		$this->assertFalse($sync->run());

		$error = AccountSync::findState((int) $this->account->id)['lastError'];
		$this->assertStringNotContainsString('secret_table', $error);
		$this->assertSame(AccountSync::STATUS_RETRYING, AccountSync::findState((int) $this->account->id)['status']);
	}
}
