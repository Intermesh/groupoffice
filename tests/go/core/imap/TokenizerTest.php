<?php

namespace go\core\imap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class TokenizerTest extends TestCase
{
	private function tokenizer(string $responses): Tokenizer
	{
		return new Tokenizer(new StringReader($responses));
	}

	private function tokens(string $response): array
	{
		return $this->tokenizer($response)->readResponse()->tokens;
	}

	public static function recordings(): array
	{
		return [['dovecot', 379], ['gmail', 506]];
	}

	/**
	 * Everything the servers sent in the recorded sessions can be read
	 */
	#[DataProvider('recordings')]
	public function testRecordedSessions(string $name, int $count): void
	{
		$data = '';
		foreach (file(__DIR__ . '/../../base/mail/imap/recordings/' . $name . '/transcript.jsonl') as $line) {
			$entry = json_decode($line, true);
			if ($entry['d'] === 'S') {
				$data .= $entry['t'];
			}
		}
		$reader = new StringReader($data);
		$tokenizer = new Tokenizer($reader);
		$responses = [];
		while (!$reader->isAtEnd()) {
			$responses[] = $tokenizer->readResponse();
		}
		$this->assertCount($count, $responses);

		$key = 'BODY[HEADER.FIELDS (SUBJECT FROM DATE CONTENT-TYPE X-PRIORITY TO CC BCC REPLY-TO DISPOSITION-NOTIFICATION-TO CONTENT-TRANSFER-ENCODING MESSAGE-ID REFERENCES IN-REPLY-TO AUTO-SUBMITTED)]';
		$fetch = null;
		foreach ($responses as $response) {
			if (($response->tokens[1] ?? null) === 'FETCH' && in_array($key, $response->tokens[2], true)) {
				$fetch = $response->tokens[2];
				break;
			}
		}
		$this->assertNotNull($fetch, 'A FETCH with the header literal');
		$key = array_search($key, $fetch, true);
		$this->assertStringStartsWith('From: Alice Example <alice@example.com>', ltrim($fetch[$key + 1]));
		$this->assertStringEndsWith("\r\n\r\n", $fetch[$key + 1]);

		$last = end($responses);
		$this->assertSame(ResponseType::Tagged, $last->type);
		$this->assertTrue($last->isOk());
	}

	public static function realResponses(): array
	{
		return [
			'bodystructure of Dovecot' => [
				"* 2 FETCH (UID 2 BODYSTRUCTURE ((\"text\" \"plain\" (\"charset\" \"utf-8\") NIL NIL \"quoted-printable\" 55 1 NIL NIL NIL NIL)(\"text\" \"html\" (\"charset\" \"utf-8\") NIL NIL \"quoted-printable\" 98 2 NIL NIL NIL NIL) \"alternative\" (\"boundary\" \"alt-boundary\") NIL NIL NIL))\r\n",
				['2', 'FETCH', ['UID', '2', 'BODYSTRUCTURE', [
					['text', 'plain', ['charset', 'utf-8'], null, null, 'quoted-printable', '55', '1', null, null, null, null],
					['text', 'html', ['charset', 'utf-8'], null, null, 'quoted-printable', '98', '2', null, null, null, null],
					'alternative', ['boundary', 'alt-boundary'], null, null, null,
				]]],
			],
			'RFC 2231 file name' => [
				"* 3 FETCH (UID 3 BODYSTRUCTURE (\"application\" \"pdf\" (\"name*\" \"UTF-8''r%C3%A9sum%C3%A9.pdf\") NIL NIL \"base64\" 116 NIL (\"attachment\" (\"filename*\" \"UTF-8''r%C3%A9sum%C3%A9.pdf\")) NIL NIL))\r\n",
				['3', 'FETCH', ['UID', '3', 'BODYSTRUCTURE', ['application', 'pdf', ['name*', "UTF-8''r%C3%A9sum%C3%A9.pdf"], null, null, 'base64', '116', null, ['attachment', ['filename*', "UTF-8''r%C3%A9sum%C3%A9.pdf"]], null, null]]],
			],
			'UTF-7 mailbox' => [
				"* LSUB () \"/\" \"GO IMAP scenario/&ANw-n&AO8-c&APg-d&AOk- &IKw- folder\"\r\n",
				['LSUB', [], '/', 'GO IMAP scenario/&ANw-n&AO8-c&APg-d&AOk- &IKw- folder'],
			],
			'status' => [
				"* STATUS \"GO IMAP scenario/&ANw-n&AO8-c&APg-d&AOk- &IKw- folder\" (MESSAGES 1 UNSEEN 1)\r\n",
				['STATUS', 'GO IMAP scenario/&ANw-n&AO8-c&APg-d&AOk- &IKw- folder', ['MESSAGES', '1', 'UNSEEN', '1']],
			],
			'namespace' => [
				"* NAMESPACE ((\"\" \"/\")) ((\"shared/\" \"/\")) NIL\r\n",
				['NAMESPACE', [['', '/']], [['shared/', '/']], null],
			],
			'Gmail quota' => [
				"* QUOTA \"\" (STORAGE 0 15728640)\r\n",
				['QUOTA', '', ['STORAGE', '0', '15728640']],
			],
			'acl' => [
				"* ACL \"GO IMAP scenario\" user@example.com lrwstipekxacd\r\n",
				['ACL', 'GO IMAP scenario', 'user@example.com', 'lrwstipekxacd'],
			],
			'search' => [
				"* SEARCH 1 3 5 7\r\n",
				['SEARCH', '1', '3', '5', '7'],
			],
		];
	}

