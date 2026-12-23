<?php
namespace go\modules\legacy\smime;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Mail\Mailer;
use GO\Base\Mail\SmimeMessage;
use GO\Email\Controller\MessageController;
use GO\Email\Model\Account;
use GO\Email\Model\Alias;
use GO\Smime\EventHandlers;
use GO\Smime\Model\PublicCertificate;
use PHPUnit\Framework\TestCase;

/**
 * The database ignores accents, so it finds the certificate of john@example.com for john@exämple.com. The certificate of
 * such a look-alike address may not be used or replaced.
 */
class LookAlikeCertificateTest extends TestCase
{
	private static bool $installedModule = false;

	private $authState;
	private $smimeSession;
	private Account $account;

	public static function setUpBeforeClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		if (!\GO::modules()->isInstalled('email')) {
			self::markTestSkipped('The email module is required');
		}
		if (!\GO::modules()->isInstalled('smime')) {
			\GO\Base\Model\Module::install('smime');
			self::$installedModule = true;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$installedModule) {
			go()->getDbConnection()->delete('core_module', ['name' => 'smime', 'package' => null])->execute();
			go()->getDbConnection()->exec('DROP TABLE IF EXISTS smi_account_settings, smi_pkcs12, smi_certs');
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		$this->smimeSession = \GO::session()->values['smime'] ?? null;

		$account = new Account();
		$account->user_id = User::ID_SUPER_ADMIN;
		$account->host = '127.0.0.1';
		$account->port = 1;
		$account->imap_encryption = '';
		$account->smtp_encryption = '';
		$account->username = 'smime';
		$account->password = 'secret';
		$account->smtp_host = '127.0.0.1';
		$account->smtp_port = 1;
		$account->checkImapConnectionOnSave = false;
		$this->assertTrue($account->save(true), var_export($account->getValidationErrors(), true));
		$this->account = $account;

		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$csr = openssl_csr_new(['commonName' => 'Test', 'emailAddress' => 'sender@example.com'], $key, ['digest_alg' => 'sha256']);
		$x509 = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
		$this->assertTrue(openssl_pkcs12_export($x509, $p12, $key, 'certpass'));

		go()->getDbConnection()->insert('smi_pkcs12', [
			'account_id' => $account->id,
			'cert' => $p12,
			'serial' => '1',
			'valid_since' => new \DateTime('-1 hour'),
			'valid_until' => new \DateTime('+1 day'),
			'provided_by' => 'test'
		])->execute();

		\GO::session()->values['smime']['passwords'][$account->id] = 'certpass';
	}

	protected function tearDown(): void
	{
		if (isset($this->smimeSession)) {
			\GO::session()->values['smime'] = $this->smimeSession;
		} else {
			unset(\GO::session()->values['smime']);
		}
		if (isset($this->account)) {
			go()->getDbConnection()->delete('smi_pkcs12', ['account_id' => $this->account->id])->execute();
			$this->account->delete(true);
		}
		go()->setAuthState($this->authState);
		\go\core\orm\Entity::clearCache();
	}

	/**
	 * Encrypting with it would let somebody else read the message
	 */
	public function testCertificateOfLookAlikeAddressIsNotUsed(): void
	{
		$cert = new PublicCertificate();
		$cert->user_id = User::ID_SUPER_ADMIN;
		$cert->email = 'john@example.com';
		$cert->cert = 'certificate of john@example.com';
		$this->assertTrue($cert->save());

		try {
			$message = new SmimeMessage();
			$message->setTo('john@exämple.com');
			$response = [];

			$this->expectException(\Exception::class);
			$this->expectExceptionMessage('john@exämple.com');
			EventHandlers::beforeSend(new MessageController(), $response, $message, Mailer::newGoInstance(), $this->account, new Alias(), ['sign_smime' => '0', 'encrypt_smime' => '1']);
		} finally {
			$cert->delete(true);
		}
	}

	public function testImportDoesNotReplaceCertificateOfLookAlikeAddress(): void
	{
		$john = "-----BEGIN CERTIFICATE-----\njohn";
		$other = "-----BEGIN CERTIFICATE-----\nother";
		$new = "-----BEGIN CERTIFICATE-----\nnew";

		try {
			$this->assertTrue(PublicCertificate::import($john, ['john@example.com']));
			$this->assertTrue(PublicCertificate::import($other, ['john@exämple.com']));

			$this->assertSame($john, PublicCertificate::findByEmail('john@example.com')->cert);
			$this->assertSame($other, PublicCertificate::findByEmail('john@exämple.com')->cert);

			// The same address does replace it
			$this->assertTrue(PublicCertificate::import($new, ['John@Example.com']));
			$this->assertSame($new, PublicCertificate::findByEmail('john@example.com')->cert);
		} finally {
			go()->getDbConnection()->delete('smi_certs', ['email' => 'john@example.com'])->execute();
		}
	}
}
