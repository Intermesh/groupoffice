<?php

namespace go\modules\community\activesync;

use ContentParameters;
use EmailChanges;
use EmailStore;
use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\Identity;
use go\modules\community\email\sync\EmailIndex;
use IImportChanges;
use PHPUnit\Framework\TestCase;
use StatusException;
use SyncMail;

require_once __DIR__ . '/../email/fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../email/fixtures/ImapReplayTrait.php';

/**
 * ActiveSync mail from the index of the e-mail module: folders, changes from the change log, changes from the phone
 *
 * The account of the fixture points to a closed port, so a test without {@see serve()} proves that nothing connects to
 * the mail server.
 */
class EmailStoreTest extends TestCase
{
	use AccountFixtureTrait;
	use ImapReplayTrait;

	private static ?int $errorReporting = null;

	private int $inboxId;

	private int $archiveId;

	private int $trashId;

	/**
	 * @var array<string, int> E-mail IDs: "old" (INBOX UID 5, 2026-12-01, $seen), "new" (INBOX UID 6, 2026-12-15) and
	 *   "archived" (Archive UID 3)
	 */
	private array $emails = [];

	public static function setUpBeforeClass(): void
	{
		// see CalendarPrivateEventTest: Z-Push isn't written for the error handler of GroupOffice
		self::$errorReporting = error_reporting(E_ALL & ~E_DEPRECATED);
		if (!defined('ZPUSH_VERSION')) {
			require_once __DIR__ . '/../../../../../www/modules/z-push/bootstrap.php';
		}
		if (!class_exists(EmailStore::class, false)) {
			require_once __DIR__ . '/../../../../../www/modules/z-push/backend/go/autoload.php';
		}
		if (!class_exists(\ZLog::class, false)) {
			class_exists(\ZLog::class);
			restore_error_handler();
		}
		(new \ReflectionProperty(\ZLog::class, 'logger'))->setValue(null, new class extends \Log {
			public function Log($loglevel, $message) {}
			protected function Write($loglevel, $message) {}
			public function WriteForUser($loglevel, $message) {}
		});
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
		if (isset(self::$errorReporting)) {
			error_reporting(self::$errorReporting);
		}
	}

	protected function setUp(): void
	{
		error_reporting(E_ALL & ~E_DEPRECATED);
		$this->setUpAccount();

		$this->inboxId = $this->addMailbox('INBOX', 'inbox');
		$this->archiveId = $this->addMailbox('Archive', 'archive');
		$this->trashId = $this->addMailbox('Trash', 'trash');

		$index = $this->index();
		$this->emails['old'] = $index->addMessage($this->inboxId, $this->message(5, ['\Seen'], '2026-12-01 10:00:00'));
		$this->emails['new'] = $index->addMessage($this->inboxId, $this->message(6, [], '2026-12-15 10:00:00'));
		$this->emails['archived'] = $index->addMessage($this->archiveId, $this->message(3, [], '2026-12-10 10:00:00'));
		$index->flush();

		foreach (self::$users as $user) {
			go()->getDbConnection()->replace('sync_settings', ['user_id' => $user->id, 'account_id' => $this->account->id])->execute();
		}
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		(new \ReflectionProperty(\Request::class, 'asProtocolVersion'))->setValue(null, null);
		$this->stopServer();
		go()->getDbConnection()->delete('sync_settings', ['account_id' => $this->account->id])->execute();
		$this->tearDownAccount();
	}

	private function index(): EmailIndex
	{
		return new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
	}

