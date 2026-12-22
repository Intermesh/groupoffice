<?php

namespace go\modules\community\email\sync;

use go\core\imap\SourceMessage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see EmailIndex::hasAttachment()}: the attachment icon of the list. The parts of S/MIME have a file name but aren't
 * attachments.
 */
class HasAttachmentTest extends TestCase
{
	private static function message(string ...$parts): SourceMessage
	{
		$source = "From: alice@example.com\r\nSubject: Test\r\nMIME-Version: 1.0\r\n" .
			"Content-Type: multipart/mixed; boundary=\"b\"\r\n\r\n";
		foreach (array_merge(["Content-Type: text/plain\r\n\r\nHello"], $parts) as $part) {
			$source .= "--b\r\n" . $part . "\r\n";
		}
		return new SourceMessage($source . "--b--\r\n");
	}

	public static function messages(): array
	{
		$pdf = "Content-Type: application/pdf; name=\"order.pdf\"\r\nContent-Disposition: attachment; filename=\"order.pdf\"\r\n\r\nJVBERi0xLjQK";
		$signature = "Content-Type: application/pkcs7-signature; name=\"smime.p7s\"\r\nContent-Disposition: attachment; filename=\"smime.p7s\"\r\n\r\nMIIB";
		$oldSignature = "Content-Type: application/x-pkcs7-signature; name=\"smime.p7s\"\r\n\r\nMIIB";
		return [
			'text only' => [self::message(), false],
			'a file' => [self::message($pdf), true],
			'a signature only' => [self::message($signature), false],
			'a signature of an old program' => [self::message($oldSignature), false],
			'a signed message with a file' => [self::message($pdf, $signature), true],
			'encrypted' => [new SourceMessage("From: alice@example.com\r\nMIME-Version: 1.0\r\n" .
				"Content-Type: application/pkcs7-mime; smime-type=enveloped-data; name=\"smime.p7m\"\r\n" .
				"Content-Disposition: attachment; filename=\"smime.p7m\"\r\nContent-Transfer-Encoding: base64\r\n\r\nMIIB\r\n"), false],
		];
	}

	#[DataProvider('messages')]
	public function testHasAttachment(SourceMessage $message, bool $expected): void
	{
		$this->assertSame($expected, EmailIndex::hasAttachment($message));
	}
}
