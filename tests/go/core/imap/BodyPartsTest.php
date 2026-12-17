<?php

namespace go\core\imap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The text body, HTML body and attachments of RFC 8621 from IMAP body structures
 */
class BodyPartsTest extends TestCase
{
	private static function parts(string $bodyStructure): BodyParts
	{
		$tokens = (new Tokenizer(new StringReader("* 1 FETCH (UID 1 BODYSTRUCTURE ($bodyStructure))\r\n")))->readResponse()->tokens;
		$message = new Message(Mailbox::forName(new Connection(), 'INBOX'), 1);
		$message->setBodyStructure($tokens[2][3]);
		return BodyParts::fromMessage($message);
	}

	private const PLAIN = '"text" "plain" ("charset" "utf-8") NIL NIL "quoted-printable" 55 1 NIL NIL NIL NIL';

	private const HTML = '"text" "html" ("charset" "utf-8") NIL NIL "quoted-printable" 98 2 NIL NIL NIL NIL';

	private const IMAGE = '"image" "png" ("name" "logo.png") "<logo@x>" NIL "base64" 780 NIL ("inline" ("filename" "logo.png")) NIL NIL';

	private const PDF = '"application" "pdf" ("name" "order.pdf") NIL NIL "base64" 7682 NIL ("attachment" ("filename" "order.pdf")) NIL NIL';

	/**
	 * @return array<string, array{string, string[], string[], string[]}> Body structure and the sections of the text
	 *   body, HTML body and attachments
	 */
	public static function structures(): array
	{
		return [
			'text only, also as HTML' => [self::PLAIN, ['1'], ['1'], []],
			'HTML only, also as text' => [self::HTML, ['1'], ['1'], []],
			'alternative' => ['(' . self::PLAIN . ')(' . self::HTML . ') "alternative" ("boundary" "a") NIL NIL NIL', ['1'], ['2'], []],
			'related with a cid image' => [
				'(' . self::PLAIN . ')((' . self::HTML . ')(' . self::IMAGE . ') "related" ("boundary" "r") NIL NIL NIL) "alternative" ("boundary" "a") NIL NIL NIL',
				['1'], ['2.1'], ['2.2']
			],
			'mixed with an attachment' => [
				'((' . self::PLAIN . ')(' . self::HTML . ') "alternative" ("boundary" "a") NIL NIL NIL)(' . self::PDF . ') "mixed" ("boundary" "m") NIL NIL NIL',
				['1.1'], ['1.2'], ['2']
			],
			// an image between two texts shows in both bodies, and is an attachment too when a body is text only
			'text, image, text' => [
				'(' . self::PLAIN . ')(' . self::IMAGE . ')(' . self::PLAIN . ') "mixed" ("boundary" "m") NIL NIL NIL',
				['1', '2', '3'], ['1', '2', '3'], []
			],
			'attached message' => [
				'(' . self::PLAIN . ')("message" "rfc822" NIL NIL NIL "7bit" 1200 ("Mon, 1 Dec 2026 10:00:00 +0000" "Hi" NIL NIL NIL NIL NIL NIL NIL NIL) (' . self::PLAIN . ') 30 NIL ("attachment" ("filename" "hi.eml")) NIL NIL) "mixed" ("boundary" "m") NIL NIL NIL',
				['1'], ['1'], ['2']
			],
			'text with a named text part' => [
				'(' . self::PLAIN . ')("text" "plain" ("charset" "utf-8" "name" "notes.txt") NIL NIL "7bit" 20 1 NIL NIL NIL NIL) "mixed" ("boundary" "m") NIL NIL NIL',
				['1'], ['1'], ['2']
			],
		];
	}

	#[DataProvider('structures')]
	public function testBodies(string $bodyStructure, array $text, array $html, array $attachments): void
	{
		$parts = self::parts($bodyStructure);
		$sections = fn(array $list) => array_map(fn(Part $part) => $part->partNumber, $list);

		$this->assertSame($text, $sections($parts->textBody), 'textBody');
		$this->assertSame($html, $sections($parts->htmlBody), 'htmlBody');
		$this->assertSame($attachments, $sections($parts->attachments), 'attachments');
	}

	public function testToJmap(): void
	{
		$parts = self::parts('((' . self::HTML . ')(' . self::IMAGE . ') "related" ("boundary" "r") NIL NIL NIL)(' . self::PDF . ') "mixed" ("boundary" "m") NIL NIL NIL');
		$blobId = fn(SinglePart $part) => 'blob-' . str_replace('.', '_', $part->partNumber);

		$this->assertSame([
			'partId' => '2',
			'blobId' => 'blob-2',
			'size' => 5613,
			'name' => 'order.pdf',
			'type' => 'application/pdf',
			'charset' => null,
			'disposition' => 'attachment',
			'cid' => null,
			'language' => null,
			'location' => null,
		], BodyParts::toJmap($parts->attachments[1], $blobId));
		// the image of the related part is an attachment as well (RFC 8621): the client shows it in the HTML by its cid
		$this->assertSame('1.2', $parts->attachments[0]->partNumber);

		$html = BodyParts::toJmap($parts->htmlBody[0], $blobId);
		$this->assertSame('utf-8', $html['charset']);
		$this->assertNull($html['disposition']);

		$structure = BodyParts::toJmap($parts->root, $blobId, true);
		$this->assertNull($structure['partId']);
		$this->assertSame('multipart/mixed', $structure['type']);
		$this->assertSame('multipart/related', $structure['subParts'][0]['type']);
		$this->assertSame('logo@x', $structure['subParts'][0]['subParts'][1]['cid']);
		$this->assertSame('blob-1_2', $structure['subParts'][0]['subParts'][1]['blobId']);
		$this->assertNull($structure['subParts'][1]['subParts']);
	}

	public function testDefaultCharsetOfText(): void
	{
		$parts = self::parts('"text" "plain" NIL NIL NIL "7bit" 5 1 NIL NIL NIL NIL');
		$this->assertSame('us-ascii', BodyParts::toJmap($parts->textBody[0], fn() => 'b')['charset']);
	}
}
