<?php

namespace go\core\mail;

use go\core\imap\SourceMessage;
use PHPUnit\Framework\TestCase;

class SmimeTest extends TestCase
{
	private const MESSAGE = "From: Alice <alice@example.com>\r\n"
		. "To: bob@example.com\r\n"
		. "Subject: =?UTF-8?Q?Gr=C3=BC=C3=9Fe?=\r\n"
		. "Message-ID: <smime-test@example.com>\r\n"
		. "MIME-Version: 1.0\r\n"
		. "Content-Type: text/plain;\r\n"
		. " charset=utf-8\r\n"
		. "Content-Transfer-Encoding: 8bit\r\n"
		. "\r\n"
		. "Hello Bob,\r\n"
		. "Grüße\r\n";

	private static string $authorityFile;

	public static function setUpBeforeClass(): void
	{
		self::$authorityFile = SmimeTestCertificates::authorityFile();
	}

	public static function tearDownAfterClass(): void
	{
		unlink(self::$authorityFile);
	}

	public function testReadPkcs12(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com');
		$read = Smime::readPkcs12($alice['p12'], SmimeTestCertificates::PASSWORD);
		$this->assertSame(['alice@example.com'], Smime::certificateEmailAddresses($read['cert']));
		$this->assertNotEmpty($read['pkey']);

		try {
			Smime::readPkcs12($alice['p12'], 'Guess-1234');
			$this->fail('A wrong password was accepted');
		} catch (SmimeException $e) {
			$this->assertSame(SmimeException::WRONG_PASSWORD, $e->getCode());
			$this->assertStringNotContainsString('Guess-1234', $e->getMessage(), 'The message has no password');
		}

		$this->expectExceptionCode(SmimeException::INVALID_DATA);
		Smime::readPkcs12('not a certificate', 'x');
	}

	public function testSignedMessageKeepsItsHeadersAndVerifies(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com');
		$signed = Smime::sign(self::MESSAGE, $alice['cert'], $alice['pkey'], '', [SmimeTestCertificates::authority()]);

		[$outer] = Smime::splitMessage($signed);
		$this->assertSame("From: Alice <alice@example.com>\r\nTo: bob@example.com\r\nSubject: =?UTF-8?Q?Gr=C3=BC=C3=9Fe?=\r\nMessage-ID: <smime-test@example.com>\r\n", $outer);
		$this->assertStringContainsString("Content-Type: multipart/signed;", $signed);
		$this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $signed, 'Line breaks are CRLF');

		$message = new SourceMessage($signed);
		$this->assertSame('Grüße', $message->subject);

