<?php

namespace go\modules\community\imapauthenticator\model;

use go\core\model\User;
use go\modules\community\imapauthenticator\Module;
use PHPUnit\Framework\TestCase;

/**
 * The collation of core_user ignores accents, so a search for jöhn@example.com also finds the user john@example.com.
 * Somebody with that mailbox on the IMAP server may not log in as the other user.
 */
class AuthenticatorTest extends TestCase
{
	private static ?User $user = null;
	private static string $domain;

	private $process;
	private array $pipes = [];
	private string $logFile;
	private int $serverId;

	public static function setUpBeforeClass(): void
	{
		if (!go()->getModule('community', 'imapauthenticator')) {
			self::assertNotFalse(Module::get()->install(), 'Could not install imapauthenticator module');
		}

		self::$domain = uniqid('imapauth') . '.example.com';
		$user = new User();
		$user->setValues([
			'username' => 'john@' . self::$domain,
			'displayName' => 'John',
			'email' => 'john@' . self::$domain
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		self::$user = $user;
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$user) {
			User::delete(['id' => self::$user->id]);
			self::$user = null;
		}
	}

	protected function setUp(): void
	{
		// Accepts every login
		$this->logFile = tempnam(sys_get_temp_dir(), 'fakeimap');
		$this->process = proc_open(
			[PHP_BINARY, dirname(__DIR__, 3) . '/legacy/email/fixtures/fake-imap-server.php', $this->logFile],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$this->pipes
		);
		$port = (int) fgets($this->pipes[1]);
		$this->assertGreaterThan(0, $port, 'The fake IMAP server did not start');

		$db = go()->getDbConnection();
		$db->insert('imapauth_server', [
			'imapHostname' => '127.0.0.1',
			'imapPort' => $port,
			'imapEncryption' => null,
			'smtpHostname' => '127.0.0.1'
		])->execute();
		$this->serverId = (int) $db->getPDO()->lastInsertId();
		$db->insert('imapauth_server_domain', ['serverId' => $this->serverId, 'name' => self::$domain])->execute();
	}

	protected function tearDown(): void
	{
		if (isset($this->serverId)) {
			go()->getDbConnection()->delete('imapauth_server', ['id' => $this->serverId])->execute();
		}
		array_map('fclose', $this->pipes);
		proc_terminate($this->process);
		proc_close($this->process);
		unlink($this->logFile);
	}

	public function testLookAlikeMailboxCannotLoginAsOtherUser(): void
	{
		$username = 'jöhn@' . self::$domain;

		$this->assertFalse((new Authenticator())->authenticate($username, 'secret'));
		// A username with accents is sent as a literal
		$this->assertStringContainsString('LOGIN {' . strlen($username) . "}\r\n" . $username . ' ', file_get_contents($this->logFile), 'The IMAP server was not asked');
	}

	public function testUserCanLogin(): void
	{
		$user = (new Authenticator())->authenticate('John@' . self::$domain, 'secret');

		$this->assertInstanceOf(User::class, $user);
		$this->assertSame(self::$user->id, $user->id);
	}
}
