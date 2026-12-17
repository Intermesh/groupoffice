<?php

namespace go\core\mail;

use PHPUnit\Framework\TestCase;

class MailerTest extends TestCase
{
	protected function tearDown(): void
	{
		Mailer::$sendingDisabled = null;
	}

	/**
	 * The MCP server disables sending, so an AI assistant can't send e-mail, also not through modules that send mail when
	 * something is saved
	 */
	public function testSendingCanBeDisabled(): void
	{
		Mailer::$sendingDisabled = 'No e-mail now';
		$message = go()->getMailer()->compose()
			->setFrom('from@example.com')
			->setTo('to@example.com')
			->setSubject('Test')
			->setBody('Test');

		try {
			$message->send();
			$this->fail('The message was sent');
		} catch (\Exception $e) {
			$this->assertSame('No e-mail now', $e->getMessage());
		}

		try {
			go()->getMailer()->sendMime("Subject: Test\r\n\r\nTest");
			$this->fail('The MIME message was sent');
		} catch (\Exception $e) {
			$this->assertSame('No e-mail now', $e->getMessage());
		}

		// Rendering a message, like an e-mail draft, still works
		$this->assertStringContainsString('Subject: Test', $message->toString());
	}

	/**
	 * A long non-ASCII name is encoded over several lines, which PHPMailer refused in the Disposition-Notification-To
	 * header with "Invalid header name or value" #38444
	 */
	public function testReadReceiptWithLongNonAsciiName(): void
	{
		$message = go()->getMailer()->compose()
			->setFrom('from@example.com', 'Лиляна Василева Браткова')
			->setTo('to@example.com')
			->setReadReceiptTo(new Address('from@example.com', 'Лиляна Василева Браткова'))
			->setSubject('Test')
			->setBody('Test');

		$this->assertMatchesRegularExpression('/^Disposition-Notification-To: <?from@example\.com>?\r?$/m', $message->toString());
	}

	/**
	 * A raw message with a Bcc header is sent to the Bcc recipients, but without the header: the other recipients
	 * mustn't see them. ActiveSync devices send messages like this.
	 */
	public function testSendMimeRemovesBccHeader(): void
	{
		$mailer = new class extends PHPMailer {
			public string $sentHeader = '';

			public function postSend(): bool
			{
				$this->sentHeader = $this->MIMEHeader;
				return true;
			}
		};

		$mailer->sendMime("From: from@example.com\r\nTo: to@example.com\r\nbcc: hidden@example.com,\r\n\tsecond@example.com\r\n" .
			"Subject: Hi\r\n\r\nHello\r\n");

		$this->assertStringNotContainsStringIgnoringCase('bcc', $mailer->sentHeader);
		$this->assertStringNotContainsString('hidden@example.com', $mailer->sentHeader);
		$this->assertStringNotContainsString('second@example.com', $mailer->sentHeader);
		$this->assertStringContainsString("Subject: Hi", $mailer->sentHeader);
		$this->assertSame(['hidden@example.com', 'second@example.com'], array_column($mailer->getBccAddresses(), 0));
	}

	/**
	 * The config option "debugEmail" sends every message to one address. A message that is only stored, like a draft,
	 * keeps its recipients.
	 */
	public function testDebugEmailOnlyChangesWhatIsSent(): void
	{
		$config = go()->getConfig();
		go()->setConfig(array_merge($config, ['debugEmail' => 'debug@example.com']));
		try {
			$message = go()->getMailer()->compose()
				->setFrom('from@example.com')
				->setTo('to@example.com')
				->setBcc('hidden@example.com')
				->setSubject('Test')
				->setBody('Test');

			$mime = $message->toString();
			$this->assertStringContainsString("To: to@example.com", $mime);
			$this->assertStringContainsString("Bcc: hidden@example.com", $mime);
			$this->assertStringNotContainsString('debug@example.com', $mime);
		} finally {
			go()->setConfig($config);
		}

		$mailer = new class extends PHPMailer {
			public function postSend(): bool
			{
				return true;
			}
		};
		$mailer->sendMime("From: from@example.com\r\nTo: to@example.com\r\nCc: cc@example.com\r\nBcc: hidden@example.com\r\n" .
			"Subject: Hi\r\n\r\nHello\r\n", 'debug@example.com');
		$this->assertSame(['debug@example.com'], array_column($mailer->getToAddresses(), 0));
		$this->assertSame([], $mailer->getCcAddresses());
		$this->assertSame([], $mailer->getBccAddresses());
	}

	/**
	 * The e-mail account of the community/email module sends with its own SMTP settings, or with the IMAP login when
	 * forceSmtpLogin is set
	 */
	public function testSendingAccountSettings(): void
	{
		$account = new class implements SendingAccount {
			public bool $force = false;
			public function getSendingAccountId(): int { return -1; }
			public function getSmtpHost(): ?string { return 'smtp.example.com'; }
			public function getSmtpPort(): int { return 587; }
			public function getSmtpEncryption(): ?string { return 'tls'; }
			public function getSmtpAllowSelfSigned(): bool { return true; }
			public function getSmtpUsername(): ?string { return 'smtp-user'; }
			public function decryptSmtpPassword(): string { return 'smtp-secret'; }
			public function getForceSmtpLogin(): bool { return $this->force; }
			public function getUsername(): ?string { return 'imap-user'; }
			public function decryptPassword(): string { return 'imap-secret'; }
		};

		$transport = function () use ($account): \PHPMailer\PHPMailer\PHPMailer {
			$mailer = (new Mailer())->setEmailAccount($account);
			(new \ReflectionMethod($mailer, 'initTransport'))->invoke($mailer);
			return (new \ReflectionProperty($mailer, 'mail'))->getValue($mailer);
		};

		$mail = $transport();
		$this->assertSame('smtp.example.com', $mail->Host);
		$this->assertSame(587, $mail->Port);
		$this->assertSame('tls', $mail->SMTPSecure);
		$this->assertSame('smtp-user', $mail->Username);
		$this->assertSame('smtp-secret', $mail->Password);
		$this->assertFalse($mail->SMTPOptions['ssl']['verify_peer']);

		$account->force = true;
		$mail = $transport();
		$this->assertSame('imap-user', $mail->Username);
		$this->assertSame('imap-secret', $mail->Password);
	}

	public static function headers(): array
	{
		return [
			'last field' => ["To: a@example.com\r\nBcc: b@example.com", "To: a@example.com\r\n"],
			'first field' => ["Bcc: b@example.com\r\nTo: a@example.com", "To: a@example.com"],
			'folded' => ["Bcc: b@example.com,\r\n c@example.com\r\nTo: a@example.com", "To: a@example.com"],
			'other field with Bcc in its name' => ["X-Bcc-Count: 1\r\nTo: a@example.com", "X-Bcc-Count: 1\r\nTo: a@example.com"],
			'none' => ["To: a@example.com", "To: a@example.com"],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('headers')]
	public function testRemoveHeader(string $header, string $expected): void
	{
		$this->assertSame($expected, PHPMailer::removeHeader($header, 'Bcc'));
	}
}
