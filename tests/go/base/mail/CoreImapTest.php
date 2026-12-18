<?php

namespace go\base\mail;

use go\base\mail\imap\ScriptedServerTrait;
use GO\Base\Mail\CoreImap;
use GO\Base\Mail\Imap;
use PHPUnit\Framework\TestCase;

/**
 * What {@see CoreImap} does differently from {@see Imap}, with the methods that use {@see \go\core\imap\Mailbox}
 */
class CoreImapTest extends TestCase
{
	use ScriptedServerTrait;

	const SELECTED = "* 3 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] UIDs valid\r\n* OK [UIDNEXT 4] Predicted next UID\r\n";

	protected function createClient(): Imap
	{
		return new CoreImap();
	}

	protected function tearDown(): void
	{
		\GO::config()->imap_sort_on_date = false;
		\GO::config()->disable_imap_capabilities = '';
	}

	/**
	 * The commands of the connection and of the old methods are numbered as one
	 */
	public function testMoveWithMove(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1 MOVE'),
			$this->command('UID MOVE 1:3,7 "Trash"', "* OK [COPYUID 1 1:3,7 10:13] Moved\r\n"),
			$this->command('UID SEARCH ALL', "* SEARCH 4\r\n"),
		));
		$imap->select_mailbox('INBOX');
		$this->assertTrue($imap->move([7, 1, 2, 3], 'Trash'));
		$this->assertSame(['4'], $imap->search('ALL'));
		$this->assertReplayComplete();
	}

	/**
	 * The old client sent a command for every 2 UIDs of a list of more than 500
	 */
	public function testManyUidsInOneCommand(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1 MOVE'),
			$this->command('UID MOVE 1:1000 "Trash"'),
		));
		$imap->select_mailbox('INBOX');
		$this->assertTrue($imap->move(range(1, 1000), 'Trash'));
		$this->assertReplayComplete();
	}

	/**
	 * A capability turned off in the config isn't used
	 */
	public function testMoveTurnedOffInConfig(): void
	{
		\GO::config()->disable_imap_capabilities = 'MOVE';
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1 MOVE'),
			$this->command('UID COPY 2 "Trash"'),
			$this->command('UID STORE 2 +FLAGS.SILENT (\Deleted \Seen)'),
			$this->command('EXPUNGE'),
		));
		$imap->select_mailbox('INBOX');
		$this->assertTrue($imap->move([2], 'Trash'));
		$this->assertReplayComplete();
	}

	public function testMoveRefused(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1 MOVE'),
			$this->command('UID MOVE 2 "Missing"', '', "NO [TRYCREATE] Mailbox doesn't exist"),
		));
		$imap->select_mailbox('INBOX');
		$this->assertFalse($imap->move([2], 'Missing'));
		$this->assertStringContainsString("Mailbox doesn't exist", $imap->last_error());
		$this->assertReplayComplete();
	}

	public function testCopy(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID COPY 1:3,5 "Archive"', '', 'OK [COPYUID 1 1:3,5 20:23] Copied'),
		));
		$imap->select_mailbox('INBOX');
		$this->assertTrue($imap->copy([5, 3, 2, 1], 'Archive'));
		$this->assertReplayComplete();
	}

	/**
	 * Flags of many messages are set in one command, in ranges
	 */
	public function testFlagsOfManyMessages(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID STORE 1:1000,1200 +FLAGS.SILENT (\Seen)'),
			$this->command('UID STORE 4 -FLAGS.SILENT (\Flagged $label1)'),
		));
		$imap->select_mailbox('INBOX');
		$this->assertTrue($imap->set_message_flag(array_merge(range(1, 1000), [1200]), '\Seen'));
		$this->assertTrue($imap->set_message_flag([4], ' \Flagged  $label1 ', true));
		$this->assertReplayComplete();
	}

	/**
	 * The email module passes the flag of the request, so it must not be able to add a command
	 */
	public function testInvalidFlagIsRefused(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
		));
		$imap->select_mailbox('INBOX');
		try {
			$imap->set_message_flag([1], "\\Seen)\r\nA9 DELETE \"INBOX\"");
			$this->fail('No exception');
		} catch (\InvalidArgumentException $e) {
			$this->assertStringContainsString('Invalid IMAP flag', $e->getMessage());
		}
		$this->assertReplayComplete();
	}

	public function testDeleteWithoutExpunge(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID STORE 2 +FLAGS.SILENT (\Deleted \Seen)'),
		));
		$imap->select_mailbox('INBOX');
		$this->assertTrue($imap->delete([2], false));
		$this->assertReplayComplete();
	}

	public function testExpungeRefused(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->command('UID STORE 2 +FLAGS.SILENT (\Deleted \Seen)'),
			$this->command('EXPUNGE', '', 'NO Mailbox is read-only'),
		));
		$imap->select_mailbox('INBOX');
		$this->assertFalse($imap->delete([2]));
		$this->assertStringContainsString('read-only', $imap->last_error());
		$this->assertReplayComplete();
	}

	/**
	 * A file is sent from disk, not read into memory first
	 */
	public function testAppendFile(): void
	{
		$source = "Subject: From a file\r\n\r\n" . str_repeat("line of the message\r\n", 1000);
		$path = tempnam(sys_get_temp_dir(), 'imap');
		file_put_contents($path, $source);
		try {
			$imap = $this->connect(array_merge(self::login(),
				$this->command('SELECT "Sent"', self::SELECTED),
				[['C', 'A' . ($this->tag + 1) . " APPEND \"Sent\" (\\Seen) {" . strlen($source) . "}\r\n"], ['S', "+ Ready\r\n"], ['C', $source . "\r\n"]],
				[['S', 'A' . ++$this->tag . " OK [APPENDUID 1 4] Append completed.\r\n"]],
			));
			$file = new class($path) extends \GO\Base\Fs\File {
				public function getContents()
				{
					throw new \LogicException("The file was read into memory");
				}
			};
			$this->assertTrue($imap->append_message('Sent', $file, '\Seen'));
			$this->assertReplayComplete();
		} finally {
			unlink($path);
		}
	}

	public function testSortRefused(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1 SORT'),
			$this->command('UID SORT (ARRIVAL) US-ASCII ALL', '', 'NO Sort failed'),
		));
		$imap->select_mailbox('INBOX');
		try {
			$imap->sort_mailbox('ARRIVAL');
			$this->fail('No exception');
		} catch (\Exception $e) {
			$this->assertSame('Sort error: NO Sort failed', $e->getMessage());
		}
		$this->assertReplayComplete();
	}

	/**
	 * Without SORT the client sorts on the arrival time, or with imap_sort_on_date on the Date header
	 */
	public function testSortOnDateHeaderWithoutSortCommand(): void
	{
		\GO::config()->imap_sort_on_date = true;
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1'),
			$this->command('UID FETCH 1:* (INTERNALDATE BODY.PEEK[HEADER.FIELDS (DATE)])',
				"* 1 FETCH (UID 1 INTERNALDATE \"01-Jan-2026 10:00:00 +0000\" BODY[HEADER.FIELDS (DATE)] {39}\r\nDate: Sat, 03 Jan 2026 10:00:00 +0000\r\n\r\n)\r\n" .
				"* 2 FETCH (UID 2 INTERNALDATE \"02-Jan-2026 10:00:00 +0000\" BODY[HEADER.FIELDS (DATE)] {39}\r\nDate: Thu, 01 Jan 2026 10:00:00 +0000\r\n\r\n)\r\n"),
		));
		$imap->select_mailbox('INBOX');
		$this->assertSame(['1', '2'], $imap->sort_mailbox('DATE', true));
		$this->assertSame(2, $imap->sort_count);
		$this->assertReplayComplete();
	}

	/**
	 * Threads and the old sort keys still use the old methods
	 */
	public function testThreadsUseTheOldMethod(): void
	{
		$imap = $this->connect(array_merge(self::login(),
			$this->command('SELECT "INBOX"', self::SELECTED),
			$this->capability('IMAP4rev1 SORT'),
			$this->command('UID SORT (ARRIVAL) US-ASCII ALL', "* SORT 1 2\r\n"),
		));
		$imap->select_mailbox('INBOX');
		$this->assertSame(['1', '2'], $imap->sort_mailbox('THREAD_O'));
		$this->assertReplayComplete();
	}
}
