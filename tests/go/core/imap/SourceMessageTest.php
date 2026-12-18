<?php

namespace go\core\imap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A message from its MIME source has the body structure and part numbers that an IMAP server gives
 */
class SourceMessageTest extends TestCase
{
	private const PLAIN = "Content-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\nCaf=C3=A9\r\n";

	private const HTML = "Content-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>Caf=C3=A9 <img src=3D\"cid:logo@x\"></p>\r\n";

	private const IMAGE = "Content-Type: image/png; name=\"logo.png\"\r\nContent-ID: <logo@x>\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: inline; filename=\"logo.png\"\r\n\r\niVBORw0KGgo=\r\n";

	private const PDF = "Content-Type: application/pdf; name=\"order.pdf\"\r\nContent-Transfer-Encoding: base64\r\nContent-Disposition: attachment; filename=\"order.pdf\"\r\n\r\nJVBERi0xLjQK\r\n";

	private const IMAP_PLAIN = '"text" "plain" ("charset" "utf-8") NIL NIL "quoted-printable" 55 1 NIL NIL NIL NIL';

	private const IMAP_HTML = '"text" "html" ("charset" "utf-8") NIL NIL "quoted-printable" 98 2 NIL NIL NIL NIL';

	private const IMAP_IMAGE = '"image" "png" ("name" "logo.png") "<logo@x>" NIL "base64" 780 NIL ("inline" ("filename" "logo.png")) NIL NIL';

	private const IMAP_PDF = '"application" "pdf" ("name" "order.pdf") NIL NIL "base64" 7682 NIL ("attachment" ("filename" "order.pdf")) NIL NIL';

	private const HEADERS = "From: Alice <alice@example.com>\r\nTo: bob@example.com, \"Carol\" <carol@example.com>\r\n" .
		"Subject: =?UTF-8?Q?Caf=C3=A9?=\r\nDate: Tue, 1 Dec 2026 10:00:00 +0000\r\nMessage-ID: <order@example.com>\r\n" .
		"In-Reply-To: <question@example.com>\r\nReferences: <start@example.com> <question@example.com>\r\nMIME-Version: 1.0\r\n";

	private static function multipart(string $subtype, string $boundary, string ...$parts): string
	{
		$body = "";
		foreach ($parts as $part) {
			$body .= "--$boundary\r\n" . $part;
		}
		return "Content-Type: multipart/$subtype; boundary=\"$boundary\"\r\n\r\n" . $body . "--$boundary--\r\n";
	}

	private static function imapParts(string $bodyStructure): BodyParts
	{
		$tokens = (new Tokenizer(new StringReader("* 1 FETCH (UID 1 BODYSTRUCTURE ($bodyStructure))\r\n")))->readResponse()->tokens;
		$message = new Message(Mailbox::forName(new Connection(), 'INBOX'), 1);
		$message->setBodyStructure($tokens[2][3]);
		return BodyParts::fromMessage($message);
	}

	/**
	 * The JMAP body structure without the sizes: the encoded sizes of the IMAP fixtures are made up
	 */
	private static function tree(BodyParts $parts): array
	{
		$jmap = BodyParts::toJmap($parts->root, fn(SinglePart $part) => 'blob-' . $part->partNumber, true);
		$withoutSize = function (array $part) use (&$withoutSize) {
			unset($part['size']);
			if (isset($part['subParts'])) {
				$part['subParts'] = array_map($withoutSize, $part['subParts']);
			}
			return $part;
		};
		return $withoutSize($jmap);
	}

