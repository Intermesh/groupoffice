<?php

namespace go\modules\community\smime;

use go\core\fs\Blob;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\Address;
use go\core\mail\Smime;
use go\core\mail\SmimeTestCertificates;
use go\core\util\DateTime;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\smime\controller\SmimeCertificate as SmimeCertificateController;
use go\modules\community\smime\model\SmimePublicCertificate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SmimeFixtureTrait.php';
require_once __DIR__ . '/../email/fixtures/ImapReplayTrait.php';

/**
 * Encrypted and signed messages are read with the certificate of the account. What is decrypted is never stored,
 * unless the user saves a part.
 */
class SmimeReaderTest extends TestCase
{
	use SmimeFixtureTrait;
	use ImapReplayTrait;

	const SECRET = 'The launch code is 4711';

	const ATTACHMENT = 'Confidential plan 0815';

	private static string $authorityFile;

	private static mixed $config;

	private string $emailId;

	public static function setUpBeforeClass(): void
	{
		self::setUpSmime();
		// trust the test authority, like an administrator does with the setting of the old smime module
		self::$authorityFile = SmimeTestCertificates::authorityFile();
		$property = new \ReflectionProperty(go(), 'config');
		self::$config = $property->getValue(go());
		$property->setValue(go(), array_merge(go()->getConfig(), ['smime_root_cert_location' => self::$authorityFile]));
	}

