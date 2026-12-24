<?php

namespace go\modules\legacy\email;

use go\core\model\Acl;
use go\core\model\User;
use GO\Email\Model\Account;
use go\modules\community\oauth2client\model\Oauth2Client;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/SharedAccountTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';

/**
 * The OAuth 2.0 tokens of an e-mail account are only sent to the servers it was authorized for. A user who may change
 * the account could otherwise get access to the mailbox with a server of their own.
 */
class OAuthTokenForNewServerTest extends TestCase
{
	use SharedAccountTrait;
	use \go\modules\business\ModuleTablesTrait;

	private ?string $clientId = null;

	public static function setUpBeforeClass(): void
	{
		self::installModuleTables('community', 'oauth2client', go()->getEnvironment()->getInstallPath() . '/go/modules/community/oauth2client/install/install.sql');
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->setUpSharedAccount(Acl::LEVEL_MANAGE);
		$this->actAs(User::ID_SUPER_ADMIN);

		$client = new Oauth2Client();
		$client->setValues([
			'name' => uniqid('client'),
			'defaultClientId' => 1, // Google
			'clientId' => 'client-id',
			'clientSecret' => 'client-secret',
			'projectId' => 'project'
		]);
		$this->assertTrue($client->save(), $client->getValidationErrorsAsString());
		$this->clientId = $client->id;

		go()->getDbConnection()->insert('oauth2client_account', [
			'accountId' => $this->account->id,
			'oauth2ClientId' => $client->id,
			'token' => 'access-token',
			'refreshToken' => 'refresh-token',
			'expires' => time() + 3600
		])->execute();
	}

	protected function tearDown(): void
	{
		if(isset($this->account)) {
			go()->getDbConnection()->delete('oauth2client_account', ['accountId' => $this->account->id])->execute();
		}
		if(isset($this->clientId)) {
			Oauth2Client::delete(['id' => $this->clientId]);
		}
		$this->tearDownSharedAccount();
	}

	private function tokens(): array
	{
		return go()->getDbConnection()->select('token, refreshToken')->from('oauth2client_account')
			->where('accountId', '=', $this->account->id)->single();
	}

	private const TOKENS = ['token' => 'access-token', 'refreshToken' => 'refresh-token'];
	private const NO_TOKENS = ['token' => null, 'refreshToken' => null];

	public function testNewHostClearsTokensBeforeConnecting(): void
	{
		// A server of the attacker
		$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
		$this->assertNotFalse($server, (string) $error);

		$account = Account::model()->findByPk($this->account->id);
		$account->host = 'localhost';
		$account->port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
		$account->password = 'any';
		$this->assertTrue($account->save());

		$connection = @stream_socket_accept($server, 0);
		fclose($server);
		$this->assertFalse($connection, 'GroupOffice connected to the new server');
		$this->assertEquals(self::NO_TOKENS, $this->tokens());
	}

	public function testNewSmtpHostClearsTokens(): void
	{
		$account = Account::model()->findByPk($this->account->id);
		$account->smtp_host = 'smtp.example.com';
		$this->assertTrue($account->save());
		$this->assertEquals(self::NO_TOKENS, $this->tokens());
	}

	public function testOtherChangesKeepTokens(): void
	{
		$account = Account::model()->findByPk($this->account->id);
		$account->checkImapConnectionOnSave = false;
		$account->port = 2;
		$account->smtp_port = 2;
		$account->sent = 'Sent items';
		$this->assertTrue($account->save());
		$this->assertEquals(self::TOKENS, $this->tokens());
	}
}