	private function addMailbox(string $name, ?string $role, ?int $parentId = null, ?string $imapName = null): int
	{
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => $name, 'imapName' => $imapName ?? $name, 'role' => $role,
			'delimiter' => '/', 'parentId' => $parentId,
		])->execute();
		return (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	private function message(int $uid, array $flags, string $date, ?string $serverId = null): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = $flags;
		$message->internaldate = new DateTime($date);
		$message->size = 100;
		$message->subject = 'Message ' . $uid;
		$message->from = new Address('alice@example.com');
		$message->emailId = $serverId;
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		return $message;
	}

	/**
	 * A store that doesn't read the bodies from the mail server
	 */
	private function store(): EmailStore
	{
		return new class extends EmailStore {
			public function GetMessage($folderid, $id, $contentparameters)
			{
				$message = new SyncMail();
				$message->subject = 'Message ' . $id;
				return $message;
			}
		};
	}

	private function contentParameters(int|false $filterType = false): ContentParameters
	{
		$cpo = new ContentParameters();
		$cpo->SetContentClass('Email');
		if ($filterType !== false) {
			$cpo->SetFilterType($filterType);
		}
		return $cpo;
	}

	/**
	 * Export the changes of a folder to a recording importer
	 *
	 * @param int|null $max Synchronize at most this many changes, like a window size
	 * @return array{0: array, 1: list<array>} The new state and the calls of the importer
	 */
	private function export(EmailStore $store, int $folderId, mixed $state, ContentParameters $cpo, ?int $max = null, mixed $moveState = false): array
	{
		$importer = new class implements IImportChanges {
			public array $calls = [];
			public function Config($state, $flags = 0) { return true; }
			public function ConfigContentParameters($contentparameters) { return true; }
			public function GetState() { return []; }
			public function SetMoveStates($srcState, $dstState = null) { return true; }
			public function GetMoveStates() { return [false, false]; }
			public function LoadConflicts($contentparameters, $state) { return true; }
			public function ImportMessageChange($id, $message) { $this->calls[] = ['change', $id, $message->flags ?? null]; return true; }
			public function ImportMessageDeletion($id, $asSoftDelete = false) { $this->calls[] = ['delete', $id]; return true; }
			public function ImportMessageReadFlag($id, $flags, $categories = []) { $this->calls[] = ['flags', $id, $flags]; return true; }
			public function ImportMessageMove($id, $newfolder) { return true; }
			public function ImportFolderChange($folder) { return true; }
			public function ImportFolderDeletion($folder) { return true; }
		};
		$exporter = $store->GetExporter((string) $folderId);
		$exporter->Config($state);
		$exporter->SetMoveStates($moveState);
		$exporter->ConfigContentParameters($cpo);
		$exporter->InitializeExporter($importer);
		$i = 0;
		while (($max === null || $i++ < $max) && $exporter->Synchronize() !== false) {
		}
		return [$exporter->GetState(), $importer->calls];
	}

	public function testFolders(): void
	{
		$this->actAs('owner');
		$store = $this->store();

		$folders = $store->GetFolderList();
		$this->assertEqualsCanonicalizing([(string) $this->inboxId, (string) $this->archiveId, (string) $this->trashId], array_column($folders, 'id'));
		$this->assertSame(SYNC_FOLDER_TYPE_INBOX, $store->GetFolder($this->inboxId)->type);
		$this->assertSame(SYNC_FOLDER_TYPE_USER_MAIL, $store->GetFolder($this->archiveId)->type);
		$this->assertSame(SYNC_FOLDER_TYPE_WASTEBASKET, $store->GetFolder($this->trashId)->type);
		$this->assertSame('0', $store->GetFolder($this->inboxId)->parentid);
	}

	/**
	 * A user who may not read the account of the sync settings gets nothing
	 */
	public function testStrangerSeesNothing(): void
	{
		$this->actAs('stranger');
		$store = $this->store();
		$this->assertNull($store->account());
		$this->assertSame([], $store->GetFolderList());
		$this->assertFalse($store->GetFolder($this->inboxId));
		$this->assertFalse($store->GetMessageList($this->inboxId, 0));

		$this->expectException(StatusException::class);
		$this->export($store, $this->inboxId, [], $this->contentParameters());
	}

	/**
	 * The first sync lists the folder, the next ones only what the change log has since then
	 */
	public function testChangesFromTheChangeLog(): void
	{
		$this->actAs('owner');
		$store = $this->store();
		$cpo = $this->contentParameters();

		[$state, $calls] = $this->export($store, $this->inboxId, '', $cpo);
		// the newest first
		$this->assertSame([
			['change', (string) $this->emails['new'], SYNC_NEWMESSAGE],
			['change', (string) $this->emails['old'], SYNC_NEWMESSAGE],
		], $calls);
		$this->assertSame(Email::entityType()->getHighestModSeq(), $state['modSeq']);
		$this->assertSame([$this->emails['new'] => 0, $this->emails['old'] => EmailStore::SEEN], $state['items']);

		// nothing changed
		[$state, $calls] = $this->export($store, $this->inboxId, $state, $cpo);
		$this->assertSame([], $calls);

		// read, flagged, moved out, and a new message; and a change in another folder
		$index = $this->index();
		$index->setKeywords([$this->emails['old'] => [], $this->emails['archived'] => ['$seen']]);
		$index->setKeywords([$this->emails['new'] => ['$flagged']]);
		$moved = $index->addMessage($this->inboxId, $this->message(7, ['\Seen'], '2026-12-16 10:00:00'));
		$index->flush();

		[$state, $calls] = $this->export($store, $this->inboxId, $state, $cpo);
		$this->assertEqualsCanonicalizing([
			['flags', (string) $this->emails['old'], 0],
			['change', (string) $this->emails['new'], null],
			['change', (string) $moved, SYNC_NEWMESSAGE],
		], $calls);

		$index->moveLocation($this->inboxId, 7, $this->archiveId, 20);
		$index->flush();
		[$state, $calls] = $this->export($store, $this->inboxId, $state, $cpo);
		$this->assertSame([['delete', (string) $moved]], $calls);
		$this->assertArrayNotHasKey($moved, $state['items']);
	}

	/**
	 * With a window size the phone gets the changes in several syncs: the state isn't up to date before the last
	 */
	public function testWindowSize(): void
	{
		$this->actAs('owner');
		$store = $this->store();
		$cpo = $this->contentParameters();

		[$state, $calls] = $this->export($store, $this->inboxId, '', $cpo, 1);
		$this->assertCount(1, $calls);
		$this->assertNull($state['modSeq']);

		[$state, $calls] = $this->export($store, $this->inboxId, $state, $cpo, 1);
		$this->assertSame([['change', (string) $this->emails['old'], SYNC_NEWMESSAGE]], $calls);
		$this->assertNotNull($state['modSeq']);
	}

	/**
	 * Only messages of the period that the phone syncs. Another period lists the folder again.
	 */
	public function testPeriod(): void
	{
		$this->actAs('owner');
		$store = $this->store();

		$this->setReceivedAt('new', '-2 days');
		$this->setReceivedAt('old', '-20 days');

		[$state, $calls] = $this->export($store, $this->inboxId, '', $this->contentParameters(SYNC_FILTERTYPE_1WEEK));
		$this->assertSame([['change', (string) $this->emails['new'], SYNC_NEWMESSAGE]], $calls);

		[$state, $calls] = $this->export($store, $this->inboxId, $state, $this->contentParameters(SYNC_FILTERTYPE_1MONTH));
		$this->assertSame([['change', (string) $this->emails['old'], SYNC_NEWMESSAGE]], $calls);

		// a message that is older than the period now is removed from the phone
		$this->setReceivedAt('new', '-40 days');
		[, $calls] = $this->export($store, $this->inboxId, $state, $this->contentParameters(SYNC_FILTERTYPE_1MONTH));
		$this->assertSame([['delete', (string) $this->emails['new']]], $calls);
	}

	private function setReceivedAt(string $email, string $when): void
	{
		go()->getDbConnection()->update('email_email', ['receivedAt' => new DateTime($when)], ['id' => $this->emails[$email]])->execute();
	}

	/**
	 * A state that the change log doesn't go back to anymore lists the folder, and sends only what the phone misses
	 */
	public function testOldStateListsTheFolder(): void
	{
		$this->actAs('owner');
		$store = $this->store();
		$cpo = $this->contentParameters();

		[$state] = $this->export($store, $this->inboxId, '', $cpo);
		unset($state['items'][$this->emails['old']]);
		$state['items'][999999999] = 0;
		$state['modSeq'] = Email::entityType()->getHighestModSeq() + 1000;

		[, $calls] = $this->export($store, $this->inboxId, $state, $cpo);
		$this->assertEqualsCanonicalizing([
			['delete', '999999999'],
			['change', (string) $this->emails['old'], SYNC_NEWMESSAGE],
		], $calls);
	}

	/**
	 * A move from the phone isn't sent back: the move states tell both folders
	 */
	public function testMoveStates(): void
	{
		$this->actAs('owner');
		$store = $this->store();
		$cpo = $this->contentParameters();
		[$inboxState] = $this->export($store, $this->inboxId, '', $cpo);
		[$archiveState] = $this->export($store, $this->archiveId, '', $cpo);

		$index = $this->index();
		$index->moveLocation($this->inboxId, 6, $this->archiveId, 21);
		$index->flush();

		[, $calls] = $this->export($store, $this->inboxId, $inboxState, $cpo, null, ['added' => [], 'removed' => [$this->emails['new']]]);
		$this->assertSame([], $calls);
		[$archiveState, $calls] = $this->export($store, $this->archiveId, $archiveState, $cpo, null, ['added' => [$this->emails['new']], 'removed' => []]);
		$this->assertSame([], $calls);
		$this->assertArrayHasKey($this->emails['new'], $archiveState['items']);
	}

	/**
	 * Marking as read from the phone goes to the mail server and the index, and isn't sent back
	 */
	public function testReadFlagFromThePhone(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 +FLAGS.SILENT (\Seen)'),
		));
		$this->actAs('delegate');
		$store = $this->store();
		$cpo = $this->contentParameters();
		[$state] = $this->export($store, $this->inboxId, '', $cpo);

		$importer = $store->GetImporter((string) $this->inboxId);
		$importer->Config($state);
		$importer->ConfigContentParameters($cpo);
		$this->assertTrue($importer->ImportMessageReadFlag((string) $this->emails['new'], 1));
		$this->assertReplayComplete();

		$this->assertSame(['$seen' => true], (array) Email::findById($this->emails['new'])->getKeywords());
		[, $calls] = $this->export($store, $this->inboxId, $importer->GetState(), $cpo);
		$this->assertSame([], $calls);
	}

	/**
	 * Read permission doesn't allow marking as read, "Delegated" doesn't allow deleting. Nothing connects.
	 */
	public function testPermissions(): void
	{
		$this->actAs('reader');
		$store = $this->store();
		try {
			$store->SetReadFlag($this->inboxId, $this->emails['new'], 1, $this->contentParameters());
			$this->fail('A reader may not mark as read');
		} catch (StatusException $e) {
		}

		$this->actAs('delegate');
		$store = $this->store();
		try {
			$store->DeleteMessage($this->inboxId, $this->emails['new'], $this->contentParameters());
			$this->fail('A delegate may not delete');
		} catch (StatusException $e) {
		}
		try {
			$store->MoveMessage($this->inboxId, $this->emails['new'], $this->archiveId, $this->contentParameters());
			$this->fail('A delegate may not move');
		} catch (StatusException $e) {
		}
		try {
			$store->SendMail((object) ['mime' => "From: owner@example.com\r\nTo: bob@example.com\r\nSubject: Hi\r\n\r\nHello\r\n"]);
			$this->fail('A delegate may not send');
		} catch (StatusException $e) {
			$this->assertSame(SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED, $e->getCode());
		}
		$this->assertSame([], (array) Email::findById($this->emails['new'])->getKeywords());
	}

	/**
	 * A message from the phone is moved to the trash, or deleted when it's in the trash
	 */
	public function testDeleteMovesToTheTrash(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 +FLAGS.SILENT (\Seen)'),
			$this->command('UID MOVE 6 "Trash"', "* OK [COPYUID 1 6 30] Moved\r\n* 2 EXPUNGE\r\n"),
		));
		$this->actAs('user');
		$this->assertTrue($this->store()->DeleteMessage($this->inboxId, $this->emails['new'], $this->contentParameters()));
		$this->assertReplayComplete();
		$this->assertSame([(string) $this->trashId => true], Email::findById($this->emails['new'])->getMailboxIds());
	}

	public function testMoveKeepsTheOtherMailboxes(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID MOVE 6 "Archive"', "* OK [COPYUID 1 6 22] Moved\r\n* 2 EXPUNGE\r\n"),
		));
		$this->actAs('user');
		$this->assertSame((string) $this->emails['new'],
			$this->store()->MoveMessage($this->inboxId, $this->emails['new'], $this->archiveId, $this->contentParameters()));
		$this->assertReplayComplete();
		$this->assertSame([(string) $this->archiveId => true], Email::findById($this->emails['new'])->getMailboxIds());
	}

	const STRUCTURE = '(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)' .
		'("text" "html" ("charset" "utf-8") NIL NIL "7bit" 12 1 NIL NIL NIL NIL) "alternative" ("boundary" "a") NIL NIL NIL)' .
		'("application" "pdf" ("name" "order.pdf") NIL NIL "base64" 12 NIL ("attachment" ("filename" "order.pdf")) NIL NIL) "mixed" ("boundary" "m") NIL NIL NIL';

	private static function literal(string $data): string
	{
		return '{' . strlen($data) . "}\r\n" . $data;
	}

	/**
	 * An attachment above zpush2_max_attachmentsize isn't synchronized, but named below the body
	 */
	public function testTooBigAttachment(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 6 (BODYSTRUCTURE)', "* 2 FETCH (UID 6 BODYSTRUCTURE (" . self::STRUCTURE . "))\r\n"),
			$this->command('UID FETCH 6 BODY.PEEK[1.1]', "* 2 FETCH (UID 6 BODY[1.1] " . self::literal('Hello') . ")\r\n"),
		));
		$property = new \ReflectionProperty(\go\core\App::class, 'config');
		$config = $property->getValue(go());
		$property->setValue(go(), array_merge($config, ['zpush2_max_attachmentsize' => 5]));
		try {
			$message = $this->readMessage(SYNC_BODYPREFERENCE_PLAIN);
		} finally {
			$property->setValue(go(), $config);
		}
		$this->assertSame([], $message->asattachments);
		$this->assertStringContainsString("Hello\r\n\r\nThe following attachments were too big to synchronize:\r\n- order.pdf (", stream_get_contents($message->asbody->data));
	}

	private function readMessage(int $bodyPreference): SyncMail
	{
		(new \ReflectionProperty(\Request::class, 'asProtocolVersion'))->setValue(null, '14.1');
		$cpo = $this->contentParameters();
		$cpo->BodyPreference($bodyPreference);
		$this->actAs('reader');
		$message = (new EmailStore())->GetMessage($this->inboxId, $this->emails['new'], $cpo);
		$this->assertReplayComplete();
		$this->assertInstanceOf(SyncMail::class, $message);
		return $message;
	}

	/**
	 * Only the HTML body is fetched, and the attachment is referred to by the message and its section
	 */
	public function testHtmlMessage(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 6 (BODYSTRUCTURE)', "* 2 FETCH (UID 6 BODYSTRUCTURE (" . self::STRUCTURE . "))\r\n"),
			$this->command('UID FETCH 6 BODY.PEEK[1.2]', "* 2 FETCH (UID 6 BODY[1.2] " . self::literal('<p>Hello</p>') . ")\r\n"),
		));
		$message = $this->readMessage(SYNC_BODYPREFERENCE_HTML);

		$this->assertSame('Message 6', $message->subject);
		$this->assertSame(0, $message->read);
		$this->assertSame('alice@example.com', $message->from);
		$this->assertSame(SYNC_BODYPREFERENCE_HTML, $message->asbody->type);
		$this->assertSame('<p>Hello</p>', stream_get_contents($message->asbody->data));
		$this->assertCount(1, $message->asattachments);
		$this->assertSame('order.pdf', $message->asattachments[0]->displayname);
		$this->assertSame($this->emails['new'] . ':2', $message->asattachments[0]->filereference);
	}

	/**
	 * The MIME source as it is, so the phone decrypts or verifies an S/MIME message itself
	 */
	public function testMimeMessage(): void
	{
		$source = "From: alice@example.com\r\nContent-Type: application/pkcs7-mime; smime-type=enveloped-data\r\n\r\nMIAGCSqGSIb3DQEHA6CAMIACAQAx\r\n";
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 6 (BODYSTRUCTURE)', "* 2 FETCH (UID 6 BODYSTRUCTURE (\"application\" \"pkcs7-mime\" (\"smime-type\" \"enveloped-data\") NIL NIL \"base64\" 30 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 6 BODY.PEEK[]', "* 2 FETCH (UID 6 BODY[] " . self::literal($source) . ")\r\n"),
		));
		$message = $this->readMessage(SYNC_BODYPREFERENCE_MIME);

		$this->assertSame(SYNC_BODYPREFERENCE_MIME, $message->asbody->type);
		$this->assertSame($source, stream_get_contents($message->asbody->data));
	}

	/**
	 * Search in the subjects in the index, in one folder or in all folders of the account
	 */
	public function testSearch(): void
	{
		$this->actAs('reader');
		$store = new EmailStore();

		$cpo = new ContentParameters();
		$cpo->SetSearchFreeText('subject:"Message 6" OR "Message 6"');
		$cpo->SetSearchRange('0-9');
		$results = $store->GetMailboxSearchResults($cpo, 'e/');
		$this->assertSame(1, $results['searchtotal']);
		$this->assertSame('0-1', $results['range']);
		$this->assertSame('e/' . $this->inboxId . ':' . $this->emails['new'], $results[0]['longid']);

		$cpo->SetSearchFreeText('Message');
		$cpo->SetSearchFolderid('e/' . $this->archiveId);
		$results = $store->GetMailboxSearchResults($cpo, 'e/');
		$this->assertSame(1, $results['searchtotal']);
		$this->assertSame((string) $this->emails['archived'], $results[0]['serverid']);

		// a folder of another account
		$cpo->SetSearchFolderid('e/999999999');
		$this->assertFalse($store->GetMailboxSearchResults($cpo, 'e/'));
	}

	/**
	 * The commands of creating a mailbox
	 */
	private function createCommands(string $name): array
	{
		return array_merge(
			$this->command('CREATE "' . $name . '"'),
			$this->command('LIST "" "' . $name . '"', "* LIST (\\HasNoChildren) \"/\" \"$name\"\r\n"),
			$this->command('SUBSCRIBE "' . $name . '"'),
		);
	}

	/**
	 * Let the account connect to IMAP connections that play these commands after the login, one after the other
	 *
	 * @param \Closure(): array ...$connections
	 */
	private function serveConnections(\Closure ...$connections): void
	{
		$transcript = [];
		foreach ($connections as $i => $commands) {
			$this->tag = 1;
			if ($i > 0) {
				$transcript[] = ['accept'];
			}
			array_push($transcript,
				['S', "* OK IMAP test server ready\r\n"], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 UIDPLUS MOVE] Logged in\r\n"],
				...$commands(),
				...$this->command('LOGOUT', "* BYE Logging out\r\n"),
			);
		}
		$transcript[] = ['wait', ''];
		$this->server = \go\base\mail\imap\ReplayServer::forTranscript($transcript);
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
	}

	private function assertFolderStatus(int $status, \Closure $change, ?string $message = null): void
	{
		try {
			$change();
			$this->fail('The change should fail with status ' . $status);
		} catch (StatusException $e) {
			$this->assertSame($status, $e->getCode(), $e->getMessage());
			if (isset($message)) {
				$this->assertStringContainsString($message, $e->getMessage());
			}
		}
	}

	public function testCreateFolder(): void
	{
		$this->serveConnections(fn() => $this->createCommands('Clients'), fn() => $this->createCommands('Archive/2026'));
		$this->actAs('user');
		$store = $this->store();

		$top = $store->ChangeFolder('0', false, 'Clients', SYNC_FOLDER_TYPE_USER_MAIL);
		$sub = $store->ChangeFolder((string) $this->archiveId, false, '2026', SYNC_FOLDER_TYPE_USER_MAIL);
		$this->assertReplayComplete();

		$this->assertSame(['id' => $top['id'], 'parent' => '0', 'mod' => 'Clients'], $top);
		$this->assertSame((string) $this->archiveId, $sub['parent']);
		$this->assertSame(SYNC_FOLDER_TYPE_USER_MAIL, $store->GetFolder($sub['id'])->type);
	}

	public function testRenameAndMoveFolder(): void
	{
		$projects = $this->addMailbox('Projects', null);
		$year = $this->addMailbox('2026', null, $projects, 'Projects/2026');
		$this->serveConnections(fn() => $this->command('RENAME "Projects" "Work"'), fn() => $this->command('RENAME "Work/2026" "2026"'));
		$this->actAs('user');
		$store = $this->store();

		$this->assertSame(['id' => (string) $projects, 'parent' => '0', 'mod' => 'Work'], $store->ChangeFolder('0', (string) $projects, 'Work', SYNC_FOLDER_TYPE_USER_MAIL));
		$this->assertSame(['id' => (string) $year, 'parent' => '0', 'mod' => '2026'], $store->ChangeFolder('0', (string) $year, '2026', SYNC_FOLDER_TYPE_USER_MAIL));
		$this->assertReplayComplete();
	}

	/**
	 * Errors as FolderSync status, before anything connects to the mail server
	 */
	public function testFolderErrors(): void
	{
		$this->actAs('user');
		$store = $this->store();
		$this->assertFolderStatus(SYNC_FSSTATUS_FOLDEREXISTS, fn() => $store->ChangeFolder('0', false, 'Archive', SYNC_FOLDER_TYPE_USER_MAIL));
		$this->assertFolderStatus(SYNC_FSSTATUS_SYSTEMFOLDER, fn() => $store->ChangeFolder('0', (string) $this->inboxId, 'Post', SYNC_FOLDER_TYPE_INBOX));
		$this->assertFolderStatus(SYNC_FSSTATUS_SYSTEMFOLDER, fn() => $store->DeleteFolder((string) $this->archiveId, '0'));
		$this->assertFolderStatus(SYNC_FSSTATUS_PARENTNOTFOUND, fn() => $store->ChangeFolder('999999999', false, 'New', SYNC_FOLDER_TYPE_USER_MAIL));
		$this->assertFolderStatus(SYNC_FSSTATUS_FOLDERDOESNOTEXIST, fn() => $store->DeleteFolder('999999999', '0'));

		// "Use account" is needed
		$this->actAs('delegate');
		$store = $this->store();
		$this->assertFolderStatus(SYNC_FSSTATUS_SERVERERROR, fn() => $store->ChangeFolder('0', false, 'New', SYNC_FOLDER_TYPE_USER_MAIL), 'Permission denied');
		$projects = $this->addMailbox('Projects', null);
		$this->assertFolderStatus(SYNC_FSSTATUS_SERVERERROR, fn() => $store->DeleteFolder((string) $projects, '0'), 'Permission denied');
		$this->assertFolderStatus(SYNC_FSSTATUS_SERVERERROR, fn() => $store->ChangeFolder('0', (string) $projects, 'Work', SYNC_FOLDER_TYPE_USER_MAIL), 'Permission denied');
		$this->assertNotNull($store->mailbox($projects));
	}

	/**
	 * A folder is moved into the trash with its subfolders and messages, with a number when the trash has one with its
	 * name
	 */
	public function testDeleteFolderMovesItToTheTrash(): void
	{
		$projects = $this->addMailbox('Projects', null);
		$year = $this->addMailbox('2026', null, $projects, 'Projects/2026');
		$this->addMailbox('Projects', null, $this->trashId, 'Trash/Projects');
		$this->serve(fn() => $this->command('RENAME "Projects" "Trash/Projects (2)"'));
		$this->actAs('user');
		$store = $this->store();
		$this->assertTrue($store->DeleteFolder((string) $projects, '0'));
		$this->assertReplayComplete();

		$folder = $store->GetFolder($projects);
		$this->assertSame((string) $this->trashId, $folder->parentid);
		$this->assertSame('Projects (2)', $folder->displayname);
		$this->assertSame((string) $projects, $store->GetFolder($year)->parentid);
		$this->assertSame('Trash/Projects (2)/2026', go()->getDbConnection()->selectSingleValue('imapName')->from('email_mailbox')->where(['id' => $year])->single());
	}

	/**
	 * A folder in the trash is deleted with its subfolders and messages
	 */
	public function testDeleteFolderInTheTrash(): void
	{
		$projects = $this->addMailbox('Projects', null, $this->trashId, 'Trash/Projects');
		$year = $this->addMailbox('2026', null, $projects, 'Trash/Projects/2026');
		$this->serve(fn() => array_merge(
			$this->command('UNSUBSCRIBE "Trash/Projects/2026"'),
			$this->command('DELETE "Trash/Projects/2026"'),
			$this->command('UNSUBSCRIBE "Trash/Projects"'),
			$this->command('DELETE "Trash/Projects"'),
		));
		$this->actAs('user');
		$store = $this->store();
		$this->assertTrue($store->DeleteFolder((string) $projects, (string) $this->trashId));
		$this->assertReplayComplete();
		$this->assertNull($store->mailbox($projects));
		$this->assertNull($store->mailbox($year));
	}

	/**
	 * A message of a folder of another account isn't found, also with its ID
	 */
	public function testOtherAccount(): void
	{
		$this->actAs('owner');
		$store = $this->store();
		$this->assertFalse($store->StatMessage($this->inboxId, 999999999));
		$this->assertFalse($store->StatMessage(999999999, $this->emails['new']));
		$this->assertFalse($store->GetMessageList(999999999, 0));
	}

	/**
	 * The phone's From is replaced with the default identity when it isn't an address of the account, in the header only
	 */
	public function testFromIsAnIdentity(): void
	{
		$source = "From: Someone <someone@example.com>\r\n\tcontinued\r\nTo: bob@example.com\r\nSubject: Hi\r\n\r\nFrom: not a header\r\n";
		$replaced = EmailStore::withFrom($source, $this->identity);
		$this->assertSame("From: \"Owner\" <owner@example.com>\r\nTo: bob@example.com\r\nSubject: Hi\r\n\r\nFrom: not a header\r\n", $replaced);

		$own = "From: Me <OWNER@example.com>\r\nTo: bob@example.com\r\n\r\nHello\r\n";
		$this->assertSame($own, EmailStore::withFrom($own, $this->identity));
	}

	/**
	 * The message of the phone is put in the sent folder, with the address of the identity, and sent with
	 * EmailSubmission/set
	 */
	public function testSendMail(): void
	{
		$sentId = $this->addMailbox('Sent', 'sent');
		$time = time() - 60;
		$phone = "From: Someone <phone@example.com>\r\nTo: bob@example.com\r\nSubject: From the phone\r\n" .
			"Date: " . gmdate('D, d M Y H:i:s', $time) . " +0000\r\nMessage-ID: <phone@example.com>\r\n\r\nHello Bob\r\n";
		$sent = str_replace("From: Someone <phone@example.com>", 'From: "Owner" <owner@example.com>', $phone);
		$date = gmdate('d-M-Y H:i:s', $time) . ' +0000';
		$headers = "Subject: From the phone\r\nFrom: owner@example.com\r\nTo: bob@example.com\r\nMessage-ID: <phone@example.com>\r\n\r\n";

		$this->tag = 1;
		$login = fn() => [['S', "* OK IMAP test server ready\r\n"], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 UIDPLUS MOVE] Logged in\r\n"]];
		$transcript = array_merge(
			$login(),
			$this->select('Sent'),
			[['C', "A3 APPEND \"Sent\" (\\Seen) \"$date\" {" . strlen($sent) . "}\r\n"], ['S', "+ Ready for literal data\r\n"],
				['C', $sent . "\r\n"], ['S', "A3 OK [APPENDUID 1 9] Append completed.\r\n"]],
		);
		$this->tag = 3;
		$transcript = array_merge($transcript,
			$this->command('UID FETCH 9 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)])',
				"* 1 FETCH (UID 9 FLAGS (\\Seen) INTERNALDATE \"$date\" RFC822.SIZE " . strlen($sent) .
				" BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 11 1 NIL NIL NIL NIL)" .
				" BODY[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)] " . self::literal($headers) . ")\r\n"),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
			[['accept']],
		);
		$this->tag = 1;
		$transcript = array_merge($transcript,
			$login(),
			$this->select('Sent', 1),
			$this->command('UID FETCH 9 (BODYSTRUCTURE)', "* 1 FETCH (UID 9 BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 11 1 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 9 BODY.PEEK[]', "* 1 FETCH (UID 9 BODY[] " . self::literal($sent) . ")\r\n"),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
			[['wait', '']],
		);
		$this->server = \go\base\mail\imap\ReplayServer::forTranscript($transcript);
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();

		$hostname = (new \ReflectionMethod(\PHPMailer\PHPMailer\PHPMailer::class, 'serverHostname'))->invoke(new \PHPMailer\PHPMailer\PHPMailer());
		$smtp = \go\base\mail\imap\ReplayServer::forTranscript([
			['S', "220 smtp.example.com ESMTP test\r\n"],
			['C', "EHLO $hostname\r\n"], ['S', "250-smtp.example.com\r\n250 AUTH PLAIN\r\n"],
			['C', "AUTH PLAIN\r\n"], ['S', "334 \r\n"],
			['C', base64_encode("\0owner\0smtp-secret") . "\r\n"], ['S', "235 2.7.0 Authentication successful\r\n"],
			['C', "MAIL FROM:<owner@example.com>\r\n"], ['S', "250 2.1.0 Ok\r\n"],
			['C', "RCPT TO:<bob@example.com>\r\n"], ['S', "250 2.1.5 Ok\r\n"],
			['C', "DATA\r\n"], ['S', "354 End data with <CR><LF>.<CR><LF>\r\n"],
			['C', $sent . ".\r\n"], ['S', "250 2.0.0 Ok: queued\r\n"],
			['C', "RSET\r\n"], ['S', "250 2.0.0 Ok\r\n"],
			['C', "QUIT\r\n"], ['S', "221 2.0.0 Bye\r\n"],
			['wait', ''],
		]);
		go()->getDbConnection()->update('em_accounts', ['smtp_port' => $smtp->port], ['id' => $this->account->id])->execute();

		try {
			$this->actAs('user');
			$this->assertTrue((new EmailStore())->SendMail((object) ['mime' => $phone]));
			$this->assertReplayComplete();
			$log = $smtp->finish();
			$this->assertStringContainsString('replay complete', $log, $log);
		} finally {
			$smtp->stop();
		}

		$emailId = go()->getDbConnection()->selectSingleValue('emailId')->from('email_map')->where(['mailboxId' => $sentId, 'uid' => 9])->single();
		$this->assertNotNull($emailId);
		$this->assertSame(['$seen' => true], (array) Email::findById($emailId)->getKeywords());
		$this->assertSame(1, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('email_submission')->where(['emailId' => $emailId])->single());
	}

	/**
	 * A SmartReply without ReplaceMime gets the original below the text of the phone, from the identity
	 */
	public function testReplyWithTheOriginal(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 5 (BODYSTRUCTURE)', "* 1 FETCH (UID 5 BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 13 1 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 5 BODY.PEEK[1]', "* 1 FETCH (UID 5 BODY[1] " . self::literal("Original <text>") . ")\r\n"),
		));
		$this->actAs('user');
		$store = new EmailStore();
		$phone = "From: Someone <phone@example.com>\r\nTo: alice@example.com\r\nSubject: Re: Message 5\r\n\r\nMy answer\r\n";
		$original = Email::findById($this->emails['old']);

		$source = (new \ReflectionMethod(EmailStore::class, 'withOriginal'))->invoke($store, $phone, $original, $this->identity, false);
		$store->Logoff();
		$this->assertReplayComplete();

		$this->assertStringContainsString('From: Owner <owner@example.com>', $source);
		$this->assertStringContainsString('Subject: Re: Message 5', $source);
		$html = quoted_printable_decode($source);
		$this->assertStringContainsString('My answer', $html);
		$this->assertStringContainsString('<blockquote type="cite">Original &lt;text&gt;</blockquote>', $html);
	}

	/**
	 * Accepting the invitation of a message in the inbox puts the event in the calendar with the response, sends the
	 * response to the organizer and moves the message to the trash
	 */
	public function testMeetingResponse(): void
	{
		$user = self::$users['user'];
		$uid = uniqid('emailstore-invite');
		$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nUID:$uid\r\n" .
			"DTSTAMP:20261201T100000Z\r\nDTSTART:20271001T100000Z\r\nDTEND:20271001T110000Z\r\nSUMMARY:Planning\r\n" .
			"ORGANIZER;CN=Alice:mailto:alice@example.com\r\n" .
			"ATTENDEE;CN=User;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:" . $user->email . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
		$this->serveConnections(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 6 (BODYSTRUCTURE)', "* 2 FETCH (UID 6 BODYSTRUCTURE ((\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 10 1 NIL NIL NIL NIL)" .
				"(\"TEXT\" \"CALENDAR\" (\"CHARSET\" \"utf-8\" \"METHOD\" \"REQUEST\") NIL NIL \"7BIT\" " . strlen($ics) . " 9 NIL NIL NIL NIL) \"MIXED\" (\"BOUNDARY\" \"b\") NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 6 BODY.PEEK[2]', "* 2 FETCH (UID 6 BODY[2] " . self::literal($ics) . ")\r\n"),
		), fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID STORE 6 +FLAGS.SILENT (\Seen)'),
			$this->command('UID MOVE 6 "Trash"', "* OK [COPYUID 1 6 30] Moved\r\n* 2 EXPUNGE\r\n"),
		));

		// the response to the organizer, from the system mail server
		$settings = go()->getSettings();
		$smtpSettings = [$settings->smtpHost, $settings->smtpPort, $settings->smtpUsername, $settings->smtpEncryption];
		$smtp = \go\base\mail\imap\ReplayServer::forTranscript([
			['S', "220 smtp.example.com ESMTP test\r\n"],
			['C~', '/^EHLO /'], ['S', "250 smtp.example.com\r\n"],
			['C~', '/^MAIL FROM:/'], ['S', "250 2.1.0 Ok\r\n"],
			['C', "RCPT TO:<alice@example.com>\r\n"], ['S', "250 2.1.5 Ok\r\n"],
			['C', "DATA\r\n"], ['S', "354 End data with <CR><LF>.<CR><LF>\r\n"],
			['C.', "PARTSTAT=ACCEPTED"], ['S', "250 2.0.0 Ok: queued\r\n"],
			['C', "RSET\r\n"], ['S', "250 2.0.0 Ok\r\n"],
			['C', "QUIT\r\n"], ['S', "221 2.0.0 Bye\r\n"],
			['wait', ''],
		]);
		$settings->smtpHost = '127.0.0.1';
		$settings->smtpPort = $smtp->port;
		$settings->smtpUsername = null;
		$settings->smtpEncryption = null;

		go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
		self::grantModuleRights('community', 'calendar', $user, []);
		try {
			$this->actAs('user');
			$eventId = (new EmailStore())->MeetingResponse((string) $this->emails['new'], (string) $this->inboxId, 1, null);
			$this->assertReplayComplete();
			$log = $smtp->finish();
			$this->assertStringContainsString('replay complete', $log, $log);

			$event = \go\modules\community\calendar\model\CalendarEvent::findById($eventId);
			$this->assertSame($uid, $event->uid);
			$this->assertSame(\go\modules\community\calendar\model\Participant::Accepted, $event->calendarParticipant()->participationStatus);
			$this->assertSame([(string) $this->trashId => true], Email::findById($this->emails['new'])->getMailboxIds());

			// a message without invitation
			$this->assertMeetingResponseFails(SYNC_MEETRESPSTATUS_INVALIDMEETREQ, '999999999');
		} finally {
			$smtp->stop();
			[$settings->smtpHost, $settings->smtpPort, $settings->smtpUsername, $settings->smtpEncryption] = $smtpSettings;
			\go\modules\community\calendar\model\CalendarEvent::$sendSchedulingMessages = false;
			go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
			$calendarIds = go()->getDbConnection()->selectSingleValue('id')->from('calendar_calendar')->where('ownerId', '=', $user->id)->all();
			if ($calendarIds) {
				\go\modules\community\calendar\model\Calendar::delete(['id' => $calendarIds]);
			}
			\go\modules\community\calendar\Module::onGarbageCollection();
			self::revokeModuleRights('community', 'calendar', $user);
		}
	}

	private function assertMeetingResponseFails(int $status, string $emailId): void
	{
		try {
			(new EmailStore())->MeetingResponse($emailId, (string) $this->inboxId, 1, null);
			$this->fail('The response should fail with status ' . $status);
		} catch (StatusException $e) {
			$this->assertSame($status, $e->getCode(), $e->getMessage());
		}
	}

	/**
	 * Emptying the trash deletes its messages and folders, and takes a message that is in another mailbox too only out
	 * of the trash
	 */
	public function testEmptyFolder(): void
	{
		$old = $this->addMailbox('Old', null, $this->trashId, 'Trash/Old');
		$index = $this->index();
		$trashed = $index->addMessage($this->trashId, $this->message(7, [], '2026-12-02 10:00:00'));
		$labelled = $index->addMessage($this->trashId, $this->message(8, [], '2026-12-03 10:00:00', 'label-8'));
		$index->addMessage($this->archiveId, $this->message(4, [], '2026-12-03 10:00:00', 'label-8'));
		$index->flush();

		$this->serveConnections(fn() => array_merge(
			$this->select('Trash'),
			$this->command('UID STORE 8 +FLAGS.SILENT (\Deleted)'),
			$this->command('UID EXPUNGE 8', "* 2 EXPUNGE\r\n"),
			$this->command('UID STORE 7 +FLAGS.SILENT (\Deleted)'),
			$this->command('UID EXPUNGE 7', "* 1 EXPUNGE\r\n"),
		), fn() => array_merge(
			$this->command('UNSUBSCRIBE "Trash/Old"'),
			$this->command('DELETE "Trash/Old"'),
		));

		// "Use account" is needed
		$this->actAs('delegate');
		$this->assertFolderStatus(SYNC_ITEMOPERATIONSSTATUS_DL_ACCESSDENIED, fn() => $this->store()->EmptyFolder((string) $this->trashId));

		$this->actAs('user');
		$store = $this->store();
		$this->assertTrue($store->EmptyFolder((string) $this->trashId));
		$this->assertReplayComplete();
		$this->assertNull(Email::findById($trashed));
		$this->assertSame([(string) $this->archiveId => true], Email::findById($labelled)->getMailboxIds());
		$this->assertNull($store->mailbox($old));
	}

	/**
	 * A draft of iOS, the whole message, is put in the drafts folder with the address of the identity
	 */
	public function testSaveDraftFromMime(): void
	{
		$draftsId = $this->addMailbox('Drafts', 'drafts');
		$time = time() - 60;
		$phone = "From: Someone <phone@example.com>\r\nTo: bob@example.com\r\nSubject: Draft\r\n" .
			"Date: " . gmdate('D, d M Y H:i:s', $time) . " +0000\r\nMessage-ID: <draft@example.com>\r\n\r\nHello Bob\r\n";
		$saved = str_replace("From: Someone <phone@example.com>", 'From: "Owner" <owner@example.com>', $phone);
		$date = gmdate('d-M-Y H:i:s', $time) . ' +0000';
		$headers = "Subject: Draft\r\nFrom: owner@example.com\r\nTo: bob@example.com\r\nMessage-ID: <draft@example.com>\r\n\r\n";
		$this->serve(fn() => array_merge(
			$this->select('Drafts'),
			[['C', "A3 APPEND \"Drafts\" (\\Seen \\Draft) \"$date\" {" . strlen($saved) . "}\r\n"], ['S', "+ Ready for literal data\r\n"],
				['C', $saved . "\r\n"], ['S', "A3 OK [APPENDUID 1 9] Append completed.\r\n"]],
			$this->tagged(3, fn() => $this->command('UID FETCH 9 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)])',
				"* 1 FETCH (UID 9 FLAGS (\\Seen \\Draft) INTERNALDATE \"$date\" RFC822.SIZE " . strlen($saved) .
				" BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 11 1 NIL NIL NIL NIL)" .
				" BODY[HEADER.FIELDS (SUBJECT FROM DATE TO CC BCC REPLY-TO MESSAGE-ID REFERENCES IN-REPLY-TO X-FORWARDED-MESSAGE-ID)] " . self::literal($headers) . ")\r\n")),
		));

		$message = new SyncMail();
		$message->asbody = new \SyncBaseBody();
		$message->asbody->type = SYNC_BODYPREFERENCE_MIME;
		$message->asbody->data = $phone;
		$this->actAs('user');
		$store = new EmailStore();
		$response = $store->saveDraft((string) $draftsId, false, $message);
		$store->Logoff();
		$this->assertReplayComplete();

		$email = Email::findById($response->serverid);
		$this->assertSame([(string) $draftsId => true], $email->getMailboxIds());
		$this->assertTrue(isset(((array) $email->getKeywords())['$draft']));
		$this->assertEmpty($response->hasResponse);
	}

	/**
	 * Commands with tags from a number on
	 */
	private function tagged(int $tag, \Closure $commands): array
	{
		$this->tag = $tag;
		return $commands();
	}

	/**
	 * The draft of the phone as Email properties: its recipients, also Bcc, body and attachments
	 */
	public function testDraftValues(): void
	{
		$message = new SyncMail();
		$message->to = ['"Bob, the builder" <bob@example.com>'];
		$message->bcc = ['carol@example.com'];
		$message->subject = 'Plan';
		$message->asbody = new \SyncBaseBody();
		$message->asbody->type = SYNC_BODYPREFERENCE_HTML;
		$message->asbody->data = '<p>Hello</p>';
		$attachment = new \SyncBaseAttachmentAdd();
		$attachment->clientid = 'c1';
		$attachment->displayname = 'notes.txt';
		$attachment->contenttype = 'text/plain';
		$attachment->content = 'Some notes';
		$message->asattachments = [$attachment];

		$this->actAs('user');
		$store = new EmailStore();
		[$draft, $added] = (new \ReflectionMethod(EmailStore::class, 'draftValues'))->invoke($store, $message, null, $this->identity);

		$this->assertSame([['name' => 'Owner', 'email' => 'owner@example.com']], $draft['from']);
		$this->assertSame([['name' => 'Bob, the builder', 'email' => 'bob@example.com']], $draft['to']);
		$this->assertSame('carol@example.com', $draft['bcc'][0]['email']);
		$this->assertSame('Plan', $draft['subject']);
		$this->assertSame(['html' => ['value' => '<p>Hello</p>']], $draft['bodyValues']);
		$this->assertSame(['c1' => ['name' => 'notes.txt', 'cid' => null]], $added);

		$blob = \go\modules\community\email\write\DraftBuilder::build($draft, (int) $this->account->id);
		$source = file_get_contents($blob->path());
		$this->assertStringContainsString('Bcc: carol@example.com', $source);
		$this->assertStringContainsString('notes.txt', $source);

		$references = (new \ReflectionMethod(EmailStore::class, 'addedAttachments'))->invoke(null, $blob, $added, 42);
		$this->assertCount(1, $references);
		$this->assertSame('c1', $references[0]->clientid);
		$this->assertSame('42:2', $references[0]->filereference);
	}

	/**
	 * A draft is only saved in the drafts folder, and needs "Use account"
	 */
	public function testSaveDraftRefused(): void
	{
		$draftsId = $this->addMailbox('Drafts', 'drafts');
		$message = new SyncMail();
		$message->subject = 'Plan';

		$this->actAs('delegate');
		$this->assertDraftRefused(fn() => (new EmailStore())->saveDraft((string) $draftsId, false, $message), 'may not change');

		$this->actAs('user');
		$this->assertDraftRefused(fn() => (new EmailStore())->saveDraft((string) $this->inboxId, false, $message), 'drafts folder');
		$this->assertDraftRefused(fn() => (new EmailStore())->saveDraft((string) $draftsId, '999999999', $message), 'not found');
	}

	private function assertDraftRefused(\Closure $save, string $message): void
	{
		try {
			$save();
			$this->fail('The draft should be refused');
		} catch (StatusException $e) {
			$this->assertStringContainsString($message, $e->getMessage());
		}
	}

	/**
	 * A new message and a change of the content of a message go to saveDraft(), a change of a flag doesn't. The new
	 * draft is known to be on the phone.
	 */
	public function testDraftsGoToSaveDraft(): void
	{
		$this->actAs('user');
		$store = new class extends EmailStore {
			public array $drafts = [];
			public int $newId = 0;
			public function saveDraft(string $folderid, $id, SyncMail $message): \SyncMailResponse
			{
				$this->drafts[] = [$folderid, $id];
				$response = new \SyncMailResponse();
				$response->serverid = $id ? null : (string) $this->newId;
				return $response;
			}
		};
		$store->newId = $this->emails['new'];
		$changes = new EmailChanges($store, (string) $this->inboxId);
		$changes->Config(false);
		$changes->ConfigContentParameters($this->contentParameters());

		$new = new SyncMail();
		$new->subject = 'New';
		$this->assertSame((string) $this->emails['new'], $changes->ImportMessageChange(false, $new)->serverid);
		$this->assertArrayHasKey($this->emails['new'], $changes->GetState()['items']);

		$changed = new SyncMail();
		$changed->asbody = new \SyncBaseBody();
		$changed->asbody->data = 'Changed';
		$this->assertSame((string) $this->emails['old'], $changes->ImportMessageChange((string) $this->emails['old'], $changed));

		$this->assertSame([[(string) $this->inboxId, false], [(string) $this->inboxId, (string) $this->emails['old']]], $store->drafts);
	}

	/**
	 * The push connection notices a change in a folder, not one in another folder
	 */
	public function testNotification(): void
	{
		$this->actAs('owner');
		go()->getDbConnection()->update('email_account_sync', ['nextAttemptAt' => new DateTime('+1 hour')], ['emailAccountId' => $this->account->id])->execute();
		$store = $this->store();
		$inbox = $store->getNotification($this->inboxId);
		$archive = $store->getNotification($this->archiveId);

		$index = $this->index();
		$index->setKeywords([$this->emails['archived'] => ['$flagged']]);
		$index->flush();
		$this->assertSame($inbox, $store->getNotification($this->inboxId));
		$this->assertNotSame($archive, $store->getNotification($this->archiveId));

		$index->moveLocation($this->inboxId, 6, $this->archiveId, 23);
		$index->flush();
		$this->assertNotSame($inbox, $store->getNotification($this->inboxId));
	}

	public function testIsChosen(): void
	{
		$this->actAs('owner');
		go()->getDbConnection()->replace('email_user_settings', ['userId' => self::$users['owner']->id, 'mailClient' => 'legacy'])->execute();
		$this->assertFalse(EmailStore::isChosen());
		go()->getDbConnection()->update('email_user_settings', ['mailClient' => 'email'], ['userId' => self::$users['owner']->id])->execute();
		$this->actAs('owner');
		$this->assertTrue(EmailStore::isChosen());
	}
}
