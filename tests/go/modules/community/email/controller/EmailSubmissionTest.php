<?php

namespace go\modules\community\email\controller;

use go\base\mail\imap\ReplayServer;
use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\mail\Address;
use go\core\mail\Mailer;
use go\core\mail\PHPMailer;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\EmailSubmission as EmailSubmissionModel;
use go\modules\community\email\model\Identity;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\write\DraftBuilder;
use go\modules\community\email\write\OutgoingMessage;
use go\core\jmap\SetError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * EmailSubmission/set sends a message of the account through its SMTP server
 *
 * The IMAP and SMTP servers are replayed. The account of the fixture points to a closed port, so a test without them
 * proves that nothing connects.
 */
class EmailSubmissionTest extends TestCase
{
	use AccountFixtureTrait;

	const IMAP_GREETING = "* OK IMAP test server ready\r\n";

	const SOURCE = "From: Owner <owner@example.com>\r\nTo: Bob <bob@example.com>\r\nBcc: hidden@example.com\r\n" .
		"Subject: Sent\r\nMessage-ID: <sent@example.com>\r\n\r\nHello Bob\r\n";

	private int $draftsId;

	private int $sentId;

	/**
	 * The draft with {@see SOURCE}, UID 5 in Drafts
	 */
	private string $draftId;

	private ?ReplayServer $imap = null;

	private ?ReplayServer $smtp = null;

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

