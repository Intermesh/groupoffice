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
		$this->assertFalse($connection->hasCapability('ACL'));
		$this->assertReplayComplete();
	}

	public function testConnectReturnsTheGreeting(): void
	{
		$this->server = ReplayServer::forTranscript([['S', self::GREETING]]);
		$this->connection = new Connection();
		$this->assertSame(self::GREETING, $this->connection->connect('127.0.0.1', $this->server->port, false, 5));
		$this->assertReplayComplete();
	}

	public function testRefusedLogin(): void
	{
		$connection = $this->connect($this->command('LOGIN "user" "secret"', '', 'NO [AUTHENTICATIONFAILED] Authentication failed.'));
		$this->assertFalse($connection->authenticate('user', 'secret'));
		$this->assertFalse($connection->isAuthenticated());
		$this->assertSame("A1 NO [AUTHENTICATIONFAILED] Authentication failed.\r\n", $connection->lastCommandStatus);
		$this->assertReplayComplete();
	}

	/**
	 * Without capabilities in the reply to LOGIN, they are asked once. This failed with "Array to string conversion".
	 */
	public function testCapabilityCommand(): void
	{
		$connection = $this->login(fn() => $this->command('CAPABILITY', "* CAPABILITY IMAP4rev1 QUOTA SORT\r\n"), 'OK Logged in');
		$this->assertSame('CAPABILITY IMAP4rev1 QUOTA SORT', $connection->getCapability());
		$this->assertTrue($connection->hasCapability('sort'));
		$this->assertFalse($connection->hasCapability('ACL'));
		$this->assertReplayComplete();
	}

	public function testSelectUnselectAndLogout(): void
	{
		$connection = $this->login(fn() => array_merge(
			$this->command('SELECT "INBOX"', "* 3 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1700000000] UIDs valid\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UNSELECT'),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
		));
		$response = $connection->selectMailbox('INBOX');
		$this->assertTrue($response['success']);
		$this->assertSame([['* 3 EXISTS'], ['* 0 RECENT'], ['* OK [UIDVALIDITY 1700000000] UIDs valid']], $response['data']);
		$this->assertSame('INBOX', $connection->getSelectedMailbox());

		$this->assertTrue($connection->unselectMailbox());
		$this->assertNull($connection->getSelectedMailbox());

		$this->assertTrue($connection->disconnect());
		$this->assertFalse($connection->isAuthenticated());
		$this->assertReplayComplete();
	}

	/**
	 * A literal is put in the response as a quoted string. This failed with a TypeError when debugging was enabled.
	 */
	public function testLiteralWithDebugging(): void
	{
		$debugger = go()->getDebugger();
		$enabled = $debugger->enabled;
		$debugger->enable(false);
		try {
			$connection = $this->login(fn() => $this->command('UID FETCH 1 BODY.PEEK[1]', "* 1 FETCH (UID 1 BODY[1] {12}\r\nhello \"you\"\n)\r\n"));
			$connection->sendCommand('UID FETCH 1 BODY.PEEK[1]');
			$response = $connection->getResponse();
		} finally {
			$debugger->enabled = $enabled;
		}
		$this->assertTrue($response['success']);
		$this->assertSame([["* 1 FETCH (UID 1 BODY[1] \"hello \"you\"\n\")"]], $response['data']);
		$this->assertReplayComplete();
	}

	/**
	 * A literal that breaks off must not be read forever
	 */
	public function testConnectionLostInLiteral(): void
	{
		$connection = $this->login(fn() => [['C', "A2 UID FETCH 1 BODY.PEEK[1]\r\n"], ['S', "* 1 FETCH (UID 1 BODY[1] {100}\r\nonly part\r\n"], ['close']]);
		$connection->sendCommand('UID FETCH 1 BODY.PEEK[1]');
		try {
			$connection->getResponse();
			$this->fail('No exception');
		} catch (\Exception $e) {
			$this->assertStringContainsString('broke off after 11 of 100 bytes', $e->getMessage());
		}
		$this->assertFalse($connection->isAuthenticated());
		$this->assertReplayComplete();
	}
}