	public static function tearDownAfterClass(): void
	{
		(new \ReflectionProperty(go(), 'config'))->setValue(go(), self::$config);
		unlink(self::$authorityFile);
		self::tearDownSmime();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
		$this->addOwnerCertificate();

		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox',
		])->execute();
		$mailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 5);
		$message->flags = [];
		$message->internaldate = new DateTime();
		$message->size = 4000;
		$message->subject = 'Plans';
		$message->from = new Address('bob@example.com', 'Bob');
		$message->setBodyStructure(['APPLICATION', 'PKCS7-MIME', ['SMIME-TYPE', 'enveloped-data', 'NAME', 'smime.p7m'], null, null, 'BASE64', '3000']);
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$this->emailId = (string) $index->addMessage($mailboxId, $message);
		$index->flush();
	}

	protected function tearDown(): void
	{
		$this->stopServer();
		Passwords::forget((int) $this->account->id);
		$this->actAs('admin');
		SmimePublicCertificate::delete(['user_id' => array_map(fn($user) => $user->id, self::$users)]);
		$this->tearDownAccount();
	}

	/**
	 * A message of Bob with an attachment, signed by Bob and encrypted for the recipients
	 *
	 * @param string[] $recipients The addresses of the certificates it's encrypted for
	 */
	private static function message(array $recipients = ['owner@example.com'], bool $sign = true): string
	{
		$message = "From: Bob <bob@example.com>\r\nTo: owner@example.com\r\nSubject: Plans\r\nDate: " . date('r') . "\r\n"
			. "Message-ID: <plans@example.com>\r\nMIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
			. "--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\n" . self::SECRET . "\r\n"
			. "--b1\r\nContent-Type: text/plain; name=\"plan.txt\"\r\nContent-Disposition: attachment; filename=\"plan.txt\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n" . base64_encode(self::ATTACHMENT) . "\r\n--b1--\r\n";
		if ($sign) {
			$bob = SmimeTestCertificates::for('bob@example.com');
			$message = Smime::sign($message, $bob['cert'], $bob['pkey']);
		}
		if ($recipients) {
			$message = Smime::encrypt($message, array_map(fn($address) => SmimeTestCertificates::for($address)['cert'], $recipients));
		}
		return $message;
	}

	/**
	 * Serve the source of the message, once per connection
	 */
	private function serveSource(string $source, int $times = 1): void
	{
		$fetch = fn() => array_merge(
			$this->select('INBOX', 1),
			$this->command('UID FETCH 5 (BODYSTRUCTURE)', "* 1 FETCH (UID 5 BODYSTRUCTURE (\"APPLICATION\" \"PKCS7-MIME\" (\"SMIME-TYPE\" \"enveloped-data\") NIL NIL \"BASE64\" 3000))\r\n"),
			$this->command('UID FETCH 5 BODY.PEEK[]', "* 1 FETCH (UID 5 BODY[] {" . strlen($source) . "}\r\n" . $source . ")\r\n"),
		);
		$this->serve(function () use ($fetch, $times) {
			$transcript = $fetch();
			for ($i = 1; $i < $times; $i++) {
				$transcript = array_merge($transcript, $this->command('LOGOUT', "* BYE Logging out\r\n"), [['accept']],
					[['S', "* OK IMAP test server ready\r\n"], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1] Logged in\r\n"]]);
				$this->tag = 1;
				$transcript = array_merge($transcript, $fetch());
			}
			return $transcript;
		});
	}

	private function open(array $params = []): array
	{
		return (new SmimeCertificateController())->openEmail(array_merge(['emailId' => $this->emailId, 'fetchAllBodyValues' => true], $params))->getArrayCopy();
	}

	/**
	 * The text of the message is in the result, and nowhere in the database
	 */
	public function testDecryptAndVerify(): void
	{
		$this->serveSource(self::message());
		$blobs = go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('core_blob')->single();

		$this->actAs('reader');
		$result = $this->open(['password' => SmimeTestCertificates::PASSWORD]);
		$this->assertReplayComplete();

		$this->assertNull($result['error'], var_export($result['error'], true));
		$this->assertTrue($result['isEncrypted']);
		$this->assertTrue($result['signature']['isValid'], (string) $result['signature']['error']);
		$this->assertTrue($result['signature']['signerIsSender']);
		$this->assertSame(['bob@example.com'], $result['signature']['emailAddresses']);
		$this->assertSame('GroupOffice test authority', $result['signature']['issuer']);

		$email = $result['email'];
		$this->assertSame('Plans', $email['subject']);
		$textPartId = $email['textBody'][0]['partId'];
		$this->assertStringContainsString(self::SECRET, $email['bodyValues'][$textPartId]['value']);
		$this->assertSame('plan.txt', $email['attachments'][0]['name']);
		$this->assertSame(SmimeReader::partBlobId($this->emailId, $email['attachments'][0]['partId']), $email['attachments'][0]['blobId']);

		// the password is kept for the session, and Bob's certificate for writing to Bob
		$this->assertSame(SmimeTestCertificates::PASSWORD, Passwords::get((int) $this->account->id));
		$this->assertSame(['bob@example.com'], array_keys(SmimePublicCertificate::findCertificates(['bob@example.com'])));

		// nothing decrypted is stored
		$this->assertSame($blobs, go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('core_blob')->single());
		foreach (['email_email', 'core_change', 'core_search'] as $table) {
			$rows = go()->getDbConnection()->select('*')->from($table)->all();
			$this->assertStringNotContainsString(self::SECRET, json_encode($rows), $table);
		}
	}

	public function testPasswords(): void
	{
		$this->serveSource(self::message(), 3);
		$this->actAs('user');

		$result = $this->open();
		$this->assertSame(SmimeReader::PASSWORD_REQUIRED, $result['error']['type']);
		$this->assertNull($result['email']);

		// the same error as the old module, without the password
		$result = $this->open(['password' => 'Guess-1234']);
		$this->assertSame(SmimeReader::WRONG_PASSWORD, $result['error']['type']);
		$this->assertSame('The password of the certificate is wrong', $result['error']['description']);
		$this->assertNull(Passwords::get((int) $this->account->id));

		// the one in the session
		(new SmimeCertificateController())->unlock(['emailAccountId' => $this->account->id, 'password' => SmimeTestCertificates::PASSWORD]);
		$this->assertNull($this->open()['error']);
		$this->assertReplayComplete();
	}

	public function testNotEncryptedForTheAccount(): void
	{
		$this->serveSource(self::message(['carol@example.com']));
		$this->actAs('user');
		$result = $this->open(['password' => SmimeTestCertificates::PASSWORD]);
		$this->assertReplayComplete();
		$this->assertSame(SmimeReader::NOT_FOR_CERTIFICATE, $result['error']['type']);
		$this->assertNull(Passwords::get((int) $this->account->id), 'A password that decrypted nothing is not kept');
	}

	/**
	 * A signed message needs no password. A signer that isn't trusted is not valid and its certificate isn't kept.
	 */
	public function testSignedOnly(): void
	{
		$this->serveSource(self::message([]), 2);
		$this->actAs('user');
		$result = $this->open();
		$this->assertNull($result['error']);
		$this->assertFalse($result['isEncrypted']);
		$this->assertTrue($result['signature']['isValid']);

		$mallory = SmimeTestCertificates::for('bob@example.com', true);
		$this->stopServer();
		$source = Smime::sign("From: bob@example.com\r\nSubject: Plans\r\n\r\nPay Mallory\r\n", $mallory['cert'], $mallory['pkey']);
		SmimePublicCertificate::delete(['user_id' => self::$users['user']->id]);
		$this->serveSource($source);
		$result = $this->open();
		$this->assertReplayComplete();
		$this->assertFalse($result['signature']['isValid']);
		$this->assertTrue($result['signature']['isIntact']);
		$this->assertSame("Its owner made the certificate themselves, so no authority vouches for who they are.", $result['signature']['error']);
		// to keep it anyway
		$this->assertSame('bob@example.com', $result['signature']['senderEmail']);
		$this->assertFalse($result['signature']['isRevoked']);
		$this->assertSame(trim($mallory['cert']), trim($result['signature']['certificate']));
		$this->assertSame([], SmimePublicCertificate::findCertificates(['bob@example.com']));
	}

	/**
	 * The authority revoked the signer's certificate: the signature isn't valid and the certificate isn't kept. The
	 * answer of the authority is in the cache, see RevocationTest for asking it.
	 */
	public function testRevokedSigner(): void
	{
		$bob = SmimeTestCertificates::withAuthorityInfoAccess('bob@example.com', 'http://ocsp.example.com/', 'http://ca.example.com/ca.crt');
		$key = 'smime-revocation-' . sha1($bob['cert']);
		go()->getCache()->set($key, ['revoked' => true]);
		try {
			$this->serveSource(Smime::sign("From: bob@example.com\r\nSubject: Plans\r\n\r\nPay Mallory\r\n", $bob['cert'], $bob['pkey']));
			$this->actAs('user');
			$result = $this->open();
			$this->assertReplayComplete();
			$this->assertFalse($result['signature']['isValid']);
			$this->assertTrue($result['signature']['isIntact']);
			$this->assertSame("The authority that issued the certificate revoked it, so it may have been stolen or misused.", $result['signature']['error']);
			$this->assertSame([], SmimePublicCertificate::findCertificates(['bob@example.com']));
		} finally {
			go()->getCache()->delete($key);
		}
	}

	/**
	 * A message in a blob, like a linked e-mail or an .eml file: the signature is verified, and a blob of someone else
	 * isn't found
	 */
	public function testOpenBlobSigned(): void
	{
		$this->actAs('user');
		$open = fn(string $source) => (new SmimeCertificateController())->openBlob(['blobId' => $this->upload($source, 'message.eml')])->getArrayCopy();

		$result = $open(self::message([]));
		$this->assertNull($result['error']);
		$this->assertFalse($result['isEncrypted']);
		$this->assertNull($result['email'], "Email/parse reads it");
		$this->assertTrue($result['signature']['isValid']);
		$this->assertSame('bob@example.com', $result['signature']['senderEmail']);
		$this->assertCount(1, SmimePublicCertificate::findCertificates(['bob@example.com']), "Kept like from the mailbox");

		$mallory = SmimeTestCertificates::for('bob@example.com', true);
		$result = $open(Smime::sign("From: bob@example.com\r\nSubject: Plans\r\n\r\nPay Mallory\r\n", $mallory['cert'], $mallory['pkey']));
		$this->assertFalse($result['signature']['isValid']);
		$this->assertTrue($result['signature']['isIntact']);

		$result = $open("From: bob@example.com\r\nSubject: Plain\r\n\r\nHello\r\n");
		$this->assertSame(SmimeReader::INVALID, $result['error']['type']);

		$this->actAs('admin');
		// other content than the uploads of the user: blob IDs are hashes of the content
		$blob = Blob::fromString("X-Unique: " . uniqid() . "\r\n" . self::message([]));
		$blob->name = 'message.eml';
		$blob->type = 'message/rfc822';
		$this->assertTrue($blob->save(), $blob->getValidationErrorsAsString());
		$this->actAs('stranger');
		try {
			(new SmimeCertificateController())->openBlob(['blobId' => $blob->id]);
			$this->fail("A blob of someone else");
		} catch (InvalidArguments) {
			$this->addToAssertionCount(1);
		}
	}

	/**
	 * An encrypted message in a blob is decrypted with the certificate of an account that it was encrypted for and that
	 * the user may read. Its attachments are decrypted again when they're downloaded.
	 */
	public function testOpenBlobEncrypted(): void
	{
		$source = self::message();
		$this->actAs('user');
		$blobId = $this->upload($source, 'message.eml');
		$controller = new SmimeCertificateController();
		$blobs = go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('core_blob')->single();

		$result = $controller->openBlob(['blobId' => $blobId])->getArrayCopy();
		$this->assertSame(SmimeReader::PASSWORD_REQUIRED, $result['error']['type']);
		$this->assertSame((string) $this->account->id, $result['error']['emailAccountId']);
		$this->assertNull($result['email']);

		$result = $controller->openBlob(['blobId' => $blobId, 'emailAccountId' => $this->account->id, 'password' => 'wrong'])->getArrayCopy();
		$this->assertSame(SmimeReader::WRONG_PASSWORD, $result['error']['type']);

		$result = $controller->openBlob(['blobId' => $blobId, 'emailAccountId' => $this->account->id, 'password' => SmimeTestCertificates::PASSWORD, 'fetchAllBodyValues' => true])->getArrayCopy();
		$this->assertNull($result['error']);
		$this->assertTrue($result['isEncrypted']);
		$this->assertTrue($result['signature']['isValid']);
		$this->assertStringContainsString(self::SECRET, json_encode($result['email']));
		$attachment = $result['email']['attachments'][0];
		$this->assertStringStartsWith('community-smime-blobPart-' . $blobId . '-', $attachment['blobId']);

		// with the password in the session now
		$this->assertNull($controller->openBlob(['blobId' => $blobId])['error']);
		ob_start();
		try {
			$partId = substr($attachment['blobId'], strlen('community-smime-blobPart-' . $blobId . '-'));
			Module::get()->downloadBlobPart($blobId, $partId);
		} finally {
			$downloaded = ob_get_clean();
		}
		$this->assertSame(self::ATTACHMENT, $downloaded);
		// nothing decrypted is stored
		$this->assertSame($blobs, go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('core_blob')->single());
		foreach (['core_change', 'core_search'] as $table) {
			$rows = go()->getDbConnection()->select('*')->from($table)->all();
			$this->assertStringNotContainsString(self::SECRET, json_encode($rows), $table);
		}

		// someone without access to the account, with the same file
		$this->actAs('stranger');
		$strangerBlobId = $this->upload($source, 'message.eml');
		$result = $controller->openBlob(['blobId' => $strangerBlobId, 'emailAccountId' => $this->account->id, 'password' => SmimeTestCertificates::PASSWORD])->getArrayCopy();
		$this->assertSame(SmimeReader::NOT_FOR_CERTIFICATE, $result['error']['type']);
		$this->assertNull($result['email']);
		ob_start();
		Module::get()->downloadBlobPart($strangerBlobId, $partId);
		$this->assertSame("Not found", ob_get_clean());
	}

	/**
	 * Why a signature can't be trusted is told in words, not with the error of OpenSSL
	 */
	public function testCertificateOfAnotherAuthority(): void
	{
		$caKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$ca = openssl_csr_sign(openssl_csr_new(['commonName' => 'Unknown authority'], $caKey, ['digest_alg' => 'sha256']), null, $caKey, 30, ['digest_alg' => 'sha256']);
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'Bob', 'emailAddress' => 'bob@example.com'], $key, ['digest_alg' => 'sha256']), $ca, $caKey, 30, ['digest_alg' => 'sha256']);
		openssl_x509_export($cert, $certPem);
		openssl_pkey_export($key, $keyPem);

		$this->serveSource(Smime::sign("From: bob@example.com\r\nSubject: Plans\r\n\r\nHello\r\n", $certPem, $keyPem));
		$this->actAs('user');
		$result = $this->open();
		$this->assertReplayComplete();
		$this->assertFalse($result['signature']['isValid']);
		$this->assertSame("The certificate was issued by Unknown authority, which isn't a trusted authority on this server.", $result['signature']['error']);
	}

	/**
	 * A part is decrypted again when it's saved, with the password in the session
	 */
	public function testSaveAPart(): void
	{
		$this->serveSource(self::message(), 2);
		$this->actAs('reader');
		$this->assertNull(Blob::findById(SmimeReader::partBlobId($this->emailId, '2')), 'Locked');

		Passwords::set((int) $this->account->id, SmimeTestCertificates::PASSWORD);
		$blob = Blob::findById(SmimeReader::partBlobId($this->emailId, '2'));
		$this->assertReplayComplete();
		$this->assertInstanceOf(Blob::class, $blob);
		$this->assertSame(self::ATTACHMENT, $blob->getFile()->getContents());
		$this->assertSame('plan.txt', $blob->name);
		Blob::delete(['id' => $blob->id]);
	}

	/**
	 * Who may not read the account can't open its messages, nor their parts; nothing connects
	 */
	public function testStranger(): void
	{
		$this->actAs('stranger');
		$this->assertNull(Blob::findById(SmimeReader::partBlobId($this->emailId, '2')));
		$this->expectException(InvalidArguments::class);
		$this->open(['password' => SmimeTestCertificates::PASSWORD]);
	}
}
