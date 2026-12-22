<?php

namespace go\modules\community\email\write;

use go\core\imap\BodyParts;
use go\core\imap\SourceMessage;
use go\core\jmap\exception\InvalidArguments;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Deleting the attachments of a message: they're replaced by a note, the rest of the source stays
 */
class AttachmentRemoverTest extends TestCase
{
	private const HEADERS = "From: Sender <sender@example.com>\r\nTo: john@example.com\r\nSubject: Report\r\n"
		. "Message-ID: <report-1@example.com>\r\nIn-Reply-To: <request-1@example.com>\r\nDate: Mon, 21 Dec 2026 10:00:00 +0100\r\n"
		. "MIME-Version: 1.0\r\n";

	private static function pdf(string $name = 'report.pdf'): string
	{
		return "Content-Type: application/pdf; name=\"" . $name . "\"\r\nContent-Transfer-Encoding: base64\r\n"
			. "Content-Disposition: attachment; filename=\"" . $name . "\"\r\n\r\n" . base64_encode('%PDF-1.4 ' . $name) . "\r\n";
	}

	private static function html(): string
	{
		return "Content-Type: text/html; charset=UTF-8\r\n\r\n<p>See the <img src=\"cid:logo@example.com\"> report</p>\r\n";
	}

	private static function logo(): string
	{
		return "Content-Type: image/png\r\nContent-ID: <logo@example.com>\r\nContent-Transfer-Encoding: base64\r\n\r\n"
			. base64_encode('PNG') . "\r\n";
	}

	/**
	 * Messages with their attachments: the source, the number of attachments and the text that must stay
	 *
	 * @return array<string, array{string, int, string[]}>
	 */
	public static function messages(): array
	{
		$mixed = self::HEADERS . "Content-Type: multipart/mixed; boundary=\"outer\"\r\n\r\nThis is a multipart message.\r\n"
			. "--outer\r\nContent-Type: multipart/alternative; boundary=inner\r\n\r\n"
			. "--inner\r\nContent-Type: text/plain\r\n\r\nSee the report\r\n"
			. "--inner\r\n" . self::html()
			. "--inner--\r\n"
			. "--outer\r\n" . self::pdf()
			. "--outer\r\n" . self::pdf('figures.pdf')
			. "--outer--\r\nEpilogue\r\n";

		$related = self::HEADERS . "Content-Type: multipart/mixed; boundary=\"outer\"\r\n\r\n"
			. "--outer\r\nContent-Type: multipart/related; boundary=\"rel\"\r\n\r\n"
			. "--rel\r\n" . self::html()
			. "--rel\r\n" . self::logo()
			. "--rel--\r\n"
			. "--outer\r\n" . self::pdf()
			. "--outer--\r\n";

		$forwarded = self::HEADERS . "Content-Type: multipart/mixed; boundary=\"outer\"\r\n\r\n"
			. "--outer\r\nContent-Type: text/plain\r\n\r\nForwarded\r\n"
			. "--outer\r\nContent-Type: message/rfc822\r\n\r\n"
			. "Subject: Inner\r\nContent-Type: multipart/mixed; boundary=\"outer\"\r\n\r\n--x\r\n\r\nnot a part of the outer message\r\n"
			. "--outer--\r\n";

		$onlyAttachment = self::HEADERS . self::pdf();

		$lf = str_replace("\r\n", "\n", $mixed);

		return [
			'mixed with alternative' => [$mixed, 2, ['This is a multipart message.', 'See the report', '--inner--', 'Epilogue']],
			'image in the text stays' => [$related, 1, ['cid:logo@example.com', 'Content-ID: <logo@example.com>']],
			'only an attachment' => [$onlyAttachment, 1, []],
			'line feeds only' => [$lf, 2, ["Epilogue\n"]],
			'attached message' => [$forwarded, 1, ['Forwarded']],
		];
	}

	#[DataProvider('messages')]
	public function testReplacesTheAttachmentsAndKeepsTheRest(string $source, int $count, array $kept): void
	{
		[$result, $removed] = AttachmentRemover::remove($source);

		$this->assertSame($count, $removed);
		foreach (['Message-ID: <report-1@example.com>', 'In-Reply-To: <request-1@example.com>', 'Subject: Report', ...$kept] as $text) {
			$this->assertStringContainsString($text, $result);
		}
		$this->assertStringNotContainsString('%PDF', $result);
		$this->assertStringNotContainsString(base64_encode('%PDF-1.4 report.pdf'), $result);

		$message = new SourceMessage($result);
		$this->assertFalse(EmailIndex::hasAttachment($message), 'no attachment icon');
		$parts = BodyParts::fromMessage($message);
		$notes = array_filter([...$parts->htmlBody, ...$parts->textBody, ...$parts->attachments], fn($part) => str_contains($part->getDataDecoded(), 'was deleted'));
		$this->assertNotEmpty($notes, 'the note is shown in the body');
	}

	public function testNamesTheAttachmentInTheNote(): void
	{
		[$result] = AttachmentRemover::remove(self::HEADERS . "Content-Type: multipart/mixed; boundary=b\r\n\r\n--b\r\n"
			. "Content-Type: text/plain\r\n\r\nHello\r\n--b\r\n" . self::pdf('figures.pdf') . "--b--\r\n");

		$parts = BodyParts::fromMessage(new SourceMessage($result));
		$texts = array_map(fn($part) => $part->getDataDecoded(), $parts->textBody);
		$this->assertContains('The attachment "figures.pdf" was deleted.', $texts);
	}

	public function testMessageWithoutAttachmentsStaysTheSame(): void
	{
		$source = self::HEADERS . "Content-Type: multipart/related; boundary=rel\r\n\r\n--rel\r\n" . self::html() . "--rel\r\n" . self::logo() . "--rel--\r\n";
		$this->assertSame([$source, 0], AttachmentRemover::remove($source));
	}

	public function testSignedMessageIsNotChanged(): void
	{
		$source = self::HEADERS . "Content-Type: multipart/signed; protocol=\"application/pkcs7-signature\"; boundary=s\r\n\r\n"
			. "--s\r\nContent-Type: multipart/mixed; boundary=m\r\n\r\n--m\r\nContent-Type: text/plain\r\n\r\nSigned\r\n--m\r\n" . self::pdf() . "--m--\r\n"
			. "--s\r\nContent-Type: application/pkcs7-signature; name=smime.p7s\r\nContent-Disposition: attachment; filename=smime.p7s\r\n\r\nAAAA\r\n--s--\r\n";

		$this->expectException(InvalidArguments::class);
		AttachmentRemover::remove($source);
	}
}
