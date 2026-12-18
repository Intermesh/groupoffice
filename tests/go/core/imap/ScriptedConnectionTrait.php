<?php

namespace go\core\imap;

use go\base\mail\imap\ReplayServer;

/**
 * Test {@see Connection} against a server that follows a transcript written by hand
 *
 * See tests/go/base/mail/imap/replay-server.php for the actions of a transcript.
 */
trait ScriptedConnectionTrait
{
	const GREETING = "* OK [CAPABILITY IMAP4rev1 LITERAL+ STARTTLS] IMAP test server ready\r\n";

	private ?ReplayServer $server = null;

	private ?Connection $connection = null;

	/**
	 * The number of the last command in the transcript, see {@see command()}
	 */
	private int $tag = 0;

	protected function setUp(): void
	{
		$this->tag = 0;
	}

	protected function tearDown(): void
	{
		// the server waits for the client to close the connection, also when a test failed before the end
		$this->closeClient();
		if ($this->server && getenv('IMAP_REPLAY_LOG') && !$this->status()->isSuccess()) {
			fwrite(STDERR, "\n" . $this->server->finish());
		}
		$this->server?->stop();
	}

	/**
	 * Start a server for the transcript and connect a client, without logging in
	 *
	 * @param array $transcript Actions of the server after the greeting, see replay-server.php
	 */
	private function connect(array $transcript, string $greeting = self::GREETING): Connection
	{
		$this->server = ReplayServer::forTranscript(array_merge([['S', $greeting]], $transcript));
		$this->connection = new Connection();
		$this->connection->connect('127.0.0.1', $this->server->port, false, 5);
		return $this->connection;
	}

	/**
	 * Start a server for the transcript, connect a client and log in
	 *
	 * @param \Closure $transcript Returns the actions of the server after the login, see replay-server.php. It's called
	 *   after the LOGIN command got its tag, so {@see command()} numbers the commands right.
	 * @param string $loginStatus The tagged reply to LOGIN
	 */
	private function login(\Closure $transcript, string $loginStatus = 'OK [CAPABILITY IMAP4rev1 SORT THREAD=REFERENCES QUOTA UIDPLUS MOVE] Logged in'): Connection
	{
		$login = $this->command('LOGIN "user" "secret"', '', $loginStatus);
		$connection = $this->connect(array_merge($login, $transcript()));
		$this->assertTrue($connection->authenticate('user', 'secret'));
		return $connection;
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

	private function closeClient(): void
	{
		if (!$this->connection) {
			return;
		}
		$handle = (new \ReflectionProperty(Connection::class, 'handle'))->getValue($this->connection);
		if (is_resource($handle)) {
			fclose($handle);
		}
	}

	/**
	 * Assert that the client did what the transcript expects
	 *
	 * The server waits until the client closes the connection, so this closes the socket of the client without LOGOUT.
	 */
	private function assertReplayComplete(): void
	{
		$this->closeClient();
		$log = $this->server->finish();
		$this->assertStringContainsString('replay complete', $log, $log);
	}
}