	#[DataProvider('realResponses')]
	public function testRealResponses(string $response, array $tokens): void
	{
		$this->assertSame($tokens, $this->tokens($response));
	}

	public static function edgeCases(): array
	{
		return [
			// Zend's tokenizer opened a list at "(SUBJECT" that "FROM)]" never closed
			'section with a list' => [
				"* 1 FETCH (UID 1 BODY[HEADER.FIELDS (SUBJECT FROM)] {4}\r\nab\r\n)\r\n",
				['1', 'FETCH', ['UID', '1', 'BODY[HEADER.FIELDS (SUBJECT FROM)]', "ab\r\n"]],
			],
			'partial section' => [
				"* 1 FETCH (BODY[1]<0> \"abc\" UID 1)\r\n",
				['1', 'FETCH', ['BODY[1]<0>', 'abc', 'UID', '1']],
			],
			// Zend's tokenizer put a space between ")(" in the whole line, also in a quoted string
			'parentheses in a quoted string' => [
				"* 1 FETCH (ENVELOPE (NIL \"a)(b\" NIL))\r\n",
				['1', 'FETCH', ['ENVELOPE', [null, 'a)(b', null]]],
			],
			'lists without a space between them' => [
				"* 1 FETCH (BODYSTRUCTURE ((\"text\")(\"text\") \"mixed\"))\r\n",
				['1', 'FETCH', ['BODYSTRUCTURE', [['text'], ['text'], 'mixed']]],
			],
			// stripcslashes() turned \t and \x41 into other characters
			'only \\\\ and \\" are escapes' => [
				"* LIST () \"\\\\\" \"a\\\"b\\\\c\\td\\x41\"\r\n",
				['LIST', [], '\\', "a\"b\\c\\td\\x41"],
			],
			'Gmail label' => [
				"* 1 FETCH (X-GM-LABELS (\"\\\\Inbox\" \"\\\\Important\" Work) UID 1)\r\n",
				['1', 'FETCH', ['X-GM-LABELS', ['\\Inbox', '\\Important', 'Work'], 'UID', '1']],
			],
			'NIL and "NIL"' => [
				"* 1 FETCH (BODYSTRUCTURE (\"application\" \"pdf\" (\"name\" \"NIL\") NIL nil))\r\n",
				['1', 'FETCH', ['BODYSTRUCTURE', ['application', 'pdf', ['name', 'NIL'], null, null]]],
			],
			'brackets in a mailbox' => [
				"* LIST (\\HasNoChildren) \"/\" \"[Gmail]/Sent [old]\"\r\n",
				['LIST', ['\\HasNoChildren'], '/', '[Gmail]/Sent [old]'],
			],
			'raw UTF-8' => [
				"* LIST () \"/\" \"Ünïcødé\"\r\n",
				['LIST', [], '/', 'Ünïcødé'],
			],
			'line feed without carriage return' => [
				"* 2 FETCH (UID 2 BODY[1] {5}\nab\ncd)\n",
				['2', 'FETCH', ['UID', '2', 'BODY[1]', "ab\ncd"]],
			],
			'empty literal' => [
				"* 1 FETCH (UID 1 BODY[1] {0}\r\n)\r\n",
				['1', 'FETCH', ['UID', '1', 'BODY[1]', '']],
			],
			// the lists stay open over the literals (fed27cd81)
			'literals in nested lists' => [
				"* 1 FETCH (ENVELOPE (NIL {3}\r\na\"b ((NIL NIL {4}\r\nuser \"example.com\"))) UID 1)\r\n",
				['1', 'FETCH', ['ENVELOPE', [null, 'a"b', [[null, null, 'user', 'example.com']]], 'UID', '1']],
			],
			'binary literal' => [
				"* 1 FETCH (BINARY[1] ~{3}\r\n\x00\x01\x02)\r\n",
				['1', 'FETCH', ['BINARY[1]', "\x00\x01\x02"]],
			],
			// 3f1fb842e: some servers send a part as a quoted string
			'quoted body' => [
				"* 1 FETCH (UID 1 BODY[1] \"Hello\")\r\n",
				['1', 'FETCH', ['UID', '1', 'BODY[1]', 'Hello']],
			],
			'missing closing parenthesis' => [
				"* 1 FETCH (UID 1 FLAGS (\\Seen)\r\n",
				['1', 'FETCH', ['UID', '1', 'FLAGS', ['\\Seen']]],
			],
			// fed27cd81: the line ends after the literal, and the list goes on on the next line
			'list continued after a literal' => [
				"* 1 FETCH (BODYSTRUCTURE (\"application\" \"pdf\" (\"name\" {10}\r\nreport.pdf\r\n) NIL))\r\n",
				['1', 'FETCH', ['BODYSTRUCTURE', ['application', 'pdf', ['name', 'report.pdf'], null]]],
			],
			'thread' => [
				"* THREAD (1)(2 3)(4 (5)(6 7))\r\n",
				['THREAD', ['1'], ['2', '3'], ['4', ['5'], ['6', '7']]],
			],
		];
	}

