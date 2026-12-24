<?php

namespace go\modules\legacy\email;

use go\core\model\Acl;
use go\core\model\User;
use GO\Base\Util\Crypt;
use GO\Email\Controller\AccountController;
use GO\Email\Model\Account;
use go\modules\community\email\model\Account as AccountEntity;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/SharedAccountTrait.php';

/**
 * The stored password of an e-mail account is only sent to the server it was entered for. A user who may change the
 * account could otherwise get the password with a server of their own.
 */
class PasswordForNewServerTest extends TestCase
{
	use SharedAccountTrait;

	protected function setUp(): void
	{
		$this->setUpSharedAccount(Acl::LEVEL_MANAGE);
		$this->actAs($this->other->id);
	}

	protected function tearDown(): void
	{
		$this->tearDownSharedAccount();
	}

	/**
	 * Change the account without connecting to the server
	 */
	private function change(array $attributes): Account
	{
		$account = Account::model()->findByPk($this->account->id);
		$account->checkImapConnectionOnSave = false;
		$account->setAttributes($attributes);
		$account->save();
		return $account;
	}

	private function stored(): array
	{
		return go()->getDbConnection()->select('host, smtp_host, password, smtp_password, force_smtp_login')
			->from('em_accounts')->where('id', '=', $this->account->id)->single();
	}

	public function testSubmitDoesNotConnectToNewHostWithStoredPassword(): void
	{
		// Without the "Change accounts" right the host is ignored, see AccountRightsTest
		$this->actAs(User::ID_SUPER_ADMIN);

		// A server of the attacker
		$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
		$this->assertNotFalse($server, (string) $error);
		$port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

		$response = $this->invoke(new AccountController(), 'actionSubmit', [[
			'id' => $this->account->id,
			'host' => 'localhost',
			'port' => $port,
			'password' => '',
			'name' => 'Owner',
			'signature' => ''
		]]);

		$connection = @stream_socket_accept($server, 0);
		fclose($server);

		$this->assertFalse($connection, 'GroupOffice connected to the new server');
		$this->assertFalse($response['success']);
		$this->assertArrayHasKey('password', $response['validationErrors']);
		$this->assertSame('127.0.0.1', $this->stored()['host']);
	}

	public function testNewHostWithPasswordIsSaved(): void
	{
		// also when it's the same password
		$account = $this->change(['host' => 'imap.example.com', 'password' => 'secret']);

		$this->assertSame([], $account->getValidationErrors());
		$stored = $this->stored();
		$this->assertSame('imap.example.com', $stored['host']);
		$this->assertSame('secret', Crypt::decrypt($stored['password']));
	}

	public function testOtherChangesDoNotNeedPassword(): void
	{
		$account = $this->change(['host' => '127.0.0.1', 'port' => 2, 'sent' => 'Sent items', 'smtp_host' => 'smtp.example.com']);

		$this->assertSame([], $account->getValidationErrors());
		$this->assertSame('smtp.example.com', $this->stored()['smtp_host']);
	}

	public function testNewSmtpHostWithImapCredentialsNeedsPassword(): void
	{
		// the IMAP server has the password already
		$this->assertSame([], $this->change(['force_smtp_login' => true])->getValidationErrors());

		$account = $this->change(['smtp_host' => 'smtp.example.com']);
		$this->assertArrayHasKey('password', $account->getValidationErrors());
		$this->assertSame('127.0.0.1', $this->stored()['smtp_host']);
	}

	public function testEnablingImapCredentialsForOtherSmtpHostNeedsPassword(): void
	{
		$this->assertSame([], $this->change(['smtp_host' => 'smtp.example.com'])->getValidationErrors());

		$account = $this->change(['force_smtp_login' => true]);
		$this->assertArrayHasKey('password', $account->getValidationErrors());
		$this->assertEmpty($this->stored()['force_smtp_login']);
	}

	public function testEnablingImapCredentialsWithTheApiNeedsPassword(): void
	{
		$this->assertSame([], $this->change(['smtp_host' => 'smtp.example.com'])->getValidationErrors());

		$entity = AccountEntity::findById($this->account->id);
		$this->assertArrayNotHasKey('smtp_host', $entity->toArray());
		$entity->setValues(['force_smtp_login' => true]);
		$this->assertFalse($entity->save());
		$this->assertTrue($entity->hasValidationErrors('password'));
		$this->assertEmpty($this->stored()['force_smtp_login']);

		$entity = AccountEntity::findById($this->account->id);
		$entity->setValues(['force_smtp_login' => true, 'password' => 'secret']);
		$this->assertTrue($entity->save(), $entity->getValidationErrorsAsString());
	}

	public function testNewSmtpHostNeedsSmtpPassword(): void
	{
		$this->assertSame([], $this->change(['smtp_username' => 'smtp', 'smtp_password' => 'smtp-secret'])->getValidationErrors());

		$account = $this->change(['smtp_host' => 'smtp.example.com']);
		$this->assertArrayHasKey('smtp_password', $account->getValidationErrors());
		$this->assertSame('127.0.0.1', $this->stored()['smtp_host']);

		$account = $this->change(['smtp_host' => 'smtp.example.com', 'smtp_password' => 'smtp-secret']);
		$this->assertSame([], $account->getValidationErrors());
	}

	public function testUnusedSmtpPasswordIsRemovedForNewSmtpHost(): void
	{
		$this->change(['smtp_username' => 'smtp', 'smtp_password' => 'smtp-secret']);

		// Disabling authentication first must not keep the password for the new server
		$account = $this->change(['smtp_host' => 'smtp.example.com', 'smtp_username' => '']);
		$this->assertSame([], $account->getValidationErrors());
		$this->assertSame('', Account::model()->findByPk($this->account->id)->decryptSmtpPassword());
	}
}
