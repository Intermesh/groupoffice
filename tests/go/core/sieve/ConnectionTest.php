<?php

namespace go\core\sieve;

use go\base\mail\imap\ReplayServer;
use go\core\imap\ConnectionLostException;
use go\core\imap\LoginRefusedException;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../base/mail/imap/ReplayServer.php';
require_once __DIR__ . '/../../base/mail/imap/ImapRecorder.php';

/**
 * The ManageSieve client against transcripts of a server, written after Dovecot Pigeonhole
 *
 * The transcripts don't use STARTTLS, as the replay server can't do TLS: the dev mail server is used for that.
 */
class ConnectionTest extends TestCase
{
	const CAPABILITIES = "\"IMPLEMENTATION\" \"Dovecot Pigeonhole\"\r\n"
		. "\"SIEVE\" \"fileinto vacation imap4flags\"\r\n"
		. "\"SASL\" \"PLAIN XOAUTH2\"\r\n"
		. "\"VERSION\" \"1.0\"\r\n";

	private ?ReplayServer $server = null;

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->server = null;
	}

	/**
	 * A server that plays the transcript after the greeting and a login with PLAIN
	 *
	 * @param array<array{0: string, 1?: string}> $transcript
	 */
	private function connect(array $transcript, string $capabilities = self::CAPABILITIES): Connection
	{
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', $capabilities . "OK \"Ready.\"\r\n"]],
			$transcript,
		));
		$connection = new Connection();
		$this->assertTrue($connection->connect('127.0.0.1', $this->server->port, false), (string) $connection->connectError);
		return $connection;
	}

	private static function login(): array
	{
		return [
			['C', "AUTHENTICATE \"PLAIN\" \"" . base64_encode("\0john\0secret") . "\"\r\n"],
			['S', "OK \"Logged in.\"\r\n"],
		];
	}

	private static function logout(): array
	{
		return [['C', "LOGOUT\r\n"], ['S', "OK \"Logout completed.\"\r\n"]];
	}

	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	public function testCapabilitiesAndScripts(): void
	{
		$connection = $this->connect(array_merge(
			self::login(),
			// a script named like a status, and one with a quote in its name
			[['C', "LISTSCRIPTS\r\n"], ['S', "\"OK\"\r\n\"filters \\\"new\\\"\" ACTIVE\r\nOK \"Listscripts completed.\"\r\n"]],
			[['C', "GETSCRIPT \"filters \\\"new\\\"\"\r\n"], ['S', "{6}\r\nkeep;\n\r\nOK \"Getscript completed.\"\r\n"]],
			self::logout(),
		));

		$this->assertSame(['fileinto', 'vacation', 'imap4flags'], $connection->getExtensions());
		$this->assertSame('1.0', $connection->getCapabilities()['VERSION']);
		$this->assertFalse($connection->hasCapability('STARTTLS'));

		$connection->authenticate('john', 'secret');
		$this->assertTrue($connection->isAuthenticated());
		$this->assertSame(['OK' => false, 'filters "new"' => true], $connection->listScripts());
		$this->assertSame("keep;\n", $connection->getScript('filters "new"'));
		$this->assertTrue($connection->disconnect());
		$this->assertReplayComplete();
	}

	public function testPutScriptWithWarnings(): void
	{
		$script = "require \"fileinto\";\r\nfileinto \"Invoices\";\r\n";
		$connection = $this->connect(array_merge(
			self::login(),
			[['C', "PUTSCRIPT \"filters\" {" . strlen($script) . "+}\r\n" . $script . "\r\n"], ['S', "OK (WARNINGS) \"line 2: folder may not exist\"\r\n"]],
			[['C', "CHECKSCRIPT {5+}\r\nkeep;\r\n"], ['S', "OK \"Script checked successfully.\"\r\n"]],
			[['C', "SETACTIVE \"filters\"\r\n"], ['S', "OK\r\n"]],
			[['C', "SETACTIVE \"\"\r\n"], ['S', "OK\r\n"]],
			self::logout(),
		));
		$connection->authenticate('john', 'secret');

		$this->assertSame('line 2: folder may not exist', $connection->putScript('filters', $script));
		$this->assertNull($connection->checkScript('keep;'), 'the text of a plain OK is no warning');
		$connection->setActive('filters');
		$connection->setActive(null);
		$connection->disconnect();
		$this->assertReplayComplete();
	}

	public function testErrors(): void
	{
		$error = "line 1: error: unknown command 'fileinot'.\r\nerror: validation failed.";
		$connection = $this->connect(array_merge(
			self::login(),
			// the errors of a script as a literal
			[['C', "CHECKSCRIPT {13+}\r\nfileinot \"x\";\r\n"], ['S', "NO {" . strlen($error) . "}\r\n" . $error . "\r\n"]],
			[['C', "DELETESCRIPT \"filters\"\r\n"], ['S', "NO (ACTIVE) \"You may not delete an active script\"\r\n"]],
			[['C', "HAVESPACE \"filters\" 999999\r\n"], ['S', "NO (QUOTA/MAXSIZE) \"Script is too large.\"\r\n"]],
			[['C', "GETSCRIPT \"missing\"\r\n"], ['S', "BYE (TRYLATER) \"Server shutting down.\"\r\n"]],
		));
		$connection->authenticate('john', 'secret');

		try {
			$connection->checkScript('fileinot "x";');
			$this->fail('The script has an error');
		} catch (SieveException $e) {
			$this->assertSame($error, $e->getMessage());
			$this->assertNull($e->responseCode);
		}

		try {
			$connection->deleteScript('filters');
			$this->fail('An active script can\'t be deleted');
		} catch (SieveException $e) {
			$this->assertSame('ACTIVE', $e->responseCode);
		}

		$this->assertFalse($connection->haveSpace('filters', 999999));

		try {
			$connection->getScript('missing');
			$this->fail('The server ends the connection');
		} catch (SieveException $e) {
			$this->assertTrue($e->hasCode('TRYLATER'));
		}
		$this->assertFalse($connection->isConnected());
		$this->assertReplayComplete();

		$this->expectException(ConnectionLostException::class);
		$connection->listScripts();
	}

	/**
	 * A refused XOAUTH2 login gets a challenge with the error, which the client answers to get the NO
	 */
	public function testRefusedXOAuth2Login(): void
	{
		$connection = $this->connect([
			['C', "AUTHENTICATE \"XOAUTH2\" \"" . base64_encode("user=john\x01auth=Bearer token\x01\x01") . "\"\r\n"],
			['S', "\"" . base64_encode('{"status":"401"}') . "\"\r\n"],
			['C', "\"\"\r\n"],
			['S', "NO (AUTH-TOO-WEAK) \"Authentication failed.\"\r\n"],
			['C', "LOGOUT\r\n"],
			['S', "OK\r\n"],
		]);

		try {
			$connection->authenticate('john', 'token', Connection::AUTH_XOAUTH2);
			$this->fail('The login is refused');
		} catch (LoginRefusedException $e) {
			$this->assertSame('AUTH-TOO-WEAK', $e->responseCode);
			$this->assertStringNotContainsString('token', $e->getMessage());
		}
		$this->assertFalse($connection->isAuthenticated());
		$connection->disconnect();
		$this->assertReplayComplete();
	}

	/**
	 * A line break or field separator in the credentials could add commands or SASL fields: nothing is sent
	 */
	public function testCredentialsWithControlCharactersAreRefused(): void
	{
		$connection = $this->connect([['C', "LOGOUT\r\n"], ['S', "OK\r\n"]]);

		foreach ([['john', "s3cret\r\nDELETESCRIPT \"x\"", Connection::AUTH_XOAUTH2], ["john\x01auth=Bearer other", 's3cret', Connection::AUTH_XOAUTH2], ["john\0admin", 's3cret', Connection::AUTH_PLAIN]] as [$username, $secret, $method]) {
			try {
				$connection->authenticate($username, $secret, $method);
				$this->fail('The login was sent');
			} catch (SieveException $e) {
				$this->assertStringNotContainsString('s3cret', $e->getMessage());
				$this->assertStringNotContainsString($username, $e->getMessage());
			}
		}
		$connection->disconnect();
		$this->assertReplayComplete();
	}

	public function testOnlyMethodsTheServerOffers(): void
	{
		$connection = $this->connect([['C', "LOGOUT\r\n"], ['S', "OK\r\n"]], "\"SASL\" \"PLAIN\"\r\n");

		try {
			$connection->authenticate('john', 'token', Connection::AUTH_XOAUTH2);
			$this->fail('XOAUTH2 isn\'t offered');
		} catch (SieveException $e) {
			$this->assertStringContainsString('XOAUTH2', $e->getMessage());
		}
		// without STARTTLS the password isn't sent in plain text
		$this->expectException(SieveException::class);
		try {
			$connection->startTLS();
		} finally {
			$connection->disconnect();
			$this->assertReplayComplete();
		}
	}

	/**
	 * Servers without RENAMESCRIPT (ManageSieve before version 1.0) get the script stored under the new name
	 */
	public function testRenameWithoutRenameScript(): void
	{
		$connection = $this->connect(array_merge(
			self::login(),
			[['C', "LISTSCRIPTS\r\n"], ['S', "\"old\" ACTIVE\r\nOK\r\n"]],
			[['C', "GETSCRIPT \"old\"\r\n"], ['S', "{5}\r\nkeep;\r\nOK\r\n"]],
			[['C', "PUTSCRIPT \"new\" {5+}\r\nkeep;\r\n"], ['S', "OK\r\n"]],
			[['C', "SETACTIVE \"new\"\r\n"], ['S', "OK\r\n"]],
			[['C', "DELETESCRIPT \"old\"\r\n"], ['S', "OK\r\n"]],
			self::logout(),
		), "\"SASL\" \"PLAIN\"\r\n");
		$connection->authenticate('john', 'secret');
		$connection->renameScript('old', 'new');
		$connection->disconnect();
		$this->assertReplayComplete();
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function invalidNames(): array
	{
		return [
			'empty' => [''],
			'line break' => ["a\r\nLOGOUT"],
			'NUL' => ["a\0b"],
			'not UTF-8' => ["caf\xe9"],
			'line separator' => ["a\u{2028}b"],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidNames')]
	public function testInvalidNamesAreRefused(string $name): void
	{
		// refused before anything is sent: the server only expects the logout
		$connection = $this->connect([['C', "LOGOUT\r\n"], ['S', "OK\r\n"]]);
		try {
			$connection->getScript($name);
			$this->fail('The name is invalid');
		} catch (\InvalidArgumentException) {
		}
		$connection->disconnect();
		$this->assertReplayComplete();
	}

	public function testServerThatDoesNotSpeakManageSieve(): void
	{
		$this->server = ReplayServer::forTranscript([['S', "* OK IMAP4rev1 ready\r\n"], ['wait', '']]);
		$connection = new Connection();
		$connection->setReadTimeout(2);
		$this->assertFalse($connection->connect('127.0.0.1', $this->server->port, false, 2));
		$this->assertNotEmpty($connection->connectError);
		$this->assertFalse($connection->isConnected());
	}
}