	#[DataProvider('edgeCases')]
	public function testEdgeCases(string $response, array $tokens): void
	{
		$this->assertSame($tokens, $this->tokens($response));
	}

	/**
	 * Untagged protocols like ManageSieve read tokens only: a response code is a list, and a literal ends the response
	 */
	public function testReadTokens(): void
	{
		$tokenizer = $this->tokenizer("\"SASL\" \"PLAIN\"\r\n\"OK\" ACTIVE\r\nNO (QUOTA/MAXSIZE) \"Too large\"\r\n{6}\r\nkeep;\n\r\nOK\r\n");
		$this->assertSame(['SASL', 'PLAIN'], $tokenizer->readTokens($line));
		$this->assertSame('"SASL" "PLAIN"', $line);
		$this->assertSame(['OK', 'ACTIVE'], $tokenizer->readTokens($line));
		$this->assertSame('"OK" ACTIVE', $line, 'the line tells the quoted string from the atom OK');
		$this->assertSame(['NO', ['QUOTA/MAXSIZE'], 'Too large'], $tokenizer->readTokens());
		$this->assertSame(["keep;\n"], $tokenizer->readTokens());
		$this->assertSame(['OK'], $tokenizer->readTokens());
	}

	/**
	 * A response that ends with a literal and has no open list is complete: the next line is the next response
	 */
	public function testLiteralAtTheEndOfAResponse(): void
	{
		$tokenizer = $this->tokenizer("* 1 FETCH (UID 1) X-DATA {2}\r\nab\r\n* 2 EXISTS\r\n");
		$this->assertSame(['1', 'FETCH', ['UID', '1'], 'X-DATA', 'ab'], $tokenizer->readResponse()->tokens);
		$this->assertSame(['2', 'EXISTS'], $tokenizer->readResponse()->tokens);
	}

