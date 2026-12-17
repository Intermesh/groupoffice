<?php

namespace go\core\imap;

use go\base\mail\imap\ReplayServer;
use PHPUnit\Framework\TestCase;

/**
 * {@see Connection} against a server that follows a transcript written by hand
 */
class ConnectionSessionTest extends TestCase
{
	use ScriptedConnectionTrait;

	public function testCapabilitiesOfTheLogin(): void
	{
		$connection = $this->login(fn() => []);
		// the capabilities came with the reply to LOGIN, so no CAPABILITY command is sent
		$this->assertTrue($connection->hasCapability('QUOTA'));
		$this->assertTrue($connection->hasCapability('thread=references'));
		$this->assertFalse($connection->hasCapability('ACL'));
		$this->assertReplayComplete();
	}

	public function testConnectReturnsTheGreeting(): void
	{
		$connection = $this->connect([]);
		$this->assertTrue($connection->isConnected());
		$this->assertFalse($connection->isAuthenticated());
		// the capabilities of the greeting
		$this->assertTrue($connection->hasCapability('STARTTLS'));
		$this->assertReplayComplete();

		$this->server = ReplayServer::forTranscript([['S', self::GREETING]]);
		$this->connection = new Connection();
		$greeting = $this->connection->connect('127.0.0.1', $this->server->port, false, 5);
		$this->assertInstanceOf(Response::class, $greeting);
		$this->assertSame(['OK', 'IMAP test server ready'], [$greeting->status, $greeting->text]);
		$this->assertReplayComplete();
	}

	public function testPreauthenticatedGreeting(): void
	{
		$connection = $this->connect([], "* PREAUTH [CAPABILITY IMAP4rev1] Logged in as user\r\n");
		$this->assertTrue($connection->isAuthenticated());
		$this->assertReplayComplete();
	}

