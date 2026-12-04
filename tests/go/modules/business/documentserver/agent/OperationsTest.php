<?php
namespace go\modules\business\documentserver\agent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Operations of AI assistants are data from outside: only known operations with valid values get to the editor
 */
class OperationsTest extends TestCase
{
	public function testNormalises(): void
	{
		$ops = Operations::check([
			['type' => 'replaceText', 'paragraph' => 2, 'find' => 'old', 'replace' => '', 'extra' => 'dropped'],
			['type' => 'insertParagraphs', 'after' => -1, 'text' => "one\r\ntwo\rthree"],
			['type' => 'addComment', 'paragraph' => 0, 'find' => '', 'text' => "Why?\tReally"],
		]);

		$this->assertSame([
			['type' => 'replaceText', 'paragraph' => 2, 'find' => 'old', 'replace' => ''],
			['type' => 'insertParagraphs', 'after' => -1, 'text' => "one\ntwo\nthree"],
			['type' => 'addComment', 'paragraph' => 0, 'find' => null, 'text' => "Why?\tReally"],
		], $ops);
	}

	public static function invalidProvider(): array
	{
		$long = str_repeat('a', Operations::MAX_TEXT_LENGTH + 1);
		return [
			'not a list' => [['type' => 'addComment']],
			'empty' => [[]],
			'string' => ['replaceText'],
			'too many' => [array_fill(0, Operations::MAX_OPERATIONS + 1, ['type' => 'addComment', 'paragraph' => 0, 'text' => 'x'])],
			'unknown type' => [[['type' => 'runMacro', 'code' => 'x']]],
			'no type' => [[['paragraph' => 0]]],
			'operation not an object' => [['addComment']],
			'negative paragraph' => [[['type' => 'replaceText', 'paragraph' => -1, 'find' => 'a', 'replace' => 'b']]],
			'paragraph as string' => [[['type' => 'replaceText', 'paragraph' => '1', 'find' => 'a', 'replace' => 'b']]],
			'after below -1' => [[['type' => 'insertParagraphs', 'after' => -2, 'text' => 'a']]],
			'empty find' => [[['type' => 'replaceText', 'paragraph' => 0, 'find' => '', 'replace' => 'b']]],
			'no replace' => [[['type' => 'replaceText', 'paragraph' => 0, 'find' => 'a']]],
			'find with a line break' => [[['type' => 'replaceText', 'paragraph' => 0, 'find' => "a\nb", 'replace' => 'b']]],
			'replace with a line break' => [[['type' => 'replaceText', 'paragraph' => 0, 'find' => 'a', 'replace' => "a\r\nb"]]],
			'find too long' => [[['type' => 'replaceText', 'paragraph' => 0, 'find' => str_repeat('a', Operations::MAX_FIND_LENGTH + 1), 'replace' => 'b']]],
			'text too long' => [[['type' => 'insertParagraphs', 'after' => 0, 'text' => $long]]],
			'empty text' => [[['type' => 'insertParagraphs', 'after' => 0, 'text' => '']]],
			'control character' => [[['type' => 'addComment', 'paragraph' => 0, 'text' => "a\x07b"]]],
			'invalid UTF-8' => [[['type' => 'addComment', 'paragraph' => 0, 'text' => "a\xC3\x28"]]],
			'second operation invalid' => [[['type' => 'addComment', 'paragraph' => 0, 'text' => 'ok'], ['type' => 'addComment', 'paragraph' => 0]]],
		];
	}

	#[DataProvider('invalidProvider')]
	public function testRejects(mixed $operations): void
	{
		$this->expectException(\InvalidArgumentException::class);
		Operations::check($operations);
	}

	public function testChangeContent(): void
	{
		$this->assertFalse(Operations::changeContent([['type' => 'addComment']]));
		$this->assertTrue(Operations::changeContent([['type' => 'addComment'], ['type' => 'replaceText']]));
		$this->assertTrue(Operations::changeContent([['type' => 'insertParagraphs']]));
	}
}
