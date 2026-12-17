<?php

namespace go\core\mail;

use PHPUnit\Framework\TestCase;

class MimeDecodeTest extends TestCase
{
	/**
	 * A message with an attachment becomes a Message with that attachment
	 */
	public function testDecodeWithAttachment(): void
	{
		$mime = "From: Alice <alice@example.com>\r\n" .
			"To: bob@example.com\r\n" .
			"Subject: Plan\r\n" .
			"MIME-Version: 1.0\r\n" .
			"Content-Type: multipart/mixed; boundary=\"b1\"\r\n" .
			"\r\n" .
			"--b1\r\n" .
			"Content-Type: text/plain; charset=utf-8\r\n" .
			"\r\n" .
			"Hello Bob\r\n" .
			"--b1\r\n" .
			"Content-Type: application/pdf; name=\"plan.pdf\"\r\n" .
			"Content-Disposition: attachment; filename=\"plan.pdf\"\r\n" .
			"Content-Transfer-Encoding: base64\r\n" .
			"\r\n" .
			base64_encode("%PDF-1.4 plan") . "\r\n" .
			"--b1--\r\n";

		$message = (new MimeDecode($mime))->decode();

		$this->assertSame('Plan', $message->getSubject());
		$this->assertCount(1, $message->getAttachments());
		$attachment = $message->getAttachments()[0];
		$this->assertSame('plan.pdf', $attachment->getFilename());
		$this->assertSame('%PDF-1.4 plan', $attachment->getString());
	}
}