	/**
	 * @return array<string, array{string, string}> The MIME source and the body structure an IMAP server gives for it
	 */
	public static function messages(): array
	{
		return [
			'text only' => [self::PLAIN, self::IMAP_PLAIN],
			'alternative' => [
				self::multipart('alternative', 'a', self::PLAIN, self::HTML),
				'(' . self::IMAP_PLAIN . ')(' . self::IMAP_HTML . ') "alternative" ("boundary" "a") NIL NIL NIL'
			],
			'related with a cid image in an alternative' => [
				self::multipart('alternative', 'a', self::PLAIN, self::multipart('related', 'r', self::HTML, self::IMAGE)),
				'(' . self::IMAP_PLAIN . ')((' . self::IMAP_HTML . ')(' . self::IMAP_IMAGE . ') "related" ("boundary" "r") NIL NIL NIL) "alternative" ("boundary" "a") NIL NIL NIL'
			],
			'mixed with an attachment' => [
				self::multipart('mixed', 'm', self::multipart('alternative', 'a', self::PLAIN, self::HTML), self::PDF),
				'((' . self::IMAP_PLAIN . ')(' . self::IMAP_HTML . ') "alternative" ("boundary" "a") NIL NIL NIL)(' . self::IMAP_PDF . ') "mixed" ("boundary" "m") NIL NIL NIL'
			],
			'attached message' => [
				self::multipart('mixed', 'm', self::PLAIN, "Content-Type: message/rfc822\r\nContent-Disposition: attachment; filename=\"hi.eml\"\r\n\r\nSubject: Hi\r\n\r\n" . self::multipart('mixed', 'n', self::PLAIN, self::PDF)),
				'(' . self::IMAP_PLAIN . ')("message" "rfc822" NIL NIL NIL "7bit" 1200 ("Mon, 1 Dec 2026 10:00:00 +0000" "Hi" NIL NIL NIL NIL NIL NIL NIL NIL) (' . self::IMAP_PLAIN . ') 30 NIL ("attachment" ("filename" "hi.eml")) NIL NIL) "mixed" ("boundary" "m") NIL NIL NIL'
			],
		];
	}

	#[DataProvider('messages')]
	public function testSameStructureAsImap(string $source, string $bodyStructure): void
	{
		$imap = self::imapParts($bodyStructure);
		$parts = BodyParts::fromMessage(new SourceMessage(self::HEADERS . $source));
		$sections = fn(array $list) => array_map(fn(Part $part) => $part->partNumber, $list);

		$this->assertSame(self::tree($imap), self::tree($parts));
		$this->assertSame($sections($imap->textBody), $sections($parts->textBody), 'textBody');
		$this->assertSame($sections($imap->htmlBody), $sections($parts->htmlBody), 'htmlBody');
		$this->assertSame($sections($imap->attachments), $sections($parts->attachments), 'attachments');
	}

	public function testPartData(): void
	{
		$source = self::HEADERS . self::multipart('mixed', 'm', self::multipart('related', 'r', self::HTML, self::IMAGE), self::PDF);
		$message = new SourceMessage($source);
		$parts = BodyParts::fromMessage($message);
		$pdf = array_values(array_filter($parts->attachments, fn(SinglePart $part) => $part->getFilename() === 'order.pdf'))[0];

		$this->assertSame("<p>Caf\u{e9} <img src=\"cid:logo@x\"></p>\n", $parts->htmlBody[0]->getText());
		$this->assertSame('%PDF-1.4' . "\n", $pdf->getDataDecoded());
		$this->assertSame($source, $message->getSource());

		// streamed and decoded, as a download
		$fp = fopen('php://memory', 'w+');
		$this->assertTrue($pdf->getData(true, new Streamer($fp, $pdf->encoding)));
		rewind($fp);
		$this->assertSame('%PDF-1.4' . "\n", stream_get_contents($fp));
		fclose($fp);

		$this->assertNull($message->fetchPartData('9'), 'No such part');
	}

	public function testHeaders(): void
	{
		$message = new SourceMessage(self::HEADERS . self::PLAIN);

		$this->assertSame("Caf\u{e9}", $message->subject);
		$this->assertSame('alice@example.com', $message->from->getEmail());
		$this->assertSame('Alice', $message->from->getName());
		$this->assertSame(['bob@example.com', 'carol@example.com'], array_map(fn($a) => $a->getEmail(), $message->to));
		$this->assertSame('2026-12-01 10:00:00', $message->date->format('Y-m-d H:i:s'));
		$this->assertSame('order@example.com', $message->messageId);
		$this->assertSame('question@example.com', $message->inReplyTo);
		$this->assertSame(['start@example.com', 'question@example.com'], $message->references);
		$this->assertSame(strlen(self::HEADERS . self::PLAIN), $message->size);
	}

	/**
	 * Header fields only set the fields of a message, not the other properties of the object
	 */
	public function testOtherPropertiesAreNoHeaders(): void
	{
		$message = new SourceMessage("Uid: 12\r\nFlags: \\Seen\r\nThread-Id: T1\r\nEmail-Id: M1\r\nMod-Seq: x\r\nSubject: Hi\r\n\r\nHello\r\n");

		$this->assertSame(0, $message->uid);
		$this->assertSame([], $message->flags);
		$this->assertNull($message->threadId);
		$this->assertNull($message->emailId);
		$this->assertNull($message->modSeq);
		$this->assertSame('Hi', $message->subject);
	}
}
