<?php

namespace go\core\auth;

use go\core\mail\Mailer;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The collation of core_user ignores accents, so a search for john@exämple.com also finds the user with
 * john@example.com. The recovery link may not be sent to such an address: the domain can belong to somebody else.
 */
class RecoveryMailAddressTest extends TestCase
{
	private static User $user;
	private ?string $sendingDisabled;

	public static function setUpBeforeClass(): void
	{
		$name = uniqid('recoverymail');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'recoveryEmail' => $name . '@example.org',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		self::$user = $user;
	}

	public static function tearDownAfterClass(): void
	{
		User::delete(['id' => self::$user->id]);
	}

	protected function setUp(): void
	{
		go()->getDbConnection()->update('core_user', ['recoveryHash' => null], ['id' => self::$user->id])->execute();

		$this->sendingDisabled = Mailer::$sendingDisabled;
		Mailer::$sendingDisabled = 'Disabled for this test';
	}

	protected function tearDown(): void
	{
		Mailer::$sendingDisabled = $this->sendingDisabled;
	}

	/**
	 * The hash is saved just before the message is sent, so it shows if a link was made
	 */
	private function linkWasCreatedFor(string $email): bool
	{
		try {
			(new Authenticate())->sendRecoveryMail($email);
		} catch (\Exception $e) {
			$this->assertSame('Disabled for this test', $e->getMessage());
		}

		return go()->getDbConnection()
				->selectSingleValue('recoveryHash')
				->from('core_user')
				->where(['id' => self::$user->id])
				->single() !== null;
	}

	public static function lookAlikes(): array
	{
		return [
			'e-mail address' => ['%s@exämple.com'],
			'recovery e-mail address' => ['%s@éxample.org'],
			'full width letter' => ['%s@ｅxample.com'],
			'accent on the name' => ["%s\u{0301}@example.com"],
			'other domain' => ['%s@other.example'],
		];
	}

	#[DataProvider('lookAlikes')]
	public function testLookAlikeAddressGetsNoLink(string $format): void
	{
		$this->assertFalse($this->linkWasCreatedFor(str_replace('%s', self::$user->username, $format)));
	}

	public static function ownAddresses(): array
	{
		return [
			'e-mail address' => ['%s@example.com'],
			'recovery e-mail address' => ['%s@example.org'],
			'upper case' => ['%s@EXAMPLE.COM'],
		];
	}

	#[DataProvider('ownAddresses')]
	public function testOwnAddressGetsALink(string $format): void
	{
		$this->assertTrue($this->linkWasCreatedFor(str_replace('%s', self::$user->username, $format)));
	}

	public function testLinkIsSentToAddressOfUser(): void
	{
		Mailer::$sendingDisabled = null;
		$config = go()->getConfig();
		$logFile = tempnam(sys_get_temp_dir(), 'fakesmtp');
		$process = proc_open(
			[PHP_BINARY, dirname(__DIR__) . '/mail/fixtures/fake-smtp-server.php', $logFile],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);

		try {
			$port = (int) fgets($pipes[1]);
			$this->assertGreaterThan(0, $port, 'The fake SMTP server did not start');
			go()->setConfig(array_merge($config, ['mailerDebugHost' => '127.0.0.1', 'mailerDebugPort' => $port]));

			$this->assertTrue((new Authenticate())->sendRecoveryMail(strtoupper(self::$user->username) . '@EXAMPLE.ORG'));

			$this->assertStringContainsString('RCPT TO:<' . self::$user->username . '@example.org>', file_get_contents($logFile));
		} finally {
			go()->setConfig($config);
			array_map('fclose', $pipes);
			proc_terminate($process);
			proc_close($process);
			unlink($logFile);
		}
	}
}