		$signature = Smime::verify($signed, [self::$authorityFile]);
		$this->assertTrue($signature->valid, $signature->error);
		$this->assertTrue($signature->intact);
		$this->assertSame(['alice@example.com'], $signature->getEmailAddresses());
		$this->assertStringContainsString("Grüße", $signature->content);
		$this->assertStringStartsWith("Content-Type: text/plain;\r\n charset=utf-8\r\n", $signature->content);
	}

	public function testSignatureOfAnUntrustedAuthority(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com', true);
		$signed = Smime::sign(self::MESSAGE, $alice['cert'], $alice['pkey']);

		// the system authorities don't know the test authority
		$signature = Smime::verify($signed);
		$this->assertFalse($signature->valid);
		$this->assertTrue($signature->intact, 'The content is unchanged, the certificate is just not trusted');
		$this->assertNotSame('', $signature->error);
		$this->assertSame(['alice@example.com'], $signature->getEmailAddresses());
	}

	public function testChangedContentIsNotIntact(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com');
		$signed = Smime::sign(self::MESSAGE, $alice['cert'], $alice['pkey']);
		$changed = str_replace("Hello Bob,", "Hello Eve,", $signed);
		$this->assertNotSame($signed, $changed);

		$signature = Smime::verify($changed, [self::$authorityFile]);
		$this->assertFalse($signature->valid);
		$this->assertFalse($signature->intact);
	}

	public function testUnsignedMessageCantBeVerified(): void
	{
		$this->expectExceptionCode(SmimeException::INVALID_DATA);
		Smime::verify(self::MESSAGE);
	}

	public function testEncryptAndDecrypt(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com');
		$bob = SmimeTestCertificates::for('bob@example.com');

		$encrypted = Smime::encrypt(self::MESSAGE, [$bob['cert'], $alice['cert']]);
		$this->assertStringNotContainsString('Hello Bob', $encrypted);
		$this->assertStringContainsString("Subject: =?UTF-8?Q?Gr=C3=BC=C3=9Fe?=\r\n", $encrypted);
		$this->assertMatchesRegularExpression('/^Content-Type: application\/pkcs7-mime; smime-type=enveloped-data/m', $encrypted);
		$this->assertTrue(Smime::isEncrypted('application/pkcs7-mime', ['smime-type' => 'enveloped-data']));

		// both the recipient and the sender can read it
		foreach ([$bob, $alice] as $reader) {
			$decrypted = Smime::decrypt($encrypted, $reader['cert'], $reader['pkey']);
			$message = new SourceMessage($decrypted);
			$this->assertSame('Grüße', $message->subject);
			$this->assertStringContainsString("Hello Bob,\r\nGrüße", $decrypted);
		}

		$carol = SmimeTestCertificates::for('carol@example.com');
		$this->expectExceptionCode(SmimeException::NOT_FOR_CERTIFICATE);
		Smime::decrypt($encrypted, $carol['cert'], $carol['pkey']);
	}

	public function testSignedAndEncrypted(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com');
		$bob = SmimeTestCertificates::for('bob@example.com');
		$read = Smime::readPkcs12($alice['p12'], SmimeTestCertificates::PASSWORD);

		$sent = Smime::encrypt(Smime::sign(self::MESSAGE, $read['cert'], $read['pkey']), [$bob['cert']]);
		$decrypted = Smime::decrypt($sent, $bob['cert'], $bob['pkey']);
		$this->assertStringContainsString('Content-Type: multipart/signed;', $decrypted);
		$signature = Smime::verify($decrypted, [self::$authorityFile]);
		$this->assertTrue($signature->valid, $signature->error);
	}

	public function testOpaqueSignedMessage(): void
	{
		// signed-data in application/pkcs7-mime, as Outlook can send it
		$alice = SmimeTestCertificates::for('alice@example.com');
		[$outer, $entity] = Smime::splitMessage(self::MESSAGE);
		$in = tempnam(sys_get_temp_dir(), 'in');
		$out = tempnam(sys_get_temp_dir(), 'out');
		file_put_contents($in, $entity);
		$this->assertTrue(openssl_pkcs7_sign($in, $out, $alice['cert'], $alice['pkey'], [], 0));
		$opaque = $outer . file_get_contents($out);
		unlink($in);
		unlink($out);

		$this->assertTrue(Smime::isSigned('application/x-pkcs7-mime', ['smime-type' => 'signed-data']));
		$signature = Smime::verify($opaque, [self::$authorityFile]);
		$this->assertTrue($signature->valid, $signature->error);
		$this->assertStringContainsString("Hello Bob,", $signature->content);
	}

	public function testMessageWithoutContentHeaders(): void
	{
		[$outer, $entity] = Smime::splitMessage("Subject: plain\nFrom: a@example.com\n\nText\n");
		$this->assertSame("Subject: plain\r\nFrom: a@example.com\r\n", $outer);
		$this->assertSame("Content-Type: text/plain; charset=us-ascii\r\n\r\nText\r\n", $entity);
	}

	/**
	 * PHPMailer signs and encrypts through Smime as well
	 */
	public function testPhpMailerSignsAndEncrypts(): void
	{
		$alice = SmimeTestCertificates::for('alice@example.com');
		$bob = SmimeTestCertificates::for('bob@example.com');

		$mail = new PHPMailer();
		$mail->setFrom('alice@example.com');
		$mail->addAddress('bob@example.com');
		$mail->Subject = 'Signed';
		$mail->Body = 'Signed and encrypted';
		$mail->smimeSign($alice['cert'], $alice['pkey'], '');
		$mail->smimeEncrypt([$bob['cert']]);
		$mail->Mailer = 'sendmail';
		// sendmail makes preSend() change the line ending of all PHPMailers to "\n"; GroupOffice always sends with SMTP
		$lineEnding = new \ReflectionProperty(\PHPMailer\PHPMailer\PHPMailer::class, 'LE');
		$old = $lineEnding->getValue();
		try {
			$mail->preSend();
			$source = $this->postSendSource($mail);
		} finally {
			$lineEnding->setValue(null, $old);
		}

		$this->assertMatchesRegularExpression('/^Content-Type: application\/pkcs7-mime;/m', $source);
		$decrypted = Smime::decrypt($source, $bob['cert'], $bob['pkey']);
		$this->assertTrue(Smime::verify($decrypted, [self::$authorityFile])->valid);
	}

	/**
	 * The message as PHPMailer would send it, without sending it
	 */
	private function postSendSource(PHPMailer $mail): string
	{
		$sign = new \ReflectionMethod($mail, 'doSmimeSign');
		$encrypt = new \ReflectionMethod($mail, 'doSmimeEncrypt');
		$sign->invoke($mail);
		$encrypt->invoke($mail);
		return $mail->getSentMIMEMessage();
	}

	public function testRecipientSerials(): void
	{
		$owner = SmimeTestCertificates::for('owner@example.com')['cert'];
		$bob = SmimeTestCertificates::for('bob@example.com')['cert'];
		$encrypted = Smime::encrypt("From: bob@example.com\r\nSubject: Plans\r\n\r\nSecret\r\n", [$owner, $bob]);
		$expected = [strtolower((string) openssl_x509_parse($owner)['serialNumber']), strtolower((string) openssl_x509_parse($bob)['serialNumber'])];
		$serials = Smime::recipientSerials($encrypted);
		sort($serials);
		sort($expected);
		$this->assertSame($expected, $serials);
		$this->assertSame([], Smime::recipientSerials("Subject: plain\r\n\r\nHello\r\n"));
	}
}
