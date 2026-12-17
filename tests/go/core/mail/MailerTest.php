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
