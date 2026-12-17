<?php

namespace go\core\imap;

use go\core\mail\Address;
use go\core\util\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * {@see Mailbox} and {@see Message} against a server that follows a transcript written by hand
 */
class MailboxTest extends TestCase
{
	use ScriptedConnectionTrait;

	const HEADER_FIELDS = 'SUBJECT FROM DATE CONTENT-TYPE X-PRIORITY TO CC BCC REPLY-TO DISPOSITION-NOTIFICATION-TO MESSAGE-ID REFERENCES IN-REPLY-TO';

	const SELECTED = "* 3 EXISTS\r\n* 1 RECENT\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [UIDNEXT 4] Predicted next UID\r\n* OK [HIGHESTMODSEQ 7] Highest\r\n";

	public function testNotAuthenticated(): void
	{
		$this->expectExceptionMessage("isn't authenticated");
		(new Connection())->getMailboxes();
	}

	public function testMailboxes(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('LSUB "" "%"', "* LSUB () \"/\" INBOX\r\n* LSUB (\\HasChildren) \"/\" Work\r\n* LSUB (\\Noselect \\HasChildren) \"/\" \"&ANw-n&AO8-c&APg-d&AOk-\"\r\n"),
			$this->command('LIST "" "Work/%"', "* LIST (\\HasNoChildren) \"/\" \"Work/Projects\"\r\n"),
		));
		$mailboxes = $connection->getMailboxes();
		$this->assertSame(['INBOX', 'Work', 'Ünïcødé'], array_map(fn(Mailbox $m) => $m->getName(), $mailboxes));
		$this->assertTrue($mailboxes[2]->getNoSelect());
		$this->assertSame(0, $mailboxes[2]->getMessagesCount());

		$children = $mailboxes[1]->getChildren(false);
		$this->assertSame(['Work/Projects'], array_map(fn(Mailbox $m) => $m->getName(), $children));
		$this->assertReplayComplete();
	}

	/**
	 * Names with quotes, brackets and spaces, and a backslash as delimiter
	 */
	public function testMailboxNamesThatNeedQuoting(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('LIST "" "%"', "* LIST (\\HasNoChildren) \"\\\\\" \"Say \\\"hi\\\" (now)\"\r\n* LIST (\\HasChildren \\Noselect) \"\\\\\" \"[Gmail]\"\r\n* LIST () \"\\\\\" {9}\r\nLit\"eral)\r\n"),
		));
		$mailboxes = $connection->getMailboxes(false);
		$this->assertSame(['Say "hi" (now)', '[Gmail]', 'Lit"eral)'], array_map(fn(Mailbox $m) => $m->getName(), $mailboxes));
		$this->assertTrue($mailboxes[1]->getNoSelect());
		$this->assertFalse($mailboxes[0]->getNoSelect());
		$this->assertReplayComplete();
	}

	/**
	 * Gmail sends the items in another order and the body structure in capitals
	 */
	public function testGmailFetch(): void
	{
		$headers = "Subject: \"Quoted\" (subject) BODY[1] \"x\"\r\nFrom: alice@example.com\r\nDate: Fri, 02 Jan 2026 04:05:06 +0000\r\n\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (' . self::HEADER_FIELDS . ')])',
				"* 1 FETCH (X-GM-LABELS (\"\\\\Important\") UID 1 RFC822.SIZE 335 INTERNALDATE \"02-Jan-2026 03:04:05 +0000\" FLAGS (\\Seen) " .
				"BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"us-ascii\") NIL NIL \"7BIT\" 54 2 NIL NIL NIL) " .
				"BODY[HEADER.FIELDS (" . self::HEADER_FIELDS . ")] {" . strlen($headers) . "}\r\n$headers MODSEQ (221095))\r\n"),
		));
		$message = $this->inbox($connection)->getMessage(1);
		$this->assertSame('"Quoted" (subject) BODY[1] "x"', $message->subject);
		$this->assertSame(['\\Seen'], $message->flags);
		$this->assertSame(335, $message->size);
		$this->assertSame('alice@example.com', $message->from->getEmail());

		$part = $message->getStructure()->getParts()[0];
		$this->assertInstanceOf(SinglePart::class, $part);
		$this->assertSame(['text', 'plain', 'us-ascii', '7bit', 54], [$part->type, $part->subtype, $part->params['charset'], $part->encoding, $part->size]);
		$this->assertReplayComplete();
	}

	/**
	 * A file named "NIL" or with ")(" in its name
	 */
	public function testAttachmentNames(): void
	{
		$structure = '("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)' .
			'("application" "pdf" ("name" "NIL") NIL NIL "base64" 10 NIL ("attachment" ("filename" "NIL")) NIL NIL)' .
			'("application" "pdf" ("name" "a)(b.pdf") NIL "Report \\"2026\\"" "base64" 10 NIL ("attachment" ("filename" "a)(b.pdf")) NIL NIL) "mixed" ("boundary" "b1") NIL NIL NIL';
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 BODYSTRUCTURE', "* 1 FETCH (UID 1 BODYSTRUCTURE ($structure))\r\n"),
		));
		$attachments = $this->inbox($connection)->getMessage(1, true)->getAttachments();
		$this->assertSame(['NIL', 'a)(b.pdf'], array_map(fn(Part $part) => $part->getFilename(), $attachments));
		$this->assertSame(['2', '3'], array_map(fn(Part $part) => $part->partNumber, $attachments));
		$this->assertSame('Report "2026"', $attachments[1]->description);
		$this->assertReplayComplete();
	}

	public function testCreateRenameAndDelete(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('CREATE "&ANw-n&AO8-/Sub"'),
			$this->command('LIST "" "&ANw-n&AO8-/Sub"', "* LIST (\\HasNoChildren) \"/\" \"&ANw-n&AO8-/Sub\"\r\n"),
			$this->command('SUBSCRIBE "&ANw-n&AO8-/Sub"'),
			$this->command('RENAME "&ANw-n&AO8-/Sub" "&ANw-n&AO8-/Other"'),
			$this->command('UNSUBSCRIBE "&ANw-n&AO8-/Other"'),
			$this->command('DELETE "&ANw-n&AO8-/Other"'),
			$this->command('UNSUBSCRIBE "Unsubscribed"', '', 'NO Not subscribed'),
			$this->command('DELETE "Unsubscribed"'),
			$this->command('DELETE "Missing"', '', 'NO [NONEXISTENT] Mailbox doesn\'t exist'),
		));
		$mailbox = $connection->createMailbox('Ünï/Sub');
		$this->assertSame('Ünï/Sub', $mailbox->getName());
		$this->assertTrue($mailbox->setName('Ünï/Other'));
		$this->assertSame('Ünï/Other', $mailbox->getName());
		$this->assertTrue($mailbox->delete());
		// deleted, also when the server refuses to unsubscribe it
		$this->assertTrue(Mailbox::forName($connection, 'Unsubscribed')->delete());

		$this->expectExceptionMessage("Mailbox doesn't exist");
		try {
			$missing = (new \ReflectionClass(Mailbox::class))->newInstance($connection);
			(new \ReflectionProperty(Mailbox::class, 'name'))->setValue($missing, 'Missing');
			(new \ReflectionMethod(Mailbox::class, 'mailboxCommand'))->invoke($missing, 'DELETE');
		} finally {
			$this->assertReplayComplete();
		}
	}

	public function testStatusAndSelect(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('LIST "" "INBOX"', "* LIST (\\HasNoChildren) \"/\" INBOX\r\n"),
			$this->command('STATUS "INBOX" (MESSAGES)', "* STATUS INBOX (MESSAGES 3)\r\n"),
			$this->command('STATUS "INBOX" (UNSEEN)', "* STATUS INBOX (UNSEEN 2)\r\n"),
			$this->command('STATUS "INBOX" (UIDNEXT)', "* STATUS INBOX (UIDNEXT 4)\r\n"),
			$this->command('SELECT "INBOX"', self::SELECTED, 'OK [READ-WRITE] Select completed'),
		));
		$inbox = Mailbox::findByName($connection, 'INBOX');
		$this->assertSame(3, $inbox->getMessagesCount());
		$this->assertSame(2, $inbox->getUnseenCount());
		$this->assertSame(4, $inbox->getUidnext());
		$this->assertSame(1700000000, $inbox->getUidValidity());
		$this->assertTrue($inbox->getSelected());
		$this->assertSame(1, $inbox->getRecent());
		$this->assertSame(7, $inbox->getHighestModSeq());
		$this->assertReplayComplete();
	}

	private function inbox(Connection $connection): Mailbox
	{
		$mailbox = new Mailbox($connection);
		(new \ReflectionProperty(Mailbox::class, 'name'))->setValue($mailbox, 'INBOX');
		return $mailbox;
	}

	public function testGetMessages(): void
	{
		$headers3 = "Subject: =?UTF-8?Q?Gr=C3=BC=C3=9Fe?=\r\nFrom: \"Alice\" <alice@example.com>\r\nTo: bob@example.com, \"Carol\" <carol@example.com>\r\n" .
			"Date: Fri, 02 Jan 2026 04:05:06 +0100 (CET)\r\nMessage-ID: <three@example.com>\r\nReferences: <one@example.com>\r\n <two@example.com>\r\n" .
			"In-Reply-To: <two@example.com>\r\nX-Priority: 1\r\nDisposition-Notification-To: alice@example.com\r\n\r\n";
		$headers2 = "Subject: Second\r\nFrom: dave@example.com\r\nDate: not a date\r\n\r\n";
		$fetch = 'UID FETCH 3,2 (FLAGS INTERNALDATE RFC822.SIZE BODYSTRUCTURE BODY.PEEK[HEADER.FIELDS (' . self::HEADER_FIELDS . ')])';
		$structure = 'BODYSTRUCTURE ("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)';

		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID SORT (DATE) US-ASCII ALL', "* SORT 1 2 3\r\n"),
			$this->command($fetch,
				"* 3 FETCH (UID 3 FLAGS (\\Seen \\Flagged) INTERNALDATE \"02-Jan-2026 03:04:05 +0000\" RFC822.SIZE 335 $structure BODY[HEADER.FIELDS (" . self::HEADER_FIELDS . ")] {" . strlen($headers3) . "}\r\n$headers3)\r\n" .
				"* 2 FETCH (UID 2 FLAGS () INTERNALDATE \"01-Jan-2026 10:00:00 +0000\" RFC822.SIZE 100 $structure BODY[HEADER.FIELDS (" . self::HEADER_FIELDS . ")] {" . strlen($headers2) . "}\r\n$headers2)\r\n"),
		));
		$messages = $this->inbox($connection)->getMessages('DATE', true, false, 2);

		$this->assertSame([0, 1], array_keys($messages));
		[$three, $two] = $messages;

		$this->assertSame(3, $three->uid);
		$this->assertSame('Grüße', $three->subject);
		$this->assertInstanceOf(Address::class, $three->from);
		$this->assertSame('alice@example.com', $three->from->getEmail());
		$this->assertSame(['bob@example.com', 'carol@example.com'], array_map(fn(Address $a) => $a->getEmail(), $three->to));
		$this->assertSame(['\\Seen', '\\Flagged'], $three->flags);
		$this->assertTrue($three->getSeen());
		$this->assertTrue($three->getFlagged());
		$this->assertFalse($three->getAnswered());
		$this->assertSame(335, $three->size);
		$this->assertInstanceOf(DateTime::class, $three->date);
		$this->assertSame('2026-01-02T03:05:06+00:00', $three->date->format('c'));
		$this->assertSame('2026-01-02T03:04:05+00:00', $three->internaldate->format('c'));
		$this->assertSame('three@example.com', $three->messageId);
		$this->assertSame(['one@example.com', 'two@example.com'], $three->references);
		$this->assertSame('two@example.com', $three->inReplyTo);
		$this->assertSame(Message::XPRIORITY_HIGH, $three->xPriority);
		$this->assertSame('alice@example.com', $three->dispositionNotificationTo?->getEmail());

		$this->assertSame(2, $two->uid);
		$this->assertSame([], $two->flags);
		$this->assertSame([], $two->references);
		// a Date header that can't be parsed falls back to the arrival time
		$this->assertSame('2026-01-01T10:00:00+00:00', $two->date->format('c'));
		$this->assertReplayComplete();
	}

	public function testBodyAndAttachments(): void
	{
		$html = "<p>Hello <b>world</b></p>";
		$pdf = "%PDF-1.4 binary \x00\x01\x02 data";
		$pdfBase64 = chunk_split(base64_encode($pdf), 10, "\r\n");
		$structure = '(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 11 1 NIL NIL NIL NIL)("text" "html" ("charset" "utf-8") NIL NIL "quoted-printable" 25 1 NIL NIL NIL NIL) "alternative" ("boundary" "b2") NIL NIL NIL)' .
			'("application" "pdf" ("name" "report.pdf") NIL NIL "base64" ' . strlen($pdfBase64) . ' NIL ("attachment" ("filename" "report.pdf")) NIL NIL) "mixed" ("boundary" "b1") NIL NIL NIL';

		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 BODYSTRUCTURE', "* 1 FETCH (UID 1 BODYSTRUCTURE ($structure))\r\n"),
			$this->command('UID FETCH 1 BODY.PEEK[1.2]', "* 1 FETCH (UID 1 BODY[1.2] {" . strlen($html) . "}\r\n$html)\r\n"),
			$this->command('UID FETCH 1 BODY.PEEK[2]', "* 1 FETCH (UID 1 BODY[2] {" . strlen($pdfBase64) . "}\r\n$pdfBase64)\r\n"),
		));
		$message = $this->inbox($connection)->getMessage(1, true);

		$this->assertSame('<div class="part part-1.2">' . $html . '</div>', $message->getBody());
		$this->assertTrue($message->getStructure()->hasAlternativeBody());

		$attachments = $message->getAttachments();
		$this->assertCount(1, $attachments);
		$this->assertSame('report.pdf', $attachments[0]->getFilename());
		$this->assertSame('2', $attachments[0]->partNumber);
		$this->assertSame('application/pdf', $attachments[0]->getContentType());

		$fp = fopen('php://memory', 'w+');
		$attachments[0]->output($fp);
		rewind($fp);
		$this->assertSame($pdf, stream_get_contents($fp));
		$this->assertReplayComplete();
	}

	/**
	 * Some servers send a part as a quoted string instead of a literal (3f1fb842e)
	 */
	public function testQuotedPartIsStreamed(): void
	{
		$data = "binary \x00\xff data";
		$structure = '("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)("application" "octet-stream" ("name" "a.bin") NIL NIL "base64" 20 NIL ("attachment" ("filename" "a.bin")) NIL NIL) "mixed" ("boundary" "b1") NIL NIL NIL';
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 BODYSTRUCTURE', "* 1 FETCH (UID 1 BODYSTRUCTURE ($structure))\r\n"),
			$this->command('UID FETCH 1 BODY.PEEK[2]', "* 1 FETCH (UID 1 BODY[2] \"" . base64_encode($data) . "\")\r\n"),
		));
		$attachment = $this->inbox($connection)->getMessage(1, true)->getAttachments()[0];
		$fp = fopen('php://memory', 'w+');
		$attachment->output($fp);
		rewind($fp);
		$this->assertSame($data, stream_get_contents($fp));
		$this->assertReplayComplete();
	}

	public function testSearchFlagsCopyMoveAndDelete(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID SEARCH UNSEEN', "* SEARCH 2 3\r\n"),
			$this->command('UID STORE 1:2 +FLAGS.SILENT (\\Seen $Forwarded)'),
			$this->command('UID STORE 3 -FLAGS.SILENT (\\Flagged)'),
			$this->command('UID COPY 1:2 "Archive"', '', 'OK [COPYUID 1700000001 1:2 10:11] Copy completed'),
			// Dovecot's answer
			$this->command('UID MOVE 3 "Trash"', "* OK [COPYUID 1796915873 3 20] Moved UIDs.\r\n* 3 EXPUNGE\r\n", 'OK Move completed (0.002 + 0.000 secs).'),
			$this->command('UID MOVE 4 "Missing"', '', 'NO [TRYCREATE] Mailbox doesn\'t exist'),
			$this->command('UID COPY 1 "Missing"', '', 'NO [TRYCREATE] Mailbox doesn\'t exist'),
		));
		$inbox = $this->inbox($connection);
		$this->assertSame(['2', '3'], $inbox->search('UNSEEN'));
		$this->assertTrue($inbox->setFlags([1, 2], ['\\Seen', '$Forwarded']));
		$this->assertTrue($inbox->setFlags(3, ['\\Flagged'], true));
		$this->assertSame([1 => 10, 2 => 11], $inbox->copyMessages('1:2', 'Archive'));
		$this->assertSame([3 => 20], $inbox->moveMessages([3], 'Trash'));
		$this->assertFalse($inbox->moveMessages(4, 'Missing'));
		$this->assertFalse($inbox->copyMessages(1, 'Missing'));
		$this->assertReplayComplete();
	}

	/**
	 * Without MOVE, or without expunge, the messages are copied and deleted
	 */
	public function testMoveWithoutMoveCommand(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID COPY 3 "Trash"', '', 'OK [COPYUID 1700000002 3 20] Copy completed'),
			$this->command('UID STORE 3 +FLAGS.SILENT (\\Deleted \\Seen)'),
			$this->command('EXPUNGE'),
		), 'OK [CAPABILITY IMAP4rev1 UIDPLUS] Logged in');
		$this->assertSame([3 => 20], $this->inbox($connection)->moveMessages([3], 'Trash'));
		$this->assertReplayComplete();
	}

	public function testMoveWithoutExpunge(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID COPY 3 "Trash"'),
			$this->command('UID STORE 3 +FLAGS.SILENT (\\Deleted \\Seen)'),
		));
		$this->assertTrue($this->inbox($connection)->moveMessages([3], 'Trash', false));
		$this->assertReplayComplete();
	}

	/**
	 * The capabilities of Gmail after the login: no SORT and no THREAD
	 */
	const GMAIL_LOGIN = 'OK [CAPABILITY IMAP4rev1 UNSELECT IDLE NAMESPACE QUOTA ID XLIST CHILDREN X-GM-EXT-1 UIDPLUS COMPRESS=DEFLATE ENABLE MOVE CONDSTORE ESEARCH UTF8=ACCEPT LIST-EXTENDED LIST-STATUS LITERAL- SPECIAL-USE APPENDLIMIT=35651584] user@example.com authenticated (Success)';

	/**
	 * A literal with its size
	 */
	private static function literal(string $data): string
	{
		return '{' . strlen($data) . "}\r\n" . $data;
	}

	public function testSortWithoutSortCommand(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1:* (INTERNALDATE)',
				"* 1 FETCH (UID 1 INTERNALDATE \"02-Jan-2026 10:00:00 +0000\")\r\n" .
				"* 2 FETCH (UID 2 INTERNALDATE \"01-Jan-2026 10:00:00 +0100\")\r\n" .
				"* 3 FETCH (UID 3 INTERNALDATE \"03-Jan-2026 10:00:00 +0000\")\r\n" .
				"* 4 FETCH (UID 4 INTERNALDATE \"02-Jan-2026 10:00:00 +0000\")\r\n"),
			$this->command('UID FETCH 3,4 (FLAGS)', "* 3 FETCH (UID 3 FLAGS ())\r\n* 4 FETCH (UID 4 FLAGS (\\Seen))\r\n"),
		), self::GMAIL_LOGIN);
		// threads aren't asked from a server without THREAD
		$messages = $this->inbox($connection)->getMessages('DATE', true, true, 2, 0, 'ALL', ['FLAGS']);
		$this->assertSame([3, 4], array_map(fn(Message $m) => $m->uid, $messages));
		$this->assertReplayComplete();
	}

	public function testSortWithoutSortCommandOnHeaders(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID SEARCH UNSEEN', "* SEARCH 1 2 3 4\r\n"),
			$this->command('UID FETCH 1,2,3,4 (BODY.PEEK[HEADER.FIELDS (SUBJECT)])',
				"* 1 FETCH (UID 1 BODY[HEADER.FIELDS (SUBJECT)] " . self::literal("Subject: Re: Banana\r\n\r\n") . ")\r\n" .
				"* 2 FETCH (UID 2 BODY[HEADER.FIELDS (SUBJECT)] " . self::literal("Subject: apple\r\n\r\n") . ")\r\n" .
				"* 3 FETCH (UID 3 BODY[HEADER.FIELDS (SUBJECT)] " . self::literal("Subject: Fwd: cherry\r\n\r\n") . ")\r\n" .
				"* 4 FETCH (UID 4 BODY[HEADER.FIELDS (SUBJECT)] " . self::literal("Subject: Apple\r\n\r\n") . ")\r\n"),
			$this->command('UID SEARCH FROM "nobody"', "* SEARCH\r\n"),
			$this->command('UID FETCH 1:* (RFC822.SIZE)', "* 1 FETCH (UID 1 RFC822.SIZE 500)\r\n* 2 FETCH (UID 2 RFC822.SIZE 100)\r\n* 3 FETCH (UID 3 RFC822.SIZE 500)\r\n"),
		), self::GMAIL_LOGIN);
		$inbox = $this->inbox($connection);
		// without "Re:" and "Fwd:", case-insensitive, and the UID decides between equal keys
		$this->assertSame(['2', '4', '1', '3'], $inbox->sort('SUBJECT', false, 'UNSEEN'));
		$this->assertSame([], $inbox->sort('SUBJECT', false, 'FROM "nobody"'));
		$this->assertSame(['3', '1', '2'], $inbox->sort('size', true));
		$this->assertReplayComplete();
	}

	public function testSortOnDateHeaderWithoutSortCommand(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1:* (INTERNALDATE BODY.PEEK[HEADER.FIELDS (DATE)])',
				"* 1 FETCH (UID 1 INTERNALDATE \"02-Jan-2026 10:00:00 +0000\" BODY[HEADER.FIELDS (DATE)] " . self::literal("Date: Mon, 05 Jan 2026 10:00:00 +0000\r\n\r\n") . ")\r\n" .
				"* 2 FETCH (UID 2 INTERNALDATE \"03-Jan-2026 10:00:00 +0000\" BODY[HEADER.FIELDS (DATE)] " . self::literal("\r\n") . ")\r\n"),
		), self::GMAIL_LOGIN);
		$connection->setClientSortOnDate(true);
		// message 2 has no Date header, so its arrival time is used
		$this->assertSame(['2', '1'], $this->inbox($connection)->sort('DATE', false));
		$this->assertReplayComplete();
	}

	public function testSortEmptyMailboxWithoutSortCommand(): void
	{
		$connection = $this->login(fn() => $this->command('SELECT "INBOX"', "* 0 EXISTS\r\n* 0 RECENT\r\n"), self::GMAIL_LOGIN);
		$this->assertSame([], $this->inbox($connection)->getMessages());
		$this->assertReplayComplete();
	}

	public function testInvalidSortKey(): void
	{
		$connection = $this->login(fn() => []);
		try {
			$this->inbox($connection)->sort('DATE) UTF-8 ALL');
			$this->fail('No exception');
		} catch (\Exception $e) {
			$this->assertStringContainsString('Invalid sort key', $e->getMessage());
		}
		$this->assertReplayComplete();
	}

	public function testAcl(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('GETACL "INBOX"', "* ACL \"INBOX\" user lrswipkxtecda \"other user\" lr\r\n"),
			$this->command('SETACL "INBOX" "colleague@example.com" lrs'),
			$this->command('DELETEACL "INBOX" "colleague@example.com"'),
		));
		$inbox = $this->inbox($connection);
		$this->assertSame([
			['identifier' => 'user', 'permissions' => 'lrswipkxtecda'],
			['identifier' => 'other user', 'permissions' => 'lr'],
		], $inbox->getAcl());
		$this->assertTrue($inbox->setAcl('colleague@example.com', 'lrs'));
		$this->assertTrue($inbox->deleteAcl('colleague@example.com'));
		$this->assertReplayComplete();
	}

	/**
	 * Gmail refuses 8-bit characters in a quoted string, so they go in a literal
	 */
	public function testSearchWithNonAsciiText(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 UID SEARCH CHARSET UTF-8 BODY {7}\r\n"], ['S', "+ go ahead\r\n"], ['C', "Grüße\r\n"], ['S', "* SEARCH 2\r\nA3 OK SEARCH completed (Success)\r\n"]],
			[['C', "A4 UID SEARCH CHARSET UTF-8 SUBJECT {8}\r\n"], ['S', "+ go ahead\r\n"], ['C', "Grü\"ße FROM {5}\r\n"], ['S', "+ go ahead\r\n"],
				['C', "Jörg ALL\r\n"], ['S', "* SEARCH\r\nA4 OK SEARCH completed (Success)\r\n"]],
		));
		$inbox = $this->inbox($connection);
		$this->assertSame(['2'], $inbox->search('BODY "Grüße"'));
		// the escapes of the quoted string are taken off
		$this->assertSame([], $inbox->search('SUBJECT "Grü\\"ße" FROM "Jörg" ALL'));
		$this->assertReplayComplete();
	}

	/**
	 * A filter with 8-bit characters is sorted as UTF-8. A server that can't sort UTF-8 gets the filter again as
	 * US-ASCII.
	 */
	public function testSortWithNonAsciiText(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 UID SORT (DATE) UTF-8 SUBJECT {7}\r\n"], ['S', "+ go ahead\r\n"], ['C', "Grüße\r\n"], ['S', "* SORT 2 1\r\nA3 OK Sort completed\r\n"]],
			[['C', "A4 UID SORT (DATE) UTF-8 SUBJECT {7}\r\n"], ['S', "+ go ahead\r\n"], ['C', "Grüße\r\n"], ['S', "A4 NO [BADCHARSET (US-ASCII)] UTF-8 isn't supported\r\n"]],
			[['C', "A5 UID SORT (DATE) US-ASCII SUBJECT {7}\r\n"], ['S', "+ go ahead\r\n"], ['C', "Grüße\r\n"], ['S', "* SORT 1\r\nA5 OK Sort completed\r\n"]],
		));
		$inbox = $this->inbox($connection);
		$this->assertSame(['2', '1'], $inbox->sort('DATE', false, 'SUBJECT "Grüße"'));
		$this->assertSame(['1'], $inbox->sort('DATE', false, 'SUBJECT "Grüße"'));
		$this->assertReplayComplete();
	}

	/**
	 * A list of UIDs is sent with ranges, and split up when it would make the command too long
	 */
	public function testLongUidListsAreSplit(): void
	{
		// every other UID, so there are no ranges
		$uids = range(2, 3000, 2);
		$sequences = [];
		$sequence = '';
		foreach ($uids as $uid) {
			if ($sequence !== '' && strlen($sequence . ',' . $uid) > 4000) {
				$sequences[] = $sequence;
				$sequence = '';
			}
			$sequence .= ($sequence === '' ? '' : ',') . $uid;
		}
		$sequences[] = $sequence;
		$this->assertCount(2, $sequences);

		$connection = $this->login(function () use ($sequences) {
			$transcript = $this->command('SELECT "INBOX"', self::SELECTED);
			$transcript = array_merge($transcript, $this->command('UID MOVE ' . $sequences[0] . ' "Trash"', '', 'OK [COPYUID 1700000001 2 10] Moved'));
			$transcript = array_merge($transcript, $this->command('UID MOVE ' . $sequences[1] . ' "Trash"', '', 'OK [COPYUID 1700000001 3000 11] Moved'));
			return array_merge($transcript,
				$this->command('UID STORE 1:3000,3005 +FLAGS.SILENT (\\Seen)'),
				$this->command('UID STORE 7 +FLAGS.SILENT (\\Seen)'),
			);
		});
		$inbox = $this->inbox($connection);
		// the new UIDs of all commands
		$this->assertSame([2 => 10, 3000 => 11], $inbox->moveMessages(array_reverse($uids), 'Trash'));
		$this->assertTrue($inbox->setFlags(array_merge([3005], range(1, 3000), [3000]), ['\\Seen']));
		$this->assertTrue($inbox->setFlags(['7'], ['\\Seen']));
		$this->assertTrue($inbox->setFlags([], ['\\Seen']));
		$this->assertReplayComplete();
	}

	/**
	 * A server that refuses the command instead of asking for the literal must not make the client wait
	 */
	public function testLiteralRefused(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 UID SEARCH CHARSET UTF-8 BODY {7}\r\n"], ['S', "* 4 EXISTS\r\nA3 NO [BADCHARSET (US-ASCII)] Unsupported charset\r\n"]],
			[['C', "A4 UID SEARCH ALL\r\n"], ['S', "* SEARCH 1 2 3 4\r\nA4 OK Search completed\r\n"]],
		));
		$inbox = $this->inbox($connection);
		$start = microtime(true);
		$this->assertFalse($inbox->search('BODY "Grüße"'));
		$this->assertLessThan(2, microtime(true) - $start);
		// the next command gets its own answer
		$this->assertSame(['1', '2', '3', '4'], $inbox->search('ALL'));
		$this->assertReplayComplete();
	}

	public function testAppendRefused(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 APPEND \"INBOX\" () {11}\r\n"], ['S', "A3 NO [OVERQUOTA] Quota exceeded\r\n"]],
		));
		$message = new class extends \go\core\mail\Message {
			public function toString(): string {
				return "Subject: \r\n";
			}
		};
		$this->assertFalse($this->inbox($connection)->appendMessage($message));
		$this->assertReplayComplete();
	}

	public function testAclInputIsValidated(): void
	{
		$inbox = $this->inbox(new Connection());
		$this->expectExceptionMessage('INVALID IMAP INPUT DETECTED');
		$inbox->setAcl('colleague@example.com', "lrs\r\nA9 DELETE INBOX");
	}

	public function testAppendMessage(): void
	{
		$source = "Subject: Test\r\n\r\nHello\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 APPEND \"INBOX\" (\\Seen) {" . strlen($source) . "}\r\n"], ['S', "+ Ready for literal data\r\n"],
				['C', $source . "\r\n"], ['S', "A3 OK [APPENDUID 1700000000 4] Append completed.\r\n"]],
		));
		$message = new class($source) extends \go\core\mail\Message {
			public function __construct(private string $source) {
				parent::__construct();
			}

			public function toString(): string {
				return $this->source;
			}
		};
		$this->assertSame(4, $this->inbox($connection)->appendMessage($message, ['\\Seen']));
		$this->assertReplayComplete();
	}

	/**
	 * A stream, like a file, is sent from its position in blocks, without reading it into memory
	 */
	public function testAppendFromStream(): void
	{
		$source = "Subject: Big\r\n\r\n" . str_repeat("0123456789abcdef\r\n", 1500);
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, "skipped" . $source);
		fseek($stream, strlen("skipped"));
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 APPEND \"INBOX\" () \"02-Jan-2026 10:00:00 +0100\" {" . strlen($source) . "}\r\n"], ['S', "+ Ready for literal data\r\n"],
				['C', $source . "\r\n"], ['S', "A3 OK [APPENDUID 1700000000 5] Append completed.\r\n"]],
		));
		$receivedAt = new \DateTimeImmutable('2026-01-02 10:00:00', new \DateTimeZone('+01:00'));
		$this->assertSame(5, $this->inbox($connection)->appendMessage($stream, [], $receivedAt));
		$this->assertReplayComplete();
	}

	/**
	 * The size of a pipe isn't known, so it can't be announced
	 */
	public function testAppendFromPipe(): void
	{
		$connection = $this->login(fn() => $this->command('SELECT "INBOX"', self::SELECTED));
		$pipe = popen('echo Subject: x', 'r');
		try {
			$this->inbox($connection)->appendMessage($pipe);
			$this->fail('No exception');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString("isn't known", $e->getMessage());
		} finally {
			pclose($pipe);
		}
		$this->assertReplayComplete();
	}

	/**
	 * The server waits for the announced number of bytes, so the connection can't be used after a NUL byte
	 */
	public function testNulByteInStream(): void
	{
		$stream = fopen('php://temp', 'w+');
		fwrite($stream, str_repeat('a', 10000) . "\0" . str_repeat('b', 100));
		rewind($stream);
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			[['C', "A3 APPEND \"INBOX\" () {10101}\r\n"], ['S', "+ Ready for literal data\r\n"], ['C', str_repeat('a', 8192)]],
		));
		try {
			$this->inbox($connection)->appendMessage($stream);
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertStringContainsString('NUL byte', $e->getMessage());
		}
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	/**
	 * Only the messages of the client are expunged, in ranges
	 */
	public function testExpungeMessages(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID EXPUNGE 1:3,7', "* 1 EXPUNGE\r\n* 1 EXPUNGE\r\n* 1 EXPUNGE\r\n* 4 EXPUNGE\r\n"),
		));
		$this->assertTrue($this->inbox($connection)->expungeMessages([7, 3, 2, 1]));
		$this->assertReplayComplete();
	}

	/**
	 * Without UIDPLUS the client could only expunge everything, also what other clients marked as deleted
	 */
	public function testExpungeMessagesWithoutUidplus(): void
	{
		$connection = $this->login(fn() => [], 'OK [CAPABILITY IMAP4rev1] Logged in');
		$this->expectExceptionMessage('UIDPLUS');
		$this->inbox($connection)->expungeMessages([1]);
	}

	/**
	 * Gmail gives the roles and the subscriptions in one LIST
	 */
	public function testAllMailboxesWithRoles(): void
	{
		$connection = $this->login(fn() => $this->command('LIST "" "*" RETURN (SUBSCRIBED SPECIAL-USE)',
			"* LIST (\\HasNoChildren \\Subscribed) \"/\" \"INBOX\"\r\n" .
			"* LIST (\\HasChildren \\NonExistent) \"/\" \"[Gmail]\"\r\n" .
			"* LIST (\\All \\HasNoChildren \\Subscribed) \"/\" \"[Gmail]/All Mail\"\r\n" .
			"* LIST (\\HasNoChildren \\Sent \\Subscribed) \"/\" \"[Gmail]/Sent Mail\"\r\n" .
			"* LIST (\\HasNoChildren \\Trash) \"/\" \"[Gmail]/Trash\"\r\n" .
			"* LIST (\\HasNoChildren \\Subscribed) \"/\" \"Sent\"\r\n"), self::GMAIL_LOGIN);

		$mailboxes = $connection->getAllMailboxes();
		$this->assertSame(
			[['INBOX', 'inbox', true, false], ['[Gmail]', null, false, true], ['[Gmail]/All Mail', 'all', true, false],
				['[Gmail]/Sent Mail', 'sent', true, false], ['[Gmail]/Trash', 'trash', false, false], ['Sent', null, true, false]],
			array_map(fn(Mailbox $m) => [$m->getName(), $m->getRole(), $m->getSubscribed(), $m->getNoSelect()], $mailboxes));
		$this->assertReplayComplete();
	}

	/**
	 * Without LIST-EXTENDED, LSUB tells which mailboxes are subscribed
	 */
	public function testAllMailboxesWithoutListExtended(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('LIST "" "*"', "* LIST (\\HasNoChildren) \".\" INBOX\r\n* LIST (\\HasNoChildren \\Junk) \".\" Spam\r\n* LIST (\\HasNoChildren) \".\" \"INBOX.Old\"\r\n"),
			$this->command('LSUB "" "*"', "* LSUB () \".\" INBOX\r\n* LSUB (\\Junk) \".\" Spam\r\n"),
		));

		$mailboxes = $connection->getAllMailboxes();
		$this->assertSame([['INBOX', 'inbox', true], ['Spam', 'junk', true], ['INBOX.Old', null, false]],
			array_map(fn(Mailbox $m) => [$m->getName(), $m->getRole(), $m->getSubscribed()], $mailboxes));
		$this->assertReplayComplete();
	}

	public function testNamespaces(): void
	{
		$connection = $this->login(fn() => $this->command('NAMESPACE',
			"* NAMESPACE ((\"\" \"/\")) ((\"Other Users/\" \"/\" \"X-PARAM\" (\"x\"))) ((\"Gedeelde &AOk-/\" \"/\")(\"Public/\" NIL))\r\n"), self::GMAIL_LOGIN);
		$this->assertSame([
			'personal' => [['prefix' => '', 'delimiter' => '/']],
			'other' => [['prefix' => 'Other Users/', 'delimiter' => '/']],
			'shared' => [['prefix' => 'Gedeelde é/', 'delimiter' => '/'], ['prefix' => 'Public/', 'delimiter' => null]],
		], $connection->getNamespaces());
		$this->assertReplayComplete();
	}

	public function testNamespacesNotShared(): void
	{
		$connection = $this->login(fn() => $this->command('NAMESPACE', "* NAMESPACE ((\"INBOX.\" \".\")) NIL NIL\r\n"), self::GMAIL_LOGIN);
		$this->assertSame(['personal' => [['prefix' => 'INBOX.', 'delimiter' => '.']], 'other' => [], 'shared' => []], $connection->getNamespaces());
		$this->assertReplayComplete();
	}

	public function testNoNamespaces(): void
	{
		$connection = $this->login(fn() => []);
		$this->assertFalse($connection->getNamespaces());
		$this->assertReplayComplete();
	}

	const QRESYNC_LOGIN = 'OK [CAPABILITY IMAP4rev1 ENABLE CONDSTORE QRESYNC UIDPLUS MOVE] Logged in';

	/**
	 * With QRESYNC the server tells the changes and the expunged messages when the mailbox is selected
	 *
	 * The known UIDs aren't sent: Dovecot leaves out the new messages then, like UID 11 here.
	 */
	public function testChangesWithQresync(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('ENABLE QRESYNC', "* ENABLED QRESYNC\r\n"),
			$this->command('SELECT "INBOX" (QRESYNC (1700000000 100))',
				"* 9 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 120] Highest\r\n" .
				"* VANISHED (EARLIER) 3,5:6\r\n* 2 FETCH (UID 4 FLAGS (\\Seen) MODSEQ (110))\r\n* 7 FETCH (UID 11 FLAGS () MODSEQ (120))\r\n"),
		), self::QRESYNC_LOGIN);

		$this->assertSame(['QRESYNC'], $connection->enable('QRESYNC', 'X-UNKNOWN'));
		$this->assertTrue($connection->isEnabled('CONDSTORE'));
		$changes = $this->inbox($connection)->getChanges(1700000000, 100, '1:10');
		$this->assertFalse($changes->reset);
		$this->assertSame(120, $changes->highestModSeq);
		$this->assertSame([4 => ['flags' => ['\\Seen'], 'modseq' => 110], 11 => ['flags' => [], 'modseq' => 120]], $changes->changed);
		$this->assertSame('3,5:6', $changes->vanished);
		$this->assertSame([3, 5, 6], $changes->getVanishedUids());
		$this->assertReplayComplete();
	}

	/**
	 * Gmail has CONDSTORE without QRESYNC: the changes are fetched and the expunged messages searched
	 */
	public function testChangesWithCondstore(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX" (CONDSTORE)', "* 3 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 120] Highest\r\n"),
			$this->command('UID FETCH 1:* (FLAGS) (CHANGEDSINCE 100)', "* 2 FETCH (UID 2 FLAGS (\\Flagged) MODSEQ (115))\r\n"),
			$this->command('UID SEARCH RETURN (ALL) UID 1:4', "* ESEARCH (TAG \"A4\") UID ALL 1:2,4\r\n"),
		), self::GMAIL_LOGIN);

		$this->assertFalse($connection->isEnabled('CONDSTORE'));
		$changes = $this->inbox($connection)->getChanges(1700000000, 100, [4, 1, 2, 3]);
		// selecting with CONDSTORE turned it on for the session
		$this->assertTrue($connection->isEnabled('CONDSTORE'));
		$this->assertFalse($changes->reset);
		$this->assertSame([2 => ['flags' => ['\\Flagged'], 'modseq' => 115]], $changes->changed);
		$this->assertSame('3', $changes->vanished);
		$this->assertReplayComplete();
	}

	/**
	 * In an empty mailbox there is nothing to fetch, the known UIDs were all expunged
	 */
	public function testChangesInEmptyMailbox(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX" (CONDSTORE)', "* 0 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 130] Highest\r\n"),
			$this->command('UID SEARCH RETURN (ALL) UID 1:2', "* ESEARCH (TAG \"A3\") UID\r\n"),
		), self::GMAIL_LOGIN);

		$changes = $this->inbox($connection)->getChanges(1700000000, 100, '1:2');
		$this->assertSame([], $changes->changed);
		$this->assertSame('1:2', $changes->vanished);
		$this->assertReplayComplete();
	}

	/**
	 * Without ESEARCH the UIDs that were found come as a list. Large sets are compared as ranges.
	 */
	public function testExpungedWithoutEsearch(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX" (CONDSTORE)', "* 5 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 100] Highest\r\n"),
			$this->command('UID FETCH 1:* (FLAGS) (CHANGEDSINCE 100)'),
			$this->command('UID SEARCH UID 3000000:3000005,1:2000000', "* SEARCH 2 1999999 3000000 3000002 3000003 3000004\r\n"),
		), 'OK [CAPABILITY IMAP4rev1 CONDSTORE] Logged in');

		$changes = $this->inbox($connection)->getChanges(1700000000, 100, '3000000:3000005,1:2000000');
		$this->assertSame('1,3:1999998,2000000,3000001,3000005', $changes->vanished);
		$this->assertReplayComplete();
	}

	public function testKnownUidsWithStar(): void
	{
		$connection = $this->login(fn() => [], self::GMAIL_LOGIN);
		$this->expectException(\InvalidArgumentException::class);
		$this->inbox($connection)->getChanges(1700000000, 100, '1:*');
	}

	/**
	 * Without the known UIDs and QRESYNC, the expunged messages aren't known
	 */
	public function testChangesWithoutKnownUids(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX" (CONDSTORE)', "* 3 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 100] Highest\r\n"),
			$this->command('UID FETCH 1:* (FLAGS) (CHANGEDSINCE 100)'),
		), self::GMAIL_LOGIN);

		$changes = $this->inbox($connection)->getChanges(1700000000, 100);
		$this->assertSame([], $changes->changed);
		$this->assertNull($changes->vanished);
		$this->assertNull($changes->getVanishedUids());
		$this->assertReplayComplete();
	}

	/**
	 * After the UID validity changed, the UIDs of the client point to other messages
	 */
	public function testChangesAfterUidValidityChanged(): void
	{
		$connection = $this->login(fn() => $this->command('SELECT "INBOX" (CONDSTORE)',
			"* 3 EXISTS\r\n* OK [UIDVALIDITY 1800000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 5] Highest\r\n"), self::GMAIL_LOGIN);

		$changes = $this->inbox($connection)->getChanges(1700000000, 100, '1:3');
		$this->assertTrue($changes->reset);
		$this->assertSame(1800000000, $changes->uidValidity);
		$this->assertReplayComplete();
	}

	public function testChangesInMailboxWithoutModSeq(): void
	{
		$connection = $this->login(fn() => $this->command('SELECT "INBOX" (CONDSTORE)',
			"* 3 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [NOMODSEQ] No permanent modsequences\r\n"), self::GMAIL_LOGIN);

		$this->assertTrue($this->inbox($connection)->getChanges(1700000000, 100)->reset);
		$this->assertReplayComplete();
	}

	public function testChangesWithoutCondstore(): void
	{
		$connection = $this->login(fn() => [], 'OK [CAPABILITY IMAP4rev1] Logged in');
		$this->assertTrue($this->inbox($connection)->getChanges(1700000000, 100)->reset);
		$this->assertReplayComplete();
	}

	public function testInvalidUidSet(): void
	{
		$connection = $this->login(fn() => [], self::GMAIL_LOGIN);
		$this->expectException(\InvalidArgumentException::class);
		$this->inbox($connection)->getChanges(1700000000, 100, '1:3 UNSEEN');
	}

	/**
	 * With CONDSTORE turned on, messages have their mod sequence
	 */
	public function testMessageModSeq(): void
	{
		$headers = "Subject: x\r\n\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('ENABLE CONDSTORE', "* ENABLED CONDSTORE\r\n"),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 (FLAGS MODSEQ BODY.PEEK[HEADER.FIELDS (SUBJECT)])',
				"* 1 FETCH (UID 1 FLAGS () MODSEQ (12345) BODY[HEADER.FIELDS (SUBJECT)] {" . strlen($headers) . "}\r\n$headers)\r\n"),
		), self::QRESYNC_LOGIN);

		$connection->enable('CONDSTORE');
		$message = $this->inbox($connection)->getMessage(1, false, ['FLAGS', 'SUBJECT']);
		$this->assertSame(12345, $message->modSeq);
		$this->assertReplayComplete();
	}

	/**
	 * A server without CONDSTORE answers BAD to HIGHESTMODSEQ
	 */
	public function testStatusWithoutCondstore(): void
	{
		$connection = $this->login(fn() => $this->command('STATUS "INBOX" (MESSAGES UIDNEXT UNSEEN)', "* STATUS INBOX (MESSAGES 3 UIDNEXT 4 UNSEEN 1)\r\n"),
			'OK [CAPABILITY IMAP4rev1] Logged in');
		$this->assertSame(['mailbox' => 'INBOX', 'messages' => 3, 'uidnext' => 4, 'unseen' => 1], $this->inbox($connection)->getStatus());
		$this->assertReplayComplete();
	}

	const OBJECTID_LOGIN = 'OK [CAPABILITY IMAP4rev1 OBJECTID] Logged in';

	/**
	 * IDs that stay the same when a message is moved or a mailbox renamed
	 */
	public function testObjectIds(): void
	{
		$headers = "Subject: x\r\n\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED . "* OK [MAILBOXID (F2212ea87-6097)] Ok\r\n"),
			$this->command('UID FETCH 1 (FLAGS EMAILID THREADID BODY.PEEK[HEADER.FIELDS (SUBJECT)])',
				"* 1 FETCH (UID 1 FLAGS () EMAILID (M6d99ac3275bb4e) THREADID NIL BODY[HEADER.FIELDS (SUBJECT)] {" . strlen($headers) . "}\r\n$headers)\r\n"),
		), self::OBJECTID_LOGIN);

		$inbox = $this->inbox($connection);
		$message = $inbox->getMessage(1, false, ['FLAGS', 'EMAILID', 'SUBJECT']);
		$this->assertSame('M6d99ac3275bb4e', $message->emailId);
		// the server has no threads
		$this->assertNull($message->threadId);
		$this->assertSame('F2212ea87-6097', $inbox->getId());
		$this->assertReplayComplete();
	}

	public function testMailboxIdFromStatus(): void
	{
		$connection = $this->login(fn() => $this->command('STATUS "INBOX" (MAILBOXID)', "* STATUS INBOX (MAILBOXID (F2212ea87-6097))\r\n"), self::OBJECTID_LOGIN);
		$this->assertSame('F2212ea87-6097', $this->inbox($connection)->getId());
		$this->assertReplayComplete();
	}

	public function testGmailIds(): void
	{
		$headers = "Subject: x\r\n\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 (FLAGS X-GM-MSGID X-GM-THRID BODY.PEEK[HEADER.FIELDS (SUBJECT)])',
				"* 1 FETCH (X-GM-THRID 1266894439832287888 X-GM-MSGID 1278455344230334865 UID 1 FLAGS () BODY[HEADER.FIELDS (SUBJECT)] {" . strlen($headers) . "}\r\n$headers)\r\n"),
		), self::GMAIL_LOGIN);

		$message = $this->inbox($connection)->getMessage(1, false, ['FLAGS', 'THREADID', 'SUBJECT']);
		$this->assertSame('1278455344230334865', $message->emailId);
		$this->assertSame('1266894439832287888', $message->threadId);
		$this->assertNull($this->inbox($connection)->getId());
		$this->assertReplayComplete();
	}

	/**
	 * Another object of the selected mailbox reads its state with a new SELECT
	 */
	public function testStateOfMailboxSelectedByAnotherObject(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('SELECT "INBOX"', "* 4 EXISTS\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n* OK [HIGHESTMODSEQ 9] Highest\r\n"),
		));
		$this->assertTrue($this->inbox($connection)->select());
		$inbox = $this->inbox($connection);
		$this->assertSame(1700000000, $inbox->getUidValidity());
		$this->assertSame(9, $inbox->getHighestModSeq());
		$this->assertReplayComplete();
	}

	const ACL_LOGIN = 'OK [CAPABILITY IMAP4rev1 ACL RIGHTS=texk] Logged in';

	public function testMyRights(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('MYRIGHTS "INBOX"', "* MYRIGHTS INBOX lrswipkxtecda\r\n"),
			$this->command('MYRIGHTS "shared/Sales"', "* MYRIGHTS \"shared/Sales\" lr\r\n"),
			$this->command('MYRIGHTS "Gone"', '', 'NO Mailbox doesn\'t exist: Gone'),
		), self::ACL_LOGIN);

		$this->assertSame('lrswipkxtecda', $this->inbox($connection)->getMyRights());
		$this->assertSame('lr', Mailbox::forName($connection, 'shared/Sales')->getMyRights());
		$this->assertFalse(Mailbox::forName($connection, 'Gone')->getMyRights());
		$this->assertReplayComplete();
	}

	public function testMyRightsWithoutAcl(): void
	{
		$connection = $this->login(fn() => [], self::GMAIL_LOGIN);
		$this->assertFalse($this->inbox($connection)->getMyRights());
		$this->assertReplayComplete();
	}

	/**
	 * With LIST-STATUS the counts of all mailboxes come with the list
	 */
	public function testAllMailboxesWithStatus(): void
	{
		$connection = $this->login(fn() => $this->command('LIST "" "*" RETURN (SUBSCRIBED SPECIAL-USE STATUS (MESSAGES UNSEEN HIGHESTMODSEQ))',
			"* LIST (\\HasNoChildren \\Subscribed) \"/\" \"INBOX\"\r\n* STATUS \"INBOX\" (MESSAGES 818 UNSEEN 3 HIGHESTMODSEQ 222404)\r\n" .
			"* LIST (\\HasChildren \\Noselect) \"/\" \"[Gmail]\"\r\n" .
			"* LIST (\\HasNoChildren \\Subscribed) \"/\" \"Gr&APw-&AN8-e\"\r\n* STATUS \"Gr&APw-&AN8-e\" (MESSAGES 2 UNSEEN 0 HIGHESTMODSEQ 10)\r\n"),
			self::GMAIL_LOGIN);

		$mailboxes = $connection->getAllMailboxes(['messages', 'unseen', 'highestmodseq']);
		$this->assertSame([['INBOX', 818, 3, 222404], ['[Gmail]', 0, null, null], ['Grüße', 2, 0, 10]],
			array_map(fn(Mailbox $m) => [$m->getName(), $m->getMessagesCount(), $m->getNoSelect() ? null : $m->getUnseenCount(), $m->getNoSelect() ? null : $m->getHighestModSeq()], $mailboxes));
		// no more commands: the counts were kept
		$this->assertReplayComplete();
	}

	/**
	 * Without LIST-STATUS every mailbox that can be selected gets a STATUS command
	 */
	public function testAllMailboxesWithStatusCommands(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('LIST "" "*" RETURN (SUBSCRIBED)', "* LIST (\\Subscribed) \"/\" INBOX\r\n* LIST (\\Noselect) \"/\" Archive\r\n* LIST () \"/\" \"Archive/2026\"\r\n"),
			$this->command('STATUS "INBOX" (MESSAGES UNSEEN)', "* STATUS INBOX (MESSAGES 3 UNSEEN 1)\r\n"),
			$this->command('STATUS "Archive/2026" (MESSAGES UNSEEN)', "* STATUS \"Archive/2026\" (MESSAGES 7 UNSEEN 0)\r\n"),
		), 'OK [CAPABILITY IMAP4rev1 LIST-EXTENDED] Logged in');

		$mailboxes = $connection->getAllMailboxes(['messages', 'unseen']);
		$this->assertSame([['INBOX', 3, 1], ['Archive', 0, null], ['Archive/2026', 7, 0]],
			array_map(fn(Mailbox $m) => [$m->getName(), $m->getMessagesCount(), $m->getNoSelect() ? null : $m->getUnseenCount()], $mailboxes));
		$this->assertReplayComplete();
	}

	public function testInvalidStatusItem(): void
	{
		$connection = $this->login(fn() => [], self::GMAIL_LOGIN);
		$this->expectException(\InvalidArgumentException::class);
		$connection->getAllMailboxes(['messages) (x']);
	}

	/**
	 * The source is BODY[], exactly as stored: Gmail unfolds the header lines of BODY[HEADER]
	 */
	public function testSource(): void
	{
		$source = "Received: from mx2.example.com\r\n\tby mx.example.com\r\nSubject: Hi\r\n\r\nHello\r\n";
		$fetch = "* 1 FETCH (UID 1 BODY[] {" . strlen($source) . "}\r\n$source)\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 BODY.PEEK[]', $fetch),
			$this->command('UID FETCH 1 BODY.PEEK[]', $fetch),
		));

		$message = $this->inbox($connection)->getMessage(1, true);
		$this->assertSame($source, $message->getSource());
		$fp = fopen('php://memory', 'w+');
		$message->getSource($fp);
		rewind($fp);
		$this->assertSame($source, stream_get_contents($fp));
		$this->assertReplayComplete();
	}

	/**
	 * All header fields, raw, in their order and with repeated fields
	 */
	public function testHeaders(): void
	{
		$header = "Received: from mx2.example.com\r\n\tby mx.example.com; Fri, 02 Jan 2026 10:00:01 +0000\r\n" .
			"Received: from client.example.com\r\nSubject: =?UTF-8?Q?Gr=C3=BC=C3=9Fe?=\r\nList-Unsubscribe: <mailto:leave@example.com>\r\n\r\n";
		$partHeader = "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 7bit\r\n\r\n";
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID FETCH 1 BODY.PEEK[HEADER]', "* 1 FETCH (UID 1 BODY[HEADER] {" . strlen($header) . "}\r\n$header)\r\n"),
			$this->command('UID FETCH 1 BODY.PEEK[1.MIME]', "* 1 FETCH (UID 1 BODY[1.MIME] {" . strlen($partHeader) . "}\r\n$partHeader)\r\n"),
		));

		$message = $this->inbox($connection)->getMessage(1, true);
		$this->assertSame([
			['name' => 'Received', 'value' => " from mx2.example.com\r\n\tby mx.example.com; Fri, 02 Jan 2026 10:00:01 +0000"],
			['name' => 'Received', 'value' => ' from client.example.com'],
			['name' => 'Subject', 'value' => ' =?UTF-8?Q?Gr=C3=BC=C3=9Fe?='],
			['name' => 'List-Unsubscribe', 'value' => ' <mailto:leave@example.com>'],
		], $message->getHeaders());
		// read once
		$this->assertSame([' <mailto:leave@example.com>'], $message->getHeaderValues('list-unsubscribe'));
		$this->assertCount(2, $message->getHeaderValues('Received'));
		$this->assertSame([], $message->getHeaderValues('X-Missing'));
		$this->assertSame([' 7bit'], $message->getHeaderValues('Content-Transfer-Encoding', '1.mime'));
		$this->assertReplayComplete();
	}

	public function testHeaderFieldsThatAreBroken(): void
	{
		$this->assertSame([
			['name' => 'Subject', 'value' => ' only LF'],
			['name' => 'X-Empty', 'value' => ''],
			['name' => 'Name With Space', 'value' => ' value: with colon'],
		], Message::parseHeaderFields("  folded before any field\nSubject: only LF\nno colon here\nX-Empty:\nName With Space : value: with colon\n\nBody: not a header\n"));
	}

	public function testInvalidHeaderSection(): void
	{
		$connection = $this->login(fn() => $this->command('SELECT "INBOX"', self::SELECTED));
		$message = $this->inbox($connection)->getMessage(1, true);
		$this->expectException(\InvalidArgumentException::class);
		$message->getHeaders('1]<0.10>');
	}

	public function testThreadSort(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID THREAD REFERENCES UTF-8 ALL', "* THREAD (1)(2 3)(4 (5)(6 7))((8)(9 10))\r\n"),
		));
		// 8 and 9 have no parent in the mailbox, but they are one thread
		$this->assertSame([1 => ['1'], 2 => ['3', '2'], 4 => ['7', '6', '5', '4'], 8 => ['10', '9', '8']], $this->inbox($connection)->threadSort());
		$this->assertReplayComplete();
	}
}
