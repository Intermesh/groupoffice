<?php

namespace go\base\mail;

use go\base\mail\imap\ScriptedServerTrait;
use GO\Base\Mail\Imap;
use go\base\mail\imap\ImapClient;
use PHPUnit\Framework\TestCase;

/**
 * Regression tests for bugs that were fixed in {@see Imap}, with transcripts written by hand
 *
 * Each test names the commit of the fix. See imap/replay-server.php for the actions of a transcript.
 */
class ImapRegressionTest extends TestCase
{
	use ScriptedServerTrait;

	const SELECTED = "* 1 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] UIDs valid\r\n* OK [UIDNEXT 2] Predicted next UID\r\n";

	/**
	 * 917428dda: a % in the name of the target folder broke sprintf() in copy() and move()
	 */
	public function testPercentInFolderName(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('UID COPY 1 "100% done"'),
			$this->capability('IMAP4rev1 MOVE'),
			$this->command('UID MOVE 2 "100% done"'),
		));
		$this->assertTrue($imap->copy([1], '100% done'));
		$this->assertTrue($imap->move([2], '100% done'));
		$this->assertReplayComplete();
	}

	/**
	 * 9c4bba7ed: quotes in folder names were escaped twice in commands and not unescaped in the folder list
	 */
	public function testQuotesInFolderName(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->capability(),
			$this->command('LIST "" "*"', "* LIST (\\HasNoChildren) \"/\" \"Say \\\"hi\\\"\"\r\n"),
			$this->command('LSUB "" "*"'),
			$this->command('UID COPY 1 "Say \\"hi\\""'),
			$this->command('GETACL "Say \\"hi\\""', "* ACL \"Say \\\"hi\\\"\" user lrswipkxtecda\r\n"),
		));
		$folders = $imap->list_folders(false);
		$this->assertSame(['Say "hi"'], array_keys($folders));
		$this->assertSame('Say "hi"', $folders['Say "hi"']['name']);
		$this->assertTrue($imap->copy([1], 'Say "hi"'));
		$this->assertNotEmpty($imap->get_acl('Say "hi"'));
		$this->assertReplayComplete();
	}

	/**
	 * ab9e0d313: square brackets in a folder name cut the name off (#561)
	 */
	public function testBracketsInFolderName(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->capability(),
			$this->command('LIST "" "*"', "* LIST (\\HasNoChildren) \"/\" \"Projects [2020]/Done\"\r\n* LIST (\\HasNoChildren) \"/\" [2021]Archive\r\n"),
			$this->command('LSUB "" "*"'),
		));
		$this->assertEqualsCanonicalizing(['Projects [2020]/Done', '[2021]Archive'], array_keys($imap->list_folders(false)));
		$this->assertReplayComplete();
	}

	/**
	 * 24ba16874 and 5ed2e2601: folders of servers with \ as delimiter
	 */
	public function testBackslashDelimiter(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->capability(),
			$this->command('LIST "" "*"', "* LIST (\\HasChildren) \"\\\\\" INBOX\r\n* LIST (\\HasNoChildren) \"\\\\\" \"INBOX\\\\Sub\"\r\n"),
			$this->command('LSUB "" "*"'),
			$this->command('SELECT "INBOX\\Sub"', self::SELECTED),
		));
		$folders = $imap->list_folders(false);
		$this->assertSame(['INBOX', 'INBOX\\Sub'], array_keys($folders));
		$this->assertSame('\\', $folders['INBOX\\Sub']['delimiter']);
		$this->assertNotFalse($imap->select_mailbox('INBOX\\Sub'));
		$this->assertReplayComplete();
	}

	/**
	 * f23ef2ca6 and 2cb993b98: base64 in lines with a length that isn't a multiple of 4 was decoded wrong, or not at
	 * all
	 */
	public function testBase64LinesOfAnyLength(): void
	{
		$data = '';
		for ($i = 0; $i < 600; $i++) {
			$data .= chr(($i * 37) % 256);
		}
		$base64 = base64_encode($data);
		$lines = [];
		$lengths = [61, 59, 63, 57, 2, 77];
		for ($i = 0, $pos = 0; $pos < strlen($base64); $i++) {
			$lines[] = substr($base64, $pos, $lengths[$i % count($lengths)]);
			$pos += $lengths[$i % count($lengths)];
		}
		$body = implode("\r\n", $lines) . "\r\n";

		$imap = $this->connect(array_merge(self::login(),
			$this->command('UID FETCH 1 BODY[1]', "* 1 FETCH (UID 1 BODY[1] {" . strlen($body) . "}\r\n$body)\r\n"),
		));
		$this->assertSame($data, $imap->get_message_part_decoded(1, '1', 'base64'));
		$this->assertReplayComplete();
	}

	/**
	 * 3f1fb842e and 5e3851276: some servers first send the \Seen flag that the fetch sets, in a FETCH line of its own.
	 * The message part then wasn't found and was downloaded as zero bytes. After the fix the client read the whole
	 * response, and next waited for a response that never came.
	 */
	public function testMessagePartAfterFlagsUpdate(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('UID FETCH 1 BODY[1]', "* 1 FETCH (FLAGS (\\Seen))\r\n* 1 FETCH (UID 1 BODY[1] {5}\r\nhello)\r\n"),
		));
		// turns a regression into a failure after 2 seconds instead of the read timeout of 30
		$imap->responseTimeLimit = 2;
		$start = microtime(true);
		$this->assertSame('hello', $imap->get_message_part(1, '1'));
		$this->assertLessThan(2, microtime(true) - $start, "The client must not wait for another response");
		$this->assertReplayComplete();
	}

	/**
	 * 63a4296f9: the flags took everything up to the last parenthesis of the response, when other data followed them
	 */
	public function testFlagsFollowedByOtherData(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('UID FETCH 1:2 (FLAGS INTERNALDATE)',
				"* 1 FETCH (UID 1 FLAGS (\\Seen \\Flagged) INTERNALDATE \"02-Jan-2026 03:04:05 +0000\")\r\n" .
				"* 2 FETCH (UID 2 INTERNALDATE \"03-Jan-2026 03:04:05 +0000\" FLAGS (\\Answered))\r\n"),
		));
		$this->assertSame([
			['uid' => 1, 'flags' => ['\\Seen', '\\Flagged'], 'date' => '02-Jan-2026 03:04:05 +0000'],
			['uid' => 2, 'flags' => ['\\Answered'], 'date' => '03-Jan-2026 03:04:05 +0000'],
		], $imap->get_flags('1:2'));
		$this->assertReplayComplete();
	}

	/**
	 * fed27cd81: a body structure that the server continues on the next line after a literal
	 */
	public function testBodyStructureWithLiteral(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('UID FETCH 1 BODYSTRUCTURE',
				"* 1 FETCH (UID 1 BODYSTRUCTURE ((\"text\" \"plain\" (\"charset\" \"us-ascii\") NIL NIL \"7bit\" 5 1 NIL NIL NIL NIL)" .
				"(\"application\" \"pdf\" (\"name\" {10}\r\nreport.pdf\r\n) NIL NIL \"base64\" 100 NIL (\"attachment\" (\"filename\" \"report.pdf\")) NIL NIL) \"mixed\" (\"boundary\" \"b\") NIL NIL NIL))\r\n"),
		));
		$structure = $imap->get_message_structure(1);
		$this->assertSame('report.pdf', $structure[2]['name'] ?? null, json_encode($structure));
		$this->assertReplayComplete();
	}

	/**
	 * 8b057e694: get_uidnext() returned the next UID of the selected mailbox for any mailbox (#1333)
	 */
	public function testUidnextOfOtherMailbox(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('STATUS "Sent" (UIDNEXT)', "* STATUS \"Sent\" (UIDNEXT 17)\r\n"),
		));
		$imap->select_mailbox('INBOX');
		$this->assertEquals(17, $imap->get_uidnext('Sent'));
		$this->assertReplayComplete();
	}

	/**
	 * 7d5b2bcbc: a text attachment in us-ascii without a charset in an HTML meta tag was converted from windows-1252,
	 * which garbled UTF-8 text that was labelled us-ascii
	 */
	public function testUsAsciiTextIsNotConvertedFromWindows1252(): void
	{
		$body = "Gr\u{fc}\u{df}e\r\n";
		$imap = $this->connect(array_merge(self::login(),
			$this->command('UID FETCH 1 BODY[1]', "* 1 FETCH (UID 1 BODY[1] {" . strlen($body) . "}\r\n$body)\r\n"),
		));
		$this->assertSame($body, $imap->get_message_part_decoded(1, '1', '8bit', 'us-ascii'));
		$this->assertReplayComplete();
	}

	/**
	 * 5d1b88689: a line without CRLF at the end of the connection, as after a failed STARTTLS, was read forever
	 */
	public function testLineWithoutCrlfBeforeClose(): void
	{
		$imap = $this->connect(array_merge(self::login(), [
			['C', "A2 SELECT \"INBOX\"\r\n"], ['S', "* 1 EXISTS"], ['close'],
		]));
		// turns a regression into a failure instead of a test that never ends
		$imap->responseTimeLimit = 5;
		$this->assertFalse($imap->select_mailbox('INBOX'));
		$this->assertReplayComplete();
	}

	/**
	 * 3de7eb3cb: the subscribed folders are listed once per connection, also for the folders the server lists without
	 * their parent folder (#38467)
	 */
	public function testSubscribedFoldersAreListedOnce(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->capability(),
			$this->command('LIST "" "*"', "* LIST (\\HasNoChildren) \"/\" INBOX\r\n* LIST (\\HasNoChildren) \"/\" \"Shared/Team\"\r\n* LIST (\\HasNoChildren) \"/\" \"Shared/Other\"\r\n"),
			$this->command('LSUB "" "*"', "* LSUB () \"/\" INBOX\r\n* LSUB () \"/\" \"Shared/Team\"\r\n"),
		));
		$folders = $imap->list_folders(false);
		$this->assertTrue($folders['Shared/Team']['subscribed']);
		$this->assertFalse($folders['Shared/Other']['subscribed']);
		$this->assertSame(['INBOX', 'Shared/Team'], array_keys($imap->get_subscribed_folders()));
		$this->assertReplayComplete();
	}

	/**
	 * 0ad127f5f: find_body_parts() without a structure returned false, which broke count() in ImapMessage
	 */
	public function testFindBodyPartsWithoutStructure(): void
	{
		$imap = ImapClient::create();
		$this->assertSame(['text_found' => false, 'parts' => []], $imap->find_body_parts([]));
	}
}