		$this->draftsId = $this->addMailbox('Drafts', 'drafts');
		$this->sentId = $this->addMailbox('Sent', 'sent');

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$message = new Message(ImapMailbox::forName(new Connection(), 'Drafts'), 5);
		$message->flags = ['\Draft', '\Seen'];
		$message->internaldate = new DateTime('2026-12-01 10:00:00');
		$message->size = strlen(self::SOURCE);
		$message->subject = 'Sent';
		$message->from = new Address('owner@example.com', 'Owner');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '9', '1']);
		$this->draftId = (string) $index->addMessage($this->draftsId, $message);
		$index->flush();
	}

	/**
	 * @var array[] The arguments of the sent events
	 */
	private static array $sentEvents = [];

	/**
	 * Records the event and fails, like a listener with a bug
	 */
	public static function onSent(EmailAccount $account, Email $email, string $source): void
	{
		self::$sentEvents[] = [$account->id, $email->id, $source];
		throw new \Exception("A listener that fails");
	}

	protected function tearDown(): void
	{
		Mailer::$sendingDisabled = null;
		self::$sentEvents = [];
		// the listener of the test, from the cache again
		\go\core\event\Listeners::get()->clear();
		// a requested sync would run when the tests end, for an account that is gone
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		$this->imap?->stop();
		$this->smtp?->stop();
		$this->tearDownAccount();
	}

	private function addMailbox(string $name, ?string $role): int
	{
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => $name, 'imapName' => $name, 'role' => $role,
		])->execute();
		return (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	private static function literal(string $data): string
	{
		return '{' . strlen($data) . "}\r\n" . $data;
	}

	/**
	 * An IMAP connection that plays the commands after the login, and logs out
	 *
	 * @param \Closure(): array $commands See {@see command()}
	 */
	private function imapConnection(\Closure $commands): array
	{
		$this->tag = 1;
		return array_merge(
			[['S', self::IMAP_GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 UIDPLUS MOVE] Logged in\r\n"]],
			$commands(),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
			[['wait', '']],
		);
	}

	/**
	 * The commands of reading the source of a message to send it
	 */
	private function fetchSource(int $uid, string $source): array
	{
		return array_merge(
			$this->command('SELECT "Drafts"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command("UID FETCH $uid (BODYSTRUCTURE)", "* 1 FETCH (UID $uid BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 9 1 NIL NIL NIL NIL))\r\n"),
			$this->command("UID FETCH $uid BODY.PEEK[]", "* 1 FETCH (UID $uid BODY[] " . self::literal($source) . ")\r\n"),
		);
	}

	/**
	 * Let the account connect to IMAP connections that play these transcripts, one after the other
	 */
	private function serveImap(array ...$connections): void
	{
		$transcript = [];
		foreach ($connections as $i => $connection) {
			if ($i > 0) {
				$transcript[] = ['accept'];
			}
			array_push($transcript, ...$connection);
		}
		$this->imap = ReplayServer::forTranscript($transcript);
		go()->getDbConnection()->update('em_accounts', ['port' => $this->imap->port], ['id' => $this->account->id])->execute();
	}

	/**
	 * Let the account send through an SMTP server that expects this message
	 *
	 * @param string[] $rcptTo
	 * @param string $data What the client sends after DATA
	 */
	private function serveSmtp(string $mailFrom, array $rcptTo, string $data): void
	{
		$hostname = (new \ReflectionMethod(PHPMailer::class, 'serverHostname'))->invoke(new PHPMailer());
		$transcript = [
			['S', "220 smtp.example.com ESMTP test\r\n"],
			['C', "EHLO $hostname\r\n"], ['S', "250-smtp.example.com\r\n250 AUTH PLAIN\r\n"],
			['C', "AUTH PLAIN\r\n"], ['S', "334 \r\n"],
			['C', base64_encode("\0owner\0smtp-secret") . "\r\n"], ['S', "235 2.7.0 Authentication successful\r\n"],
			['C', "MAIL FROM:<$mailFrom>\r\n"], ['S', "250 2.1.0 Ok\r\n"],
		];
		foreach ($rcptTo as $address) {
			$transcript[] = ['C', "RCPT TO:<$address>\r\n"];
			$transcript[] = ['S', "250 2.1.5 Ok\r\n"];
		}
		array_push($transcript,
			['C', "DATA\r\n"], ['S', "354 End data with <CR><LF>.<CR><LF>\r\n"],
			['C', $data . ".\r\n"], ['S', "250 2.0.0 Ok: queued\r\n"],
			['C', "RSET\r\n"], ['S', "250 2.0.0 Ok\r\n"],
			['C', "QUIT\r\n"], ['S', "221 2.0.0 Bye\r\n"],
			['wait', ''],
		);
		$this->smtp = ReplayServer::forTranscript($transcript);
		go()->getDbConnection()->update('em_accounts', ['smtp_port' => $this->smtp->port], ['id' => $this->account->id])->execute();
	}

	private function assertReplayComplete(?ReplayServer $server): void
	{
		$log = $server->finish();
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	private function set(array $params): array
	{
		return (new EmailSubmission())->set($params)->getArrayCopy();
	}

	private function submission(array $values = []): array
	{
		return $values + ['identityId' => (string) $this->identity->id, 'emailId' => $this->draftId, 'envelope' => null];
	}

	/**
	 * The message is sent as it is, but without its Bcc header, to the To, Cc and Bcc recipients
	 */
	public function testSend(): void
	{
		$this->serveImap($this->imapConnection(fn() => $this->fetchSource(5, self::SOURCE)));
		$this->serveSmtp('owner@example.com', ['bob@example.com', 'hidden@example.com'],
			"From: Owner <owner@example.com>\r\nTo: Bob <bob@example.com>\r\nSubject: Sent\r\nMessage-ID: <sent@example.com>\r\n\r\nHello Bob\r\n");

		EmailSubmissionModel::on(EmailSubmissionModel::EVENT_SENT, self::class, 'onSent');

		$this->actAs('user');
		$state = EmailSubmissionModel::getState();
		$result = $this->set(['create' => ['s1' => $this->submission()]]);
		$this->assertReplayComplete($this->imap);
		$this->assertReplayComplete($this->smtp);

		// a listener that fails doesn't fail the submission: the message was sent
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		// for savemailas, like savedsentitem of the old module
		$this->assertSame([[$this->account->id, $this->draftId, self::SOURCE]], self::$sentEvents);
		$this->assertSame($state, $result['oldState']);
		$this->assertNotSame($state, $result['newState']);
		$created = $result['created']['s1'];
		$this->assertSame('final', $created['undoStatus']);
		$this->assertSame(['email' => 'owner@example.com', 'parameters' => null], $created['envelope']['mailFrom']);
		$this->assertSame(['bob@example.com', 'hidden@example.com'], array_column($created['envelope']['rcptTo'], 'email'));

		// logged in the history like a message the old module sends
		if (go()->getModule('community', 'history')) {
			$description = go()->getDbConnection()->selectSingleValue('description')->from('history_log_entry')
				->where(['entityTypeId' => EmailAccount::entityType()->getId(), 'entityId' => $this->account->id])
				->andWhere('description', 'LIKE', 'From:%')
				->single();
			$this->assertSame("From: owner@example.com, To: bob@example.com, Subject: Sent, Id: sent@example.com", $description);
		}

		$submission = EmailSubmissionModel::findById($created['id']);
		$this->assertSame($this->draftId, $submission->getEmailId());
		$this->assertSame((string) $this->identity->id, $submission->getIdentityId());
		$this->assertSame($created['envelope'], $submission->getEnvelope());
	}

	/**
	 * A composer creates the draft, sends it and moves it to the sent folder in one request: the submission refers to
	 * the draft by its creation ID, onSuccessUpdateEmail to the submission, and the response of the implicit Email/set
	 * follows the one of EmailSubmission/set
	 */
	public function testCreateSendAndMoveInOneRequest(): void
	{
		$draft = [
			'from' => [['name' => 'Owner', 'email' => 'owner@example.com']],
			'to' => [['email' => 'bob@example.com']],
			'bcc' => [['email' => 'hidden@example.com']],
			'subject' => 'Composed',
			'sentAt' => '2026-12-01T10:30:00+01:00',
			'messageId' => ['composed@example.com'],
			'textBody' => [['partId' => 't', 'type' => 'text/plain']],
			'bodyValues' => ['t' => ['value' => 'Hello Bob']],
		];
		$expected = DraftBuilder::build($draft);
		$source = $expected->getFile()->getContents();
		\go\core\fs\Blob::delete(['id' => $expected->id]);

		[$header, $body] = explode("\r\n\r\n", $source, 2);
		$data = str_replace("\r\nBcc: hidden@example.com", "", $header) . "\r\n\r\n" . trim($body) . "\r\n";
		$this->assertStringNotContainsString('hidden@example.com', $data);
		$this->serveSmtp('owner@example.com', ['bob@example.com', 'hidden@example.com'], $data);

		$date = '01-Dec-2026 09:30:00 +0000';
		$fetchHeaders = "Subject: Composed\r\nFrom: owner@example.com\r\n\r\n";
		$this->serveImap(
			// Email/set create
			$this->imapConnection(fn() => array_merge(
				$this->command('SELECT "Drafts"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
				[['C', "A3 APPEND \"Drafts\" (\\Draft \\Seen) \"$date\" {" . strlen($source) . "}\r\n"], ['S', "+ Ready for literal data\r\n"],
					['C', $source . "\r\n"], ['S', "A3 OK [APPENDUID 1 9] Append completed.\r\n"]],
				(function () use ($date, $source, $fetchHeaders) {
					$this->tag = 3;
					return $this->command('UID FETCH 9 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)])',
						"* 2 FETCH (UID 9 FLAGS (\\Draft \\Seen) INTERNALDATE \"$date\" RFC822.SIZE " . strlen($source) .
						" BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 9 1 NIL NIL NIL NIL)" .
						" BODY[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)] " . self::literal($fetchHeaders) . ")\r\n");
				})(),
			)),
			// EmailSubmission/set reads the source
			$this->imapConnection(fn() => $this->fetchSource(9, $source)),
			// the implicit Email/set
			$this->imapConnection(fn() => array_merge(
				$this->command('SELECT "Drafts"', "* 2 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
				$this->command('UID STORE 9 -FLAGS.SILENT (\Draft)'),
				$this->command('UID MOVE 9 "Sent"', "* OK [COPYUID 1 9 4] Moved\r\n* 2 EXPUNGE\r\n"),
			)),
		);

		$this->actAs('user');
		$router = new Router();
		$router->run([
			['Email/set', ['create' => ['d1' => $draft + [
				'mailboxIds' => [$this->draftsId => true],
				'keywords' => ['$draft' => true, '$seen' => true],
				'receivedAt' => '2026-12-01T09:30:00Z',
			]]], 'c1'],
			['EmailSubmission/set', [
				'create' => ['s1' => ['identityId' => (string) $this->identity->id, 'emailId' => '#d1']],
				'onSuccessUpdateEmail' => ['#s1' => [
					'mailboxIds/' . $this->draftsId => null,
					'mailboxIds/' . $this->sentId => true,
					'keywords/$draft' => null,
				]],
			], 'c2'],
		], false);
		$responses = array_slice(Response::get()->getData(), -3);
		$this->assertReplayComplete($this->imap);
		$this->assertReplayComplete($this->smtp);

		$this->assertSame([['Email/set', 'c1'], ['EmailSubmission/set', 'c2'], ['Email/set', 'c2']],
			array_map(fn($response) => [$response[0], $response[2]], $responses), json_encode($responses));
		$emailId = $responses[0][1]['created']['d1']['id'];
		$this->assertArrayHasKey('s1', $responses[1][1]['created'], json_encode($responses[1]));
		$this->assertArrayHasKey($emailId, $responses[2][1]['updated'], json_encode($responses[2]));
		$this->assertSame(['d1' => $emailId, 's1' => $responses[1][1]['created']['s1']['id']], $router->getCreatedIds());

		$email = Email::findById($emailId);
		$this->assertSame([(string) $this->sentId => true], (array) $email->getMailboxIds());
		$this->assertSame(['$seen'], array_keys((array) $email->getKeywords()));
	}

	/**
	 * Stamps the message when the submission has "stamp", refuses when it is "refuse"
	 */
	public static function onBeforeSend(OutgoingMessage $message): void
	{
		$stamp = $message->takeProperty('stamp');
		if ($stamp === 'refuse') {
			$message->refuse(new SetError('forbidden', 'Refused by a module'));
		} else if ($stamp) {
			$message->setSource("X-Stamp: yes\r\n" . $message->getSource());
		}
	}

	/**
	 * A module changes the message before it's sent, like signing it, with a property of the submission. The message as
	 * it was sent replaces the draft, so the sent copy is what the recipients got.
	 */
	public function testModuleChangesTheMessage(): void
	{
		EmailSubmissionModel::on(EmailSubmissionModel::EVENT_BEFORE_SEND, self::class, 'onBeforeSend');
		$sent = "X-Stamp: yes\r\n" . self::SOURCE;
		$this->serveSmtp('owner@example.com', ['bob@example.com', 'hidden@example.com'],
			"X-Stamp: yes\r\nFrom: Owner <owner@example.com>\r\nTo: Bob <bob@example.com>\r\nSubject: Sent\r\nMessage-ID: <sent@example.com>\r\n\r\nHello Bob\r\n");
		$fetchHeaders = "Subject: Sent\r\nFrom: owner@example.com\r\n\r\n";
		$this->serveImap(
			$this->imapConnection(fn() => $this->fetchSource(5, self::SOURCE)),
			$this->imapConnection(fn() => array_merge(
				$this->command('SELECT "Drafts"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
				(function () use ($sent) {
					$tag = 'A' . ++$this->tag;
					// the sent copy is received now
					return [['C~', '/^' . $tag . ' APPEND "Drafts" \(\\\\Draft \\\\Seen\) "[^"]+" \{' . strlen($sent) . '\}\r\n$/'], ['S', "+ Ready for literal data\r\n"],
						['C', $sent . "\r\n"], ['S', "$tag OK [APPENDUID 1 6] Append completed.\r\n"]];
				})(),
				$this->command('UID FETCH 6 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)])',
					"* 2 FETCH (UID 6 FLAGS (\\Draft \\Seen) INTERNALDATE \"01-Dec-2026 10:00:00 +0000\" RFC822.SIZE " . strlen($sent) .
					" BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 9 1 NIL NIL NIL NIL)" .
					" BODY[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)] " . self::literal($fetchHeaders) . ")\r\n"),
				$this->command('UID STORE 5 +FLAGS.SILENT (\Deleted)'),
				$this->command('UID EXPUNGE 5', "* 1 EXPUNGE\r\n"),
			)),
		);

		$this->actAs('user');
		$result = $this->set(['create' => ['s1' => $this->submission(['stamp' => true])]]);
		$this->assertReplayComplete($this->imap);
		$this->assertReplayComplete($this->smtp);
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));

		$this->assertNull(Email::findById($this->draftId), 'The draft is gone');
		$emailId = EmailSubmissionModel::findById($result['created']['s1']['id'])->getEmailId();
		$this->assertNotSame($this->draftId, $emailId);
		$email = Email::findById($emailId);
		$this->assertSame([(string) $this->draftsId => true], $email->getMailboxIds());
		$this->assertEqualsCanonicalizing(['$draft', '$seen'], array_keys((array) $email->getKeywords()));
	}

	/**
	 * A module can refuse to send, before anything connects
	 */
	public function testModuleRefuses(): void
	{
		EmailSubmissionModel::on(EmailSubmissionModel::EVENT_BEFORE_SEND, self::class, 'onBeforeSend');
		$this->actAs('user');
		$result = $this->set(['create' => ['s1' => $this->submission(['stamp' => 'refuse'])]]);
		$this->assertSetError($result, 'notCreated', 's1', 'forbidden');
		$this->assertSame('Refused by a module', $result['notCreated']['s1']->description);
	}

	/**
	 * Only "Use account" may send. Who may not read the account doesn't learn that the identity or e-mail exists, and an
	 * identity and e-mail must be of the same account. Nothing connects.
	 */
	public function testPermissions(): void
	{
		foreach (['reader', 'delegate'] as $role) {
			$this->actAs($role);
			$this->assertSetError($this->set(['create' => ['s1' => $this->submission()]]), 'notCreated', 's1', 'forbidden');
		}

		$this->actAs('stranger');
		$result = $this->set(['create' => ['s1' => $this->submission()]]);
		$this->assertSetError($result, 'notCreated', 's1', 'invalidProperties');
		$this->assertSame(['identityId'], $result['notCreated']['s1']->properties);

		// an identity of another account of the owner
		$this->actAs('admin');
		$other = new EmailAccount();
		$other->setValues(['userId' => self::$users['owner']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'other',
			'password' => 'secret', 'smtpHost' => '127.0.0.1', 'smtpPort' => 1]);
		$this->assertTrue($other->save(), $other->getValidationErrorsAsString());
		try {
			go()->getDbConnection()->insert('em_aliases', ['account_id' => $other->id, 'name' => 'Owner', 'email' => 'owner@example.com', 'default' => 1])->execute();
			$otherIdentityId = (string) go()->getDbConnection()->getPDO()->lastInsertId();

			$this->actAs('owner');
			$result = $this->set(['create' => ['s1' => $this->submission(['identityId' => $otherIdentityId])]]);
			$this->assertSetError($result, 'notCreated', 's1', 'invalidProperties');
			$this->assertSame(['identityId'], $result['notCreated']['s1']->properties);
		} finally {
			$this->actAs('admin');
			EmailAccount::delete(['id' => $other->id]);
		}
	}

	public static function invalidSubmissions(): array
	{
		return [
			'envelope' => [['envelope' => ['mailFrom' => ['email' => 'owner@example.com'], 'rcptTo' => [['email' => 'evil@example.com']]]], 'envelope'],
			'unknown e-mail' => [['emailId' => '999999999'], 'emailId'],
			'no identity' => [['identityId' => null], 'identityId'],
			'unknown property' => [['sendAt' => '2026-12-01T10:00:00Z'], 'sendAt'],
		];
	}

	/**
	 * Invalid submissions are refused without connecting
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalidSubmissions')]
	public function testInvalidSubmission(array $values, string $property): void
	{
		$this->actAs('user');
		$result = $this->set(['create' => ['s1' => $this->submission($values)]]);
		$this->assertSetError($result, 'notCreated', 's1', 'invalidProperties');
		$this->assertSame([$property], $result['notCreated']['s1']->properties);
	}

	/**
	 * When sending is disabled, like during a request of an AI assistant, nothing connects
	 */
	public function testSendingDisabled(): void
	{
		Mailer::$sendingDisabled = 'No e-mail now';
		$this->actAs('user');
		$this->assertSetError($this->set(['create' => ['s1' => $this->submission()]]), 'notCreated', 's1', 'forbiddenToSend');
	}

	public static function unsendableSources(): array
	{
		return [
			'from another address' => ["From: evil@example.com\r\nTo: bob@example.com\r\n\r\nHi\r\n", 'forbiddenFrom'],
			'two from addresses' => ["From: owner@example.com, evil@example.com\r\nTo: bob@example.com\r\n\r\nHi\r\n", 'forbiddenFrom'],
			'sender of another address' => ["From: owner@example.com\r\nSender: evil@example.com\r\nTo: bob@example.com\r\n\r\nHi\r\n", 'forbiddenFrom'],
			'no recipients' => ["From: owner@example.com\r\nSubject: Hi\r\n\r\nHi\r\n", 'noRecipients'],
			'two To headers' => ["From: owner@example.com\r\nTo: bob@example.com\r\nTo: evil@example.com\r\n\r\nHi\r\n", 'invalidEmail'],
			// MimeDecode keeps the first From, the recipient could see the second
			'two From headers' => ["From: owner@example.com\r\nFrom: evil@example.com\r\nTo: bob@example.com\r\n\r\nHi\r\n", 'invalidEmail'],
			'two Sender headers' => ["From: owner@example.com\r\nSender: owner@example.com\r\nsender: evil@example.com\r\nTo: bob@example.com\r\n\r\nHi\r\n", 'invalidEmail'],
		];
	}

	/**
	 * The headers are checked like sendMime() reads them, before the SMTP server is used: its port is closed
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('unsendableSources')]
	public function testUnsendable(string $source, string $type): void
	{
		$this->serveImap($this->imapConnection(fn() => $this->fetchSource(5, $source)));
		$this->actAs('user');
		$result = $this->set(['create' => ['s1' => $this->submission()]]);
		$this->assertReplayComplete($this->imap);
		$this->assertSetError($result, 'notCreated', 's1', $type);
	}

	/**
	 * A sent message can't be cancelled. Destroying removes the record, with "Use account".
	 */
	public function testUpdateAndDestroy(): void
	{
		$this->actAs('admin');
		$submission = EmailSubmissionModel::record($this->account, $this->identity, Email::findById($this->draftId),
			['mailFrom' => ['email' => 'owner@example.com', 'parameters' => null], 'rcptTo' => []]);

		$this->actAs('reader');
		$result = $this->set(['update' => [$submission->id => ['undoStatus' => 'canceled']], 'destroy' => [$submission->id]]);
		$this->assertSetError($result, 'notUpdated', $submission->id, 'cannotUnsend');
		$this->assertSetError($result, 'notDestroyed', $submission->id, 'forbidden');

		$this->actAs('stranger');
		$this->assertSetError($this->set(['destroy' => [$submission->id]]), 'notDestroyed', $submission->id, 'notFound');

		$this->actAs('user');
		$result = $this->set(['destroy' => [$submission->id]]);
		$this->assertSame([$submission->id], $result['destroyed']);
		$this->assertNull(EmailSubmissionModel::findById($submission->id));
	}
}
