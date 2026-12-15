<?php

namespace go\base\mail;

use go\base\mail\imap\ImapScenario;
use go\base\mail\imap\ReplayServer;
use GO\Base\Mail\Imap;
use PHPUnit\Framework\TestCase;

/**
 * How {@see Imap} handles servers that misbehave during a session, with transcripts written by hand
 *
 * Recordings of real servers can't show this. See imap/replay-server.php for the actions of a transcript. A failed or
 * unanswered login and the response time limit are tested in {@see ImapTest}.
 */
class ImapErrorTest extends TestCase
{
	const GREETING = "* OK [CAPABILITY IMAP4rev1] IMAP test server ready\r\n";
	const LOGIN = "A1 LOGIN \"user\" \"secret\"\r\n";

	private ?ReplayServer $server = null;

	protected function setUp(): void
	{
		ImapScenario::reset();
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
	}

	/**
	 * Start a server for the transcript and connect a client
	 *
	 * @param array $transcript Actions of the server, see imap/replay-server.php
	 */
	private function connect(array $transcript): Imap
	{
		$this->server = ReplayServer::forTranscript($transcript);
		$imap = new Imap();
		$imap->connect('127.0.0.1', $this->server->port, 'user', 'secret');
		return $imap;
	}

	/**
	 * The transcript of a successful login
	 */
	private static function login(): array
	{
		return [['S', self::GREETING], ['C', self::LOGIN], ['S', "A1 OK Logged in\r\n"]];
	}

	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	const SELECT = "A2 SELECT \"INBOX\"\r\n";
	const SELECTED = "* 1 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] UIDs valid\r\n* OK [UIDNEXT 2] Predicted next UID\r\nA2 OK [READ-WRITE] Select completed.\r\n";
	const LOGOUT = "* BYE Logging out\r\n%s OK Logout completed.\r\n";

	/**
	 * Microsoft sometimes answers a correct login with "User is authenticated but not connected". The client then logs
	 * out, waits 2 seconds and logs in again on a new connection.
	 */
	public function testAzureNotConnectedLoginIsRetried(): void
	{
		$imap = $this->connect([
			['S', self::GREETING], ['C', self::LOGIN], ['S', "A1 NO User is authenticated but not connected.\r\n"],
			['C', "A2 LOGOUT\r\n"], ['S', sprintf(self::LOGOUT, 'A2')], ['wait'],
			['accept'], ['S', self::GREETING], ['C', "A3 LOGIN \"user\" \"secret\"\r\n"], ['S', "A3 OK Logged in\r\n"],
			['C', "A4 LOGOUT\r\n"], ['S', sprintf(self::LOGOUT, 'A4')],
		]);
		$this->assertTrue($imap->disconnect());
		$this->assertReplayComplete();
	}

	/**
	 * Current behaviour, not the wanted one: the client doesn't notice that the server ended the session with BYE. The
	 * next command fails with a PHP error about the socket instead of an exception of the client.
	 */
	public function testByeDuringSession(): void
	{
		$imap = $this->connect(array_merge(self::login(), [['C', self::SELECT], ['S', "* BYE Server shutting down\r\n"], ['close']]));
		$this->assertFalse($imap->select_mailbox('INBOX'));
		$this->assertStringContainsString('* BYE Server shutting down', $imap->last_error(false));
		$this->assertReplayComplete();

		try {
			$imap->get_folders();
			$this->fail('No exception');
		} catch (\ErrorException $e) {
			$this->assertStringContainsString('Broken pipe', $e->getMessage());
		}
	}

	/**
	 * Current behaviour, not the wanted one: when the connection breaks off in the middle of a literal, the client
	 * returns the part it received without an error. The server announced 100 bytes and sent 23.
	 */
	public function testConnectionLostInLiteral(): void
	{
		$imap = $this->connect(array_merge(self::login(), [
			['C', self::SELECT], ['S', self::SELECTED],
			['C', "A3 UID FETCH 1 BODY.PEEK[1]\r\n"], ['S', "* 1 FETCH (UID 1 BODY[1] {100}\r\nonly part of the body\r\n"], ['close'],
		]));
		$imap->select_mailbox('INBOX');
		$this->assertSame("only part of the body\r\n", $imap->get_message_part(1, '1', true));
		$this->assertReplayComplete();
	}
}