	public function testStatusResponses(): void
	{
		$tokenizer = $this->tokenizer(
			"* OK [PERMANENTFLAGS (\\Answered \\*)] Flags permitted.\r\n" .
			"* BYE \"oops it's [over\r\n" .
			"A3 NO it's gone\r\n" .
			"a4 ok [COPYUID 1700000001 1:2 10:11] Copy completed\r\n" .
			"A5 BAD [BADCHARSET (\"UTF-8\" US-ASCII)] Unsupported\r\n" .
			"A6 OK [ALERT\r\n" .
			"* PREAUTH [CAPABILITY IMAP4rev1 SORT] Logged in\r\n" .
			"+ Ready for literal data\r\n" .
			"+\r\n" .
			"A7 OK\r\n"
		);

		$r = $tokenizer->readResponse();
		$this->assertSame([ResponseType::Untagged, '*', 'OK', ['PERMANENTFLAGS', ['\\Answered', '\\*']], 'Flags permitted.'], [$r->type, $r->tag, $r->status, $r->code, $r->text]);
		$this->assertSame('PERMANENTFLAGS', $r->getCodeName());

		$r = $tokenizer->readResponse();
		$this->assertSame(['BYE', null, "\"oops it's [over"], [$r->status, $r->code, $r->text]);

		$r = $tokenizer->readResponse();
		$this->assertSame([ResponseType::Tagged, 'A3', 'NO', null, "it's gone"], [$r->type, $r->tag, $r->status, $r->code, $r->text]);
		$this->assertFalse($r->isOk());

		$r = $tokenizer->readResponse();
		$this->assertSame(['OK', ['COPYUID', '1700000001', '1:2', '10:11'], 'Copy completed'], [$r->status, $r->code, $r->text]);
		$this->assertTrue($r->isOk());

		$r = $tokenizer->readResponse();
		$this->assertSame(['BAD', ['BADCHARSET', ['UTF-8', 'US-ASCII']], 'Unsupported'], [$r->status, $r->code, $r->text]);

		// a code without "]" stays in the text
		$r = $tokenizer->readResponse();
		$this->assertSame(['OK', null, '[ALERT'], [$r->status, $r->code, $r->text]);

		$r = $tokenizer->readResponse();
		$this->assertSame(['PREAUTH', ['CAPABILITY', 'IMAP4rev1', 'SORT'], 'Logged in'], [$r->status, $r->code, $r->text]);

		$r = $tokenizer->readResponse();
		$this->assertSame([ResponseType::Continuation, null, 'Ready for literal data'], [$r->type, $r->tag, $r->text]);
		$this->assertFalse($r->isStatus());

		$r = $tokenizer->readResponse();
		$this->assertSame([ResponseType::Continuation, ''], [$r->type, $r->text]);

		$r = $tokenizer->readResponse();
		$this->assertSame(['A7', 'OK', ''], [$r->tag, $r->status, $r->text]);
	}

	public function testFlagsBeforeThePart(): void
	{
		// some servers send the changed flags in a FETCH response of their own, before the part
		$tokenizer = $this->tokenizer("* 1 FETCH (FLAGS (\\Seen))\r\n* 1 FETCH (UID 1 BODY[1] {2}\r\nhi)\r\nA4 OK Fetch completed\r\n");
		$this->assertSame(['1', 'FETCH', ['FLAGS', ['\\Seen']]], $tokenizer->readResponse()->tokens);
		$this->assertSame(['1', 'FETCH', ['UID', '1', 'BODY[1]', 'hi']], $tokenizer->readResponse()->tokens);
		$this->assertTrue($tokenizer->readResponse()->isOk());
	}

	public function testStreamedLiteral(): void
	{
		$tokenizer = $this->tokenizer("* 1 FETCH (UID 1 BODY[HEADER] {7}\r\nheader\n BODY[2] {9}\r\npart data)\r\n");
		$streamed = '';
		$asked = [];
		$tokenizer->setLiteralHandler(function (int $size, string $previous) use (&$streamed, &$asked) {
			$asked[] = [$size, $previous];
			return $previous === 'BODY[2]' ? function (string $chunk) use (&$streamed) {
				$streamed .= $chunk;
			} : null;
		});
		$tokens = $tokenizer->readResponse()->tokens;
		$this->assertSame([[7, 'BODY[HEADER]'], [9, 'BODY[2]']], $asked);
		$this->assertSame("header\n", $tokens[2][3]);
		$this->assertEquals(new StreamedLiteral(9), $tokens[2][5]);
		$this->assertSame('part data', $streamed);
	}

