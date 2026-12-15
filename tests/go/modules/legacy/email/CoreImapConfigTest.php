<?php

namespace go\modules\legacy\email;

use go\base\mail\imap\ReplayServer;
use GO\Base\Mail\CoreImap;
use GO\Base\Mail\Imap;
use GO\Base\Util\Crypt;
use GO\Email\Model\Account;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The config option "coreImap" makes e-mail accounts connect with {@see CoreImap}
 */
class CoreImapConfigTest extends TestCase
{
	private ?ReplayServer $server = null;

	private mixed $config = null;

	protected function setUp(): void
	{
		if (!\GO::modules()->isInstalled('email')) {
			$this->markTestSkipped('The email module is required');
		}
		$this->config = (fn() => $this->config)->call(go());
	}

	protected function tearDown(): void
	{
		$config = $this->config;
		(fn() => $this->config = $config)->call(go());
		$this->server?->stop();
	}

	public static function clients(): array
	{
		return [
			'switched on' => [true, CoreImap::class],
			'switched off' => [false, Imap::class],
		];
	}

	#[DataProvider('clients')]
	public function testAccountConnectsWithTheConfiguredClient(bool $coreImap, string $class): void
	{
		$config = go()->getConfig();
		$config['coreImap'] = $coreImap;
		(fn() => $this->config = $config)->call(go());

		$this->server = ReplayServer::forTranscript([
			['S', "* OK IMAP ready\r\n"], ['C', "A1 LOGIN \"user\" \"secret\"\r\n"], ['S', "A1 OK Logged in\r\n"],
			['C', "A2 LOGOUT\r\n"], ['S', "* BYE Logging out\r\nA2 OK Logout completed.\r\n"],
		]);

		// a new account, so it isn't saved and doesn't look for OAuth2 settings
		$account = new Account();
		$account->host = '127.0.0.1';
		$account->port = $this->server->port;
		$account->username = 'user';
		$account->password = Crypt::encrypt('secret');
		$account->imap_encryption = '';

		$imap = $account->justConnect();
		$this->assertSame($class, get_class($imap));
		$account->closeImapConnection();
		$this->assertStringContainsString('replay complete', $this->server->finish());
	}

	public function testOnlyPasswordAndOAuth2LoginsAreSupported(): void
	{
		$this->assertTrue(CoreImap::supports('plain'));
		$this->assertTrue(CoreImap::supports('googleoauth2'));
		$this->assertTrue(CoreImap::supports('Azure'));
		$this->assertFalse(CoreImap::supports('cram-md5'));
		$this->assertFalse(CoreImap::supports('xoauth2'));
	}
}
