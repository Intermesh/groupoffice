<?php

namespace go\core\sieve;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The syntax of Sieve (RFC 5228, section 2 and 8)
 */
class ParserTest extends TestCase
{
	public function testCommandsAndComments(): void
	{
		$text = "# first\nrequire [\"fileinto\", \"imap4flags\"];\n/* block\ncomment */\nIF Header :Contains \"Subject\" \"x\" { FileInto \"A\"; stop; }\n";
		$items = Parser::parse($text);

		$this->assertSame(['comment' => '# first', 'start' => 0, 'end' => 7], $items[0]);
		$this->assertSame('require', $items[1]['name']);
		$this->assertSame([['strings' => ['fileinto', 'imap4flags'], 'list' => true]], $items[1]['args']);
		$this->assertSame("/* block\ncomment */", $items[2]['comment']);

		$if = $items[3];
		$this->assertSame('if', $if['name'], 'Names are in lower case');
		$this->assertSame([['name' => 'header', 'args' => [['tag' => 'contains'], ['strings' => ['Subject'], 'list' => false], ['strings' => ['x'], 'list' => false]], 'tests' => []]], $if['tests']);
		$this->assertSame(['fileinto', 'stop'], array_column($if['block'], 'name'));
		$this->assertSame('IF Header :Contains "Subject" "x" { FileInto "A"; stop; }', substr($text, $if['start'], $if['end'] - $if['start']));
		$this->assertSame(0, $if['comments']);
	}

	public function testNestedTests(): void
	{
		$items = Parser::parse('if anyof (not exists "X", allof (size :over 10K, true)) { keep; }');
		$anyof = $items[0]['tests'][0];
		$this->assertSame('anyof', $anyof['name']);
		$this->assertSame(['not', 'allof'], array_column($anyof['tests'], 'name'));
		$this->assertSame('exists', $anyof['tests'][0]['tests'][0]['name']);
		$this->assertSame([['tag' => 'over'], ['number' => '10K']], $anyof['tests'][1]['tests'][0]['args']);
	}

	public function testQuotedStrings(): void
	{
		$items = Parser::parse('fileinto "a \\"quoted\\" \\\\ \\q value";');
		$this->assertSame(['a "quoted" \\ q value'], $items[0]['args'][0]['strings'], 'An escaped character stands for itself');
	}

	public function testMultiLineString(): void
	{
		$items = Parser::parse("vacation text: # comment\r\nLine 1\r\n..Line 2\r\n\r\n.\r\n;");
		$this->assertSame(["Line 1\n.Line 2\n\n"], $items[0]['args'][0]['strings'], 'Dot-stuffing is removed, line breaks are LF');
	}

	public function testCommentsInsideACommandAreCounted(): void
	{
		$items = Parser::parse("if true # why\n{ /* x */ keep; }");
		$this->assertSame(2, $items[0]['comments']);
	}

	public static function invalid(): array
	{
		return [
			'unterminated string' => ['fileinto "x;'],
			'unterminated comment' => ['keep; /* x'],
			'unterminated multi-line' => ["vacation text:\nx\n"],
			'missing semicolon' => ['keep'],
			'missing brace' => ['if true { keep;'],
			'unexpected character' => ['keep; @'],
			'empty list' => ['fileinto [];'],
			'unclosed test list' => ['if anyof (true { keep; }'],
		];
	}

	#[DataProvider('invalid')]
	public function testInvalidSyntax(string $text): void
	{
		$this->expectException(\UnexpectedValueException::class);
		Parser::parse($text);
	}
}