	/**
	 * A value in an envelope that follows "BODY[2]" isn't streamed as the part
	 */
	public function testOnlyFetchAttributesAreStreamed(): void
	{
		$tokenizer = $this->tokenizer("* 1 FETCH (ENVELOPE (NIL \"BODY[2]\" {11}\r\n<id@host.n>) BODY[2] {4}\r\npart)\r\n");
		$streamed = '';
		$tokenizer->setLiteralHandler(function (int $size, string $attribute) use (&$streamed) {
			return $attribute === 'BODY[2]' ? function (string $chunk) use (&$streamed) {
				$streamed .= $chunk;
			} : null;
		});
		$tokens = $tokenizer->readResponse()->tokens;
		$this->assertSame([null, 'BODY[2]', '<id@host.n>'], $tokens[2][1]);
		$this->assertEquals(new StreamedLiteral(4), $tokens[2][3]);
		$this->assertSame('part', $streamed);
	}

	public function testLiteralInParts(): void
	{
		$data = str_repeat('0123456789', 20000);
		// like a socket, give at most 1000 bytes per read
		$reader = new class(new StringReader("* 1 FETCH (BODY[1] {" . strlen($data) . "}\r\n" . $data . ")\r\n")) implements Reader {
			public function __construct(private StringReader $reader) {
			}

			public function readLine(): string|false {
				return $this->reader->readLine();
			}

			public function read(int $length): string|false {
				return $this->reader->read(min($length, 1000));
			}

			public function close(): void {
				$this->reader->close();
			}
		};
		$tokens = (new Tokenizer($reader))->readResponse()->tokens;
		$this->assertSame(['1', 'FETCH', ['BODY[1]', $data]], $tokens);
	}

	public function testLongLineIsFast(): void
	{
		$uids = range(1, 100000);
		$start = microtime(true);
		$tokens = $this->tokens("* SEARCH " . implode(' ', $uids) . "\r\n");
		$this->assertLessThan(1, microtime(true) - $start);
		$this->assertCount(100001, $tokens);
		$this->assertSame('100000', end($tokens));
	}

	public static function cutOff(): array
	{
		return [
			'in a literal' => ["* 1 FETCH (UID 1 BODY[1] {100}\r\n" . str_repeat('x', 23), 'broke off after 23 of 100 bytes of a literal'],
			'at the end of a literal' => ["* 1 FETCH (UID 1 BODY[1] {3}\r\nabc", 'broke off'],
			'in a line' => ["* 1 FETCH (UID 1 FLAGS (\\Seen", 'in the middle of a line'],
			'before a response' => ["", 'broke off'],
		];
	}

	#[DataProvider('cutOff')]
	public function testConnectionCutOff(string $data, string $message): void
	{
		$reader = new StringReader($data);
		try {
			(new Tokenizer($reader))->readResponse();
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertStringContainsString($message, $e->getMessage());
		}
		// the reader is closed, so nothing that follows is taken for the next response
		$this->assertFalse($reader->readLine());
	}

	public static function invalid(): array
	{
		return [
			'quoted string without end' => ["* LIST () \"/\" \"INBOX\r\n"],
			'unexpected )' => ["* LIST ()) \"/\" INBOX\r\n"],
			'section without ]' => ["* 1 FETCH (BODY[1 \"x\")\r\n"],
			'tagged without status' => ["A1 FETCH 1\r\n"],
			'without tag' => ["OK\r\n"],
			// the data of the literal after the error must not be read as the next response
			'error before a literal' => ["* 1 FETCH (X)) BODY[1] {16}\r\nA9 OK injected\r\n)\r\n"],
		];
	}

	#[DataProvider('invalid')]
	public function testInvalidResponses(string $data): void
	{
		$reader = new StringReader($data);
		try {
			(new Tokenizer($reader))->readResponse();
			$this->fail('No exception');
		} catch (ParseException) {
		}
		$this->assertFalse($reader->readLine(), 'The reader is closed');
	}
}
