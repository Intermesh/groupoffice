<?php

namespace go\core\mail;

use PHPUnit\Framework\TestCase;

class MimeDecodeTest extends TestCase
{
	public function testAttachments(): void
	{
		$message = (new MimeDecode("From: Jan <jan@example.com>\r\nTo: piet@example.com\r\nSubject: Test\r\nMIME-Version: 1.0\r\n"
			. "Content-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nHello\r\n"
			. "--b1\r\nContent-Type: application/pdf; name=\"a.pdf\"\r\nContent-Disposition: attachment; filename=\"a.pdf\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n" . base64_encode('content') . "\r\n--b1--\r\n"))->decode();

		$this->assertStringContainsString('Hello', $message->getBody());
		$attachments = array_values($message->getAttachments());
		$this->assertCount(1, $attachments);
		$this->assertSame('a.pdf', $attachments[0]->getFilename());
		$this->assertSame('content', $attachments[0]->getString());
	}
}
