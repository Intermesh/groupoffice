<?php

namespace go\base\mail\imap;

use GO\Base\Mail\Imap;

/**
 * Test {@see Imap} against a server that follows a transcript written by hand
 *
 * See replay-server.php for the actions of a transcript.
 */
trait ScriptedServerTrait
{
	const GREETING = "* OK [CAPABILITY IMAP4rev1] IMAP test server ready\r\n";
	const LOGIN = "A1 LOGIN \"user\" \"secret\"\r\n";

	private ?ReplayServer $server = null;

	/**
	 * The client of the last {@see connect()}
	 */
	private ?Imap $imap = null;

	/**
	 * The number of the last command in the transcript, see {@see command()}
	 */
	private int $tag = 1;

	protected function setUp(): void
	{
		ImapScenario::reset();
		$this->tag = 1;
	}

	protected function tearDown(): void
	{
		// the server waits for the client to close the connection, also when a test failed before the end
		if (isset($this->imap)) {
			// close the socket without LOGOUT, also the one of a client that doesn't keep it in $handle
			(fn() => $this->closeSocket())->call($this->imap);
		}
		if ($this->server && getenv('IMAP_REPLAY_LOG') && !$this->status()->isSuccess()) {
			// the log of the server, when a test fails before it checks the log
			fwrite(STDERR, "\n" . $this->server->finish());
		}
		$this->server?->stop();
	}

	/**
	 * Start a server for the transcript and connect a client
	 *
	 * @param array $transcript Actions of the server, see replay-server.php
	 */
	private function connect(array $transcript): Imap
	{
		$this->server = ReplayServer::forTranscript($transcript);
		$this->imap = $this->createClient();
		$this->imap->connect('127.0.0.1', $this->server->port, 'user', 'secret');
		return $this->imap;
	}

	/**
	 * The client to test, see {@see ImapClient}
	 */
	protected function createClient(): Imap
	{
		return ImapClient::create();
	}

	/**
	 * The transcript of a successful login
	 */
	private static function login(): array
	{
		return [['S', self::GREETING], ['C', self::LOGIN], ['S', "A1 OK Logged in\r\n"]];
	}

	/**
	 * The transcript of the next command and its response
	 *
	 * @param string $command The command without the tag and CRLF
	 * @param string $untagged The untagged lines of the response
	 * @param string $status The status of the tagged line
	 */
	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	/**
	 * The transcript of the CAPABILITY command, which the client sends before the first command that depends on one
	 */
	private function capability(string $capabilities = 'IMAP4rev1'): array
	{
		return $this->command('CAPABILITY', "* CAPABILITY $capabilities\r\n");
	}

	/**
	 * Assert that the client did what the transcript expects
	 *
	 * The server waits until the client closes the connection, so this closes the socket of the client without LOGOUT.
	 */
	private function assertReplayComplete(): void
	{
		if (isset($this->imap)) {
			// close the socket without LOGOUT, also the one of a client that doesn't keep it in $handle
			(fn() => $this->closeSocket())->call($this->imap);
		}
		$log = $this->server->finish();
		$this->assertStringContainsString('replay complete', $log, $log);
	}
}