	public function testServerRefusesTheConnection(): void
	{
		$this->server = ReplayServer::forTranscript([['S', "* BYE Too many connections\r\n"], ['wait']]);
		$this->connection = new Connection();
		$this->assertFalse($this->connection->connect('127.0.0.1', $this->server->port, false, 5));
		$this->assertSame('Too many connections', $this->connection->connectError);
		$this->assertFalse($this->connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testServerThatDoesntGreet(): void
	{
		$this->server = ReplayServer::forTranscript([['wait']]);
		$this->connection = new Connection();
		$start = microtime(true);
		$this->assertFalse($this->connection->connect('127.0.0.1', $this->server->port, false, 1));
		$this->assertLessThan(3, microtime(true) - $start);
		$this->assertNotEmpty($this->connection->connectError);
		$this->assertFalse($this->connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testServerThatDoesntSpeakImap(): void
	{
		$this->server = ReplayServer::forTranscript([['S', "SSH-2.0-OpenSSH_9.6\r\n"], ['wait']]);
		$this->connection = new Connection();
		$this->assertFalse($this->connection->connect('127.0.0.1', $this->server->port, false, 5));
		$this->assertFalse($this->connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testRefusedLogin(): void
	{
		$connection = $this->connect($this->command('LOGIN "user" "secret"', '', 'NO [AUTHENTICATIONFAILED] Authentication failed.'));
		$this->assertFalse($connection->authenticate('user', 'secret'));
		$this->assertFalse($connection->isAuthenticated());
		$this->assertTrue($connection->isConnected());
		$this->assertSame('NO [AUTHENTICATIONFAILED] Authentication failed.', $connection->getLoginError());
		$this->assertSame('AUTHENTICATIONFAILED', $connection->getLoginErrorCode());
		$this->assertReplayComplete();
	}

	public static function refusedLogins(): array
	{
		return [
			'wrong password' => ['NO [AUTHENTICATIONFAILED] Authentication failed.', 'AUTHENTICATIONFAILED', false],
			'no response code' => ['NO LOGIN failed.', null, false],
			'server unavailable' => ['NO [UNAVAILABLE] Temporary authentication failure', 'UNAVAILABLE', true],
		];
	}

	/**
	 * The sync of the e-mail module stops for a refused login, but tries again later when the server is unavailable
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('refusedLogins')]
	public function testConnectionSettingsThrowWhenTheLoginIsRefused(string $status, ?string $code, bool $temporary): void
	{
		$this->server = ReplayServer::forTranscript(array_merge([['S', self::GREETING]], $this->command('LOGIN "user" "secret"', '', $status)));
		$settings = new ConnectionSettings('127.0.0.1', $this->server->port, false, false, false, 'user', ConnectionSettings::AUTH_PLAIN, 'secret');
		try {
			$settings->connect(5);
			$this->fail('No exception');
		} catch (LoginRefusedException $e) {
			$this->assertSame($code, $e->responseCode);
			$this->assertSame($temporary, $e->isTemporary());
			$this->assertStringContainsString($status, $e->getMessage());
		}
		$this->assertReplayComplete();
	}

	/**
	 * A login that gets no answer isn't a refused login
	 */
	public function testLoginWithoutAnswer(): void
	{
		$connection = $this->connect([['C', "A1 LOGIN \"user\" \"secret\"\r\n"], ['wait']]);
		$connection->setLoginTimeout(0.3);
		$start = microtime(true);
		try {
			$connection->authenticate('user', 'secret');
			$this->fail('No exception');
		} catch (NoResponseException $e) {
			$this->assertStringContainsString("didn't answer the login of user within 0.3 seconds", $e->getMessage());
		}
		$this->assertLessThan(2, microtime(true) - $start);
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testConnectionClosedDuringLogin(): void
	{
		$connection = $this->connect([['C', "A1 LOGIN \"user\" \"secret\"\r\n"], ['close']]);
		try {
			$connection->authenticate('user', 'secret');
			$this->fail('No exception');
		} catch (NoResponseException $e) {
			$this->assertStringContainsString("closed the connection during the login of user", $e->getMessage());
		}
		$this->assertReplayComplete();
	}

	private static function xoauth2(string $username = 'user@example.com', string $token = 'ya29.token'): string
	{
		return 'AUTHENTICATE XOAUTH2 ' . base64_encode("user=$username\x01auth=Bearer $token\x01\x01");
	}

	public function testXOAuth2(): void
	{
		$connection = $this->connect($this->command(self::xoauth2(), '', 'OK [CAPABILITY IMAP4rev1 MOVE X-GM-EXT-1] user@example.com authenticated (Success)'));
		$this->assertTrue($connection->authenticateXOAuth2('user@example.com', 'ya29.token'));
		$this->assertTrue($connection->isAuthenticated());
		$this->assertNull($connection->getLoginError());
		$this->assertTrue($connection->hasCapability('X-GM-EXT-1'));
		$this->assertReplayComplete();
	}

	/**
	 * The server describes the error in a continuation request and waits for an empty line before it ends the command
	 */
	public function testRefusedXOAuth2(): void
	{
		$error = base64_encode('{"status":"400","schemes":"Bearer","scope":"https://mail.google.com/"}');
		$connection = $this->connect([
			['C', "A1 " . self::xoauth2() . "\r\n"],
			['S', "+ $error\r\n"],
			['C', "\r\n"],
			['S', "A1 NO [AUTHENTICATIONFAILED] Invalid credentials (Failure)\r\n"],
		]);
		// without the empty line, the server wouldn't answer
		$connection->setLoginTimeout(3);
		$start = microtime(true);
		$this->assertFalse($connection->authenticateXOAuth2('user@example.com', 'ya29.token'));
		$this->assertLessThan(2, microtime(true) - $start);
		$this->assertSame('NO [AUTHENTICATIONFAILED] Invalid credentials (Failure)', $connection->getLoginError());
		$this->assertReplayComplete();
	}

	/**
	 * Microsoft 365 sometimes refuses a valid token once. The login is tried again once, on a new connection.
	 */
	public function testXOAuth2IsTriedAgainOnce(): void
	{
		$notConnected = 'NO User is authenticated but not connected.';
		$connection = $this->connect([
			['C', "A1 " . self::xoauth2() . "\r\n"], ['S', "A1 $notConnected\r\n"],
			['C', "A2 LOGOUT\r\n"], ['S', "* BYE\r\nA2 OK LOGOUT completed.\r\n"], ['wait'],
			['accept'], ['S', self::GREETING],
			['C', "A3 " . self::xoauth2() . "\r\n"], ['S', "A3 $notConnected\r\n"],
		]);
		(new \ReflectionProperty(Connection::class, 'retryDelay'))->setValue($connection, 0);
		$this->assertFalse($connection->authenticateXOAuth2('user@example.com', 'ya29.token'));
		$this->assertSame($notConnected, $connection->getLoginError());
		$this->assertReplayComplete();
	}

	public function testXOAuth2SucceedsTheSecondTime(): void
	{
		$connection = $this->connect([
			['C', "A1 " . self::xoauth2() . "\r\n"], ['S', "A1 NO User is authenticated but not connected.\r\n"],
			['C', "A2 LOGOUT\r\n"], ['S', "* BYE\r\nA2 OK LOGOUT completed.\r\n"], ['wait'],
			['accept'], ['S', self::GREETING],
			['C', "A3 " . self::xoauth2() . "\r\n"], ['S', "A3 OK Authenticated\r\n"],
		]);
		(new \ReflectionProperty(Connection::class, 'retryDelay'))->setValue($connection, 0);
		$this->assertTrue($connection->authenticateXOAuth2('user@example.com', 'ya29.token'));
		$this->assertTrue($connection->isAuthenticated());
		$this->assertReplayComplete();
	}

	/**
	 * A password with 8-bit characters goes in a literal, and isn't in the debug log
	 */
	public function testNonAsciiPassword(): void
	{
		$debugger = go()->getDebugger();
		$enabled = $debugger->enabled;
		$debugger->enable(false);
		// only the entries of this test: those of other tests may hold objects that var_export() can't handle
		$before = count($debugger->getEntries());
		try {
			$connection = $this->connect([['C', "A1 LOGIN \"user\" {12}\r\n"], ['S', "+ OK\r\n"], ['C', "pä\"ss\\wörd\r\n"], ['S', "A1 OK Logged in\r\n"]]);
			$this->assertTrue($connection->authenticate('user', 'pä"ss\\wörd'));
			$entries = var_export(array_slice($debugger->getEntries(), $before), true);
		} finally {
			$debugger->enabled = $enabled;
		}
		$this->assertStringNotContainsString('wörd', $entries);
		$this->assertStringNotContainsString('w\\xc3\\xb6rd', $entries);
		$this->assertReplayComplete();
	}

	public function testLiteralWithNulIsRefused(): void
	{
		$connection = $this->connect([]);
		$this->expectExceptionMessage('INVALID IMAP INPUT DETECTED');
		try {
			$connection->sendCommand('APPEND "INBOX"', "a\0b");
		} finally {
			$this->assertReplayComplete();
		}
	}

	/**
	 * Some servers take an empty password as an anonymous login, so it isn't sent
	 */
	public function testEmptyPasswordIsNotSent(): void
	{
		$connection = $this->connect([]);
		$this->assertFalse($connection->authenticate('user', ''));
		$this->assertFalse($connection->isAuthenticated());
		$this->assertReplayComplete();
	}

	/**
	 * After the login, reads wait for the normal read timeout again
	 */
	public function testLoginTimeoutIsOnlyForTheLogin(): void
	{
		$connection = $this->login(fn() => [['C', "A2 NOOP\r\n"], ['wait']]);
		$reader = (new \ReflectionProperty(Connection::class, 'reader'))->getValue($connection);
		$this->assertSame(30.0, (new \ReflectionProperty(StreamReader::class, 'timeout'))->getValue($reader));
		$this->closeClient();
		$this->server->finish();
	}

	/**
	 * Without capabilities in the reply to LOGIN, they are asked once
	 */
	public function testCapabilityCommand(): void
	{
		$connection = $this->login(fn() => $this->command('CAPABILITY', "* CAPABILITY IMAP4rev1 QUOTA ESORT\r\n"), 'OK Logged in');
		$this->assertSame(['IMAP4REV1', 'QUOTA', 'ESORT'], $connection->getCapabilities());
		$this->assertTrue($connection->hasCapability('esort'));
		// a capability must match whole, not as part of another
		$this->assertFalse($connection->hasCapability('SORT'));
		$this->assertReplayComplete();
	}

	public function testSelectUnselectAndLogout(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', "* 3 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UNSELECT'),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
		));
		$result = $connection->selectMailbox('INBOX');
		$this->assertTrue($result->isOk());
		$this->assertSame(['3', 'EXISTS'], $result->find('EXISTS')[0]->tokens);
		$this->assertSame(['UIDVALIDITY', '1700000000'], $result->getCode('UIDVALIDITY'));
		$this->assertSame(['READ-WRITE'], $result->getCode('read-write'));
		$this->assertSame('INBOX', $connection->getSelectedMailbox());

		$this->assertTrue($connection->unselectMailbox());
		$this->assertNull($connection->getSelectedMailbox());

		$this->assertTrue($connection->disconnect());
		$this->assertFalse($connection->isAuthenticated());
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testFailedSelectClosesTheSelectedMailbox(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"'),
			$this->command('SELECT "Missing"', '', 'NO Mailbox doesn\'t exist'),
		));
		$connection->selectMailbox('INBOX');
		$result = $connection->selectMailbox('Missing');
		$this->assertFalse($result->isOk());
		$this->assertSame("NO Mailbox doesn't exist", $result->getStatusText());
		$this->assertNull($connection->getSelectedMailbox());
		$this->assertReplayComplete();
	}

	/**
	 * A literal with a quote in it. This failed with a TypeError when debugging was enabled.
	 */
	public function testLiteralWithDebugging(): void
	{
		$debugger = go()->getDebugger();
		$enabled = $debugger->enabled;
		$debugger->enable(false);
		try {
			$connection = $this->login(fn() => $this->command('UID FETCH 1 BODY.PEEK[1]', "* 1 FETCH (UID 1 BODY[1] {12}\r\nhello \"you\"\n)\r\n"));
			$result = $connection->execute('UID FETCH 1 BODY.PEEK[1]');
		} finally {
			$debugger->enabled = $enabled;
		}
		$this->assertTrue($result->isOk());
		$this->assertSame(['UID' => '1', 'BODY[1]' => "hello \"you\"\n"], $result->find('FETCH')[0]->getFetchItems());
		$this->assertReplayComplete();
	}

	/**
	 * A literal that breaks off must not be read forever, and the next command must not use the broken connection
	 */
	public function testConnectionLostInLiteral(): void
	{
		$connection = $this->login(fn() => [['C', "A2 UID FETCH 1 BODY.PEEK[1]\r\n"], ['S', "* 1 FETCH (UID 1 BODY[1] {100}\r\nonly part\r\n"], ['close']]);
		try {
			$connection->execute('UID FETCH 1 BODY.PEEK[1]');
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertStringContainsString('broke off after 11 of 100 bytes', $e->getMessage());
		}
		$this->assertFalse($connection->isAuthenticated());
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();

		$this->expectException(ConnectionLostException::class);
		$connection->execute('NOOP');
	}

	/**
	 * The reason of the server is in the exception when it ends the session
	 */
	public function testServerEndsTheSession(): void
	{
		$connection = $this->login(fn() => [['C', "A2 SELECT \"INBOX\"\r\n"], ['S', "* BYE Server shutting down\r\n"], ['close']]);
		try {
			$connection->selectMailbox('INBOX');
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertSame('The IMAP server ended the session: Server shutting down', $e->getMessage());
		}
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	/**
	 * The client stops reading at the BYE, also when the server doesn't close the connection
	 */
	public function testServerEndsTheSessionWithoutClosing(): void
	{
		$connection = $this->login(fn() => [['C', "A2 SELECT \"INBOX\"\r\n"], ['S', "* BYE Server shutting down\r\n"], ['wait']]);
		$start = microtime(true);
		try {
			$connection->selectMailbox('INBOX');
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertSame('The IMAP server ended the session: Server shutting down', $e->getMessage());
		}
		$this->assertLessThan(2, microtime(true) - $start);
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testResponseTimeLimit(): void
	{
		$connection = $this->login(fn() => [['C', "A2 UID SEARCH TEXT \"slow\"\r\n"], ['S', "* SEARCH 1 2"], ['wait']]);
		$connection->setResponseTimeLimit(0.3);
		$start = microtime(true);
		try {
			$connection->execute('UID SEARCH TEXT "slow"');
			$this->fail('No exception');
		} catch (TimeLimitException) {
		}
		$this->assertLessThan(2, microtime(true) - $start);
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	/**
	 * A FETCH that reports a flag change is in the result too
	 */
	public function testUnsolicitedResponses(): void
	{
		$connection = $this->login(fn() => $this->command('UID FETCH 1 BODY.PEEK[1]', "* 4 EXISTS\r\n* 1 FETCH (FLAGS (\\Seen))\r\n* 1 FETCH (UID 1 BODY[1] {2}\r\nhi)\r\n"));
		$result = $connection->execute('UID FETCH 1 BODY.PEEK[1]');
		$this->assertCount(2, $result->find('FETCH'));
		$this->assertSame(['4', 'EXISTS'], $result->find('EXISTS')[0]->tokens);
		$this->assertReplayComplete();
	}

	const IDLE_LOGIN = 'OK [CAPABILITY IMAP4rev1 IDLE] Logged in';

	/**
	 * The responses that came in the same packet as the continuation, which PHP has in its buffer already, aren't
	 * missed
	 */
	public function testIdleUntilNewMail(): void
	{
		$connection = $this->login(fn() => [
			['C', "A2 IDLE\r\n"], ['S', "+ idling\r\n* 1 RECENT\r\n* 4 EXISTS\r\n"],
			['C', "DONE\r\n"], ['S', "* 2 FETCH (FLAGS (\\Seen))\r\nA2 OK Idle completed\r\n"],
		], self::IDLE_LOGIN);

		$names = [];
		$this->assertTrue($connection->idle(function (Response $response) use (&$names): bool {
			$names[] = $response->getName();
			return $response->getName() !== 'EXISTS';
		}, 10));
		$this->assertSame(['RECENT', 'EXISTS', 'FETCH'], $names);
		$this->assertTrue($connection->isConnected());
		$this->assertReplayComplete();
	}

	/**
	 * After the timeout the client ends the IDLE, the connection stays usable
	 */
	public function testIdleTimeout(): void
	{
		$connection = $this->login(fn() => [
			['C', "A2 IDLE\r\n"], ['S', "+ idling\r\n"],
			['C', "DONE\r\n"], ['S', "A2 OK Idle completed\r\n"],
			['C', "A3 NOOP\r\n"], ['S', "A3 OK NOOP completed\r\n"],
		], self::IDLE_LOGIN);

		$start = microtime(true);
		$this->assertTrue($connection->idle(fn(Response $response) => $this->fail('No response expected'), 0.3));
		$this->assertGreaterThanOrEqual(0.3, microtime(true) - $start);
		$this->assertTrue($connection->execute('NOOP')->isOk());
		$this->assertReplayComplete();
	}

	public function testIdleRefused(): void
	{
		$connection = $this->login(fn() => [['C', "A2 IDLE\r\n"], ['S', "A2 BAD No mailbox selected\r\n"]], self::IDLE_LOGIN);
		$this->assertFalse($connection->idle(fn(Response $response) => true, 10));
		$this->assertSame('BAD No mailbox selected', $connection->getLastResponse()->getStatusText());
		$this->assertReplayComplete();
	}

	public function testServerEndsSessionDuringIdle(): void
	{
		$connection = $this->login(fn() => [['C', "A2 IDLE\r\n"], ['S', "+ idling\r\n* BYE Shutting down\r\n"]], self::IDLE_LOGIN);
		try {
			$connection->idle(fn(Response $response) => true, 10);
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertStringContainsString('Shutting down', $e->getMessage());
		}
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();
	}

	public function testIdleWithoutCapability(): void
	{
		$connection = $this->login(fn() => []);
		$this->expectExceptionMessage('no IDLE');
		$connection->idle(fn(Response $response) => true, 1);
	}
}
