<?php

namespace go\base\mail;

use GO\Base\Mail\Imap;
use GO\Base\Mail\StructureArray;
use go\core\imap\StringReader;
use go\core\imap\Tokenizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see StructureArray} gives the same structure as the parser of {@see Imap}, except for the differences it describes
 */
class StructureArrayTest extends TestCase
{
	/**
	 * The BODYSTRUCTURE responses of the recorded sessions, and cases written by hand
	 */
	public static function responses(): array
	{
		$responses = [];
		foreach (['dovecot', 'gmail'] as $name) {
			foreach (file(__DIR__ . '/imap/recordings/' . $name . '/transcript.jsonl') as $i => $line) {
				$entry = json_decode($line, true);
				if ($entry['d'] !== 'S' || !isset($entry['t'])) {
					continue;
				}
				foreach (explode("\r\n", $entry['t']) as $j => $response) {
					if (str_contains($response, 'BODYSTRUCTURE')) {
						$responses[$name . ' ' . $i . '.' . $j] = [$response];
					}
				}
			}
		}

		$cases = [
			// the name split in parts (RFC 2231)
			'name in parts' => '("application" "pdf" ("name*0" "very long " "name*1" "name.pdf") NIL NIL "base64" 100 NIL ("attachment" ("filename*0" "very long " "filename*1" "name.pdf")) NIL NIL)',
			// after "name", the parts aren't added
			'name and name in parts' => '("application" "pdf" ("name" "short.pdf" "name*0" "long " "name*1" "name.pdf") NIL NIL "base64" 100 NIL NIL NIL NIL)',
			'inline without parameters' => '("image" "png" NIL "<logo@example.com>" NIL "base64" 100 NIL ("inline" NIL) NIL NIL)',
			'no extension data' => '("text" "plain" ("charset" "US-ASCII") NIL NIL "7bit" 5 1)',
			'charset in capitals' => '("TEXT" "HTML" ("CHARSET" "UTF-8") NIL "A description" "QUOTED-PRINTABLE" 5 1 "md5sum" NIL "nl" "http://example.com/")',
			'nested multiparts' => '(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)("text" "html" ("charset" "utf-8") NIL NIL "7bit" 5 1 NIL NIL NIL NIL) "ALTERNATIVE" ("boundary" "b2") NIL NIL)("application" "zip" ("name" "a.zip") NIL NIL "base64" 100 NIL ("attachment" ("filename" "a.zip")) NIL NIL) "MIXED" ("boundary" "b1") NIL NIL)',
			'multipart without extension data' => '(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 5 1)("text" "html" ("charset" "utf-8") NIL NIL "7bit" 5 1) "alternative")',
			'other parameter' => '("text" "plain" ("charset" "utf-8" "format" "flowed") NIL NIL "7bit" 5 1 NIL NIL NIL NIL)',
			'part that is too short' => '("text" "plain" NIL NIL)',
		];
		foreach ($cases as $name => $structure) {
			$responses[$name] = ['* 1 FETCH (UID 1 BODYSTRUCTURE ' . $structure . ')'];
		}
		return $responses;
	}

	#[DataProvider('responses')]
	public function testSameAsOldParser(string $response): void
	{
		$this->assertSame(self::comparable(self::legacy($response)), self::comparable(StructureArray::fromTokens(self::tokens($response))));
	}

	/**
	 * The fields after the size of a message/rfc822 part are its envelope, structure and lines. The old parser took
	 * them for md5, disposition, language and location.
	 */
	public function testForwardedMessage(): void
	{
		$response = '* 2 FETCH (UID 2 BODYSTRUCTURE (("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 22 1 NIL NIL NIL NIL)' .
			'("message" "rfc822" NIL NIL NIL "7bit" 421 ("Thu, 01 Jan 2026 09:00:00 +0000" "The original" (("Alice" NIL "alice" "example.com")) ' .
			'(("Alice" NIL "alice" "example.com")) (("Alice" NIL "alice" "example.com")) (("Bob" NIL "bob" "example.com")) NIL NIL NIL "<original@example.com>") ' .
			'("text" "plain" ("charset" "us-ascii") NIL NIL "7bit" 30 2 NIL NIL NIL NIL) 9 NIL ("attachment" ("filename" "original.eml")) NIL NIL) "mixed" ("boundary" "b") NIL NIL))';

		$part = StructureArray::fromTokens(self::tokens($response))[2];
		$this->assertSame('rfc822', $part['subtype']);
		$this->assertSame('421', $part['size']);
		$this->assertFalse($part['md5']);
		$this->assertSame('attachment', $part['disposition']);
		$this->assertSame('original.eml', $part['filename']);
		$this->assertSame('original.eml', $part['name']);
		$this->assertFalse($part['language']);
		$this->assertFalse($part['location']);

		$this->assertSame('Thu, 01 Jan 2026 09:00:00 +0000', self::legacy($response)[2]['disposition']);
	}

	/**
	 * The old parser stopped at the first parameter of the disposition that isn't a filename
	 */
	public function testFilenameAfterOtherParameters(): void
	{
		$response = '* 1 FETCH (UID 1 BODYSTRUCTURE ("application" "pdf" NIL NIL NIL "base64" 100 NIL ' .
			'("attachment" ("size" "100" "creation-date" "Thu, 01 Jan 2026 09:00:00 GMT" "filename" "order.pdf")) NIL NIL))';

		$part = StructureArray::fromTokens(self::tokens($response))[1];
		$this->assertSame('order.pdf', $part['filename']);
		$this->assertSame('order.pdf', $part['name']);
		$this->assertFalse($part['language']);

		$this->assertSame('', self::legacy($response)[1]['filename']);
	}

	public function testEscapesAreRemoved(): void
	{
		$response = '* 1 FETCH (UID 1 BODYSTRUCTURE ("application" "pdf" ("name" "the \\"best\\" offer.pdf") NIL NIL "base64" 100 NIL NIL NIL NIL))';
		$this->assertSame('the "best" offer.pdf', StructureArray::fromTokens(self::tokens($response))[1]['name']);
	}

	private static function tokens(string $response): array
	{
		return (new Tokenizer(new StringReader($response . "\r\n")))->readResponse()->getFetchItems()['BODYSTRUCTURE'];
	}

	/**
	 * The structure as {@see Imap::get_message_structure()} parses it
	 */
	private static function legacy(string $response): array
	{
		$imap = new Imap();
		[, $r] = $imap->parse_line($response . "\r\n", 0, false, 8192);
		$response = strtoupper($r[4]) == 'UID' ? array_slice($r, 7, -1) : array_slice($r, 5, -1);
		$response = $imap->split_toplevel_result($response);
		if (count($response) > 1) {
			return $imap->parse_multi_part($response, 1, 1);
		}
		return [1 => $imap->parse_single_part($response)];
	}

	/**
	 * Sort the keys, because their order doesn't matter, and leave out the fields of a message/rfc822 part that differ
	 * on purpose, see {@see testForwardedMessage()}
	 */
	private static function comparable(array $struct): array
	{
		if (($struct['type'] ?? null) === 'message' && ($struct['subtype'] ?? null) === 'rfc822') {
			$struct = array_diff_key($struct, array_flip(['md5', 'disposition', 'filename', 'name', 'language', 'location']));
		}
		ksort($struct);
		return array_map(fn($value) => is_array($value) ? self::comparable($value) : $value, $struct);
	}
}
