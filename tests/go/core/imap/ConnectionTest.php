<?php
namespace go\core\imap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Values like the username, password and mailbox name are put into IMAP commands. A line break in such a value
 * must not start a new command on the connection.
 */
class ConnectionTest extends TestCase
{
	private Connection $connection;

	/**
	 * @var resource The end of the server, which reads what the client wrote
	 */
	private $server;

	protected function setUp(): void
	{
		$this->connection = new Connection();
		[$client, $this->server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		(new \ReflectionMethod(Connection::class, 'attach'))->invoke($this->connection, Socket::fromStream($client, 'test'));
	}

	protected function tearDown(): void
	{
		$this->connection->close();
		if (is_resource($this->server)) {
			fclose($this->server);
		}
	}

	/**
	 * Let the server answer nothing: the client reads the end of the connection
	 */
	private function serverSendsNothing(): void
	{
		stream_socket_shutdown($this->server, STREAM_SHUT_WR);
	}

	/**
	 * What the client wrote
	 */
	private function written(): string
	{
		// prevent LOGOUT on disconnect
		$this->connection->close();
		return stream_get_contents($this->server);
	}

	public function testSendsCommand(): void
	{
		$this->connection->sendCommand('SELECT "INBOX"');
		$this->assertEquals("A1 SELECT \"INBOX\"\r\n", $this->written());
	}

	public static function injected(): array
	{
		return [
			'crlf' => ["secret\r\nA9 DELETE \"INBOX\""],
			'lf' => ["secret\nA9 DELETE \"INBOX\""],
			'cr' => ["secret\rA9 DELETE \"INBOX\""],
			'nul' => ["secret\0"],
		];
	}

	#[DataProvider('injected')]
	public function testLoginWithLineBreakIsRefused(string $password): void
	{
		$message = null;
		try {
			$this->connection->authenticate('user', $password);
		} catch (\Exception $e) {
			$message = $e->getMessage();
		}
		$this->assertEquals("", $this->written(), "Nothing may be written to the IMAP connection");
		$this->assertStringContainsString("INVALID IMAP INPUT DETECTED", (string) $message);
	}

	#[DataProvider('injected')]
	public function testMailboxNameStaysOneLine(string $name): void
	{
		$this->serverSendsNothing();
		try {
			$this->connection->selectMailbox($name);
		} catch (\Exception $e) {
			// there is no server to respond
		}
		$written = $this->written();
		$this->assertStringStartsWith('A1 SELECT "', $written);
		$this->assertEquals(strlen($written) - 2, strpos($written, "\r\n"), "The command must be one line");
		$this->assertFalse(strpbrk(substr($written, 0, -2), "\r\n\0"));
	}

	public static function logins(): array
	{
		return [
			'plain' => ['LOGIN "user" "s3cret"', 'LOGIN "user" "***"'],
			'escaped quote' => ['LOGIN "us\\"er" "s3c\\"ret\\\\"', 'LOGIN "us\\"er" "***"'],
			'other command' => ['SELECT "INBOX"', 'SELECT "INBOX"'],
			'xoauth2' => ['AUTHENTICATE XOAUTH2 dXNlcj11c2VyAWF1dGg9QmVhcmVyIHRva2VuAQE=', 'AUTHENTICATE XOAUTH2 ***'],
		];
	}

	#[DataProvider('logins')]
	public function testMaskCommand(string $command, string $expected): void
	{
		$this->assertSame($expected, Connection::maskCommand($command));
	}

	public function testLoginPasswordIsNotInTheDebugLog(): void
	{
		$debugger = go()->getDebugger();
		$enabled = $debugger->enabled;
		$debugger->enable(false);
		// only the entries of this test: those of other tests may hold objects that var_export() can't handle
		$before = count($debugger->getEntries());
		try {
			$this->connection->sendCommand('LOGIN "user" "s3cret"');
			$entries = var_export(array_slice($debugger->getEntries(), $before), true);
		} finally {
			$debugger->enabled = $enabled;
		}
		$this->written();
		$this->assertStringContainsString('LOGIN "user" "***"', $entries);
		$this->assertStringNotContainsString('s3cret', $entries);
	}

	public function testTokenIsNotInTheDebugLog(): void
	{
		$debugger = go()->getDebugger();
		$enabled = $debugger->enabled;
		$debugger->enable(false);
		$credentials = base64_encode("user=user\x01auth=Bearer s3cret-token\x01\x01");
		$this->serverSendsNothing();
		$before = count($debugger->getEntries());
		try {
			$this->connection->authenticateXOAuth2('user', 's3cret-token');
		} catch (\Exception) {
			// there is no server that answers
		} finally {
			$entries = var_export(array_slice($debugger->getEntries(), $before), true);
			$debugger->enabled = $enabled;
		}
		$this->assertStringContainsString("A1 AUTHENTICATE XOAUTH2 ***", $entries);
		$this->assertStringNotContainsString($credentials, $entries);
		$this->assertStringContainsString($credentials, $this->written(), 'The token is sent');
	}

	public static function controlCharacters(): array
	{
		return [["user\x01auth=Bearer other", "token"], ["user", "token\r\nA2 DELETE INBOX"], ["user", "tok\0en"]];
	}

	#[DataProvider('controlCharacters')]
	public function testXOAuth2WithControlCharactersIsRefused(string $username, string $token): void
	{
		try {
			$this->connection->authenticateXOAuth2($username, $token);
			$this->fail('No exception');
		} catch (\Exception $e) {
			$this->assertStringContainsString("INVALID IMAP INPUT DETECTED", $e->getMessage());
		}
		$this->assertSame("", $this->written(), "Nothing may be written to the IMAP connection");
	}

	public function testGetQuota(): void
	{
		fwrite($this->server, "* QUOTAROOT \"INBOX\" \"\"\r\n* QUOTA \"\" (STORAGE 10 512)\r\nA1 OK Getquotaroot completed\r\n");
		(new \ReflectionProperty(Connection::class, 'capabilities'))->setValue($this->connection, ['IMAP4REV1', 'QUOTA']);

		$this->assertSame(['usage' => 10, 'limit' => 512], $this->connection->getQuota());
		$this->assertSame("A1 GETQUOTAROOT \"INBOX\"\r\n", $this->written());
	}
}
