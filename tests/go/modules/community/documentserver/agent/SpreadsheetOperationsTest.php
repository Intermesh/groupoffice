<?php
namespace go\modules\community\documentserver\agent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * In a spreadsheet an AI assistant only reads cells and comments on cells
 */
class SpreadsheetOperationsTest extends TestCase
{
	public function testNormalises(): void
	{
		$this->assertSame([
			['type' => 'addComment', 'sheet' => 'Budget 2026', 'cell' => 'AB12', 'text' => "Why?\nReally"],
			['type' => 'addComment', 'sheet' => null, 'cell' => 'C3', 'text' => 'x'],
		], SpreadsheetOperations::check([
			['type' => 'addComment', 'sheet' => 'Budget 2026', 'cell' => '$ab$12', 'text' => "Why?\r\nReally", 'extra' => 'dropped'],
			['type' => 'addComment', 'sheet' => '', 'cell' => 'C3', 'text' => 'x'],
		]));
	}

	public function testRead(): void
	{
		$this->assertSame([['type' => 'readCells', 'sheet' => null, 'range' => null, 'maxCells' => SpreadsheetOperations::MAX_READ_CELLS]], SpreadsheetOperations::read(null, null));
		$this->assertSame([['type' => 'readCells', 'sheet' => 'Notes', 'range' => 'A1:D20', 'maxCells' => SpreadsheetOperations::MAX_READ_CELLS]], SpreadsheetOperations::read('Notes', '$a$1:d20'));
		$this->assertSame('B3', SpreadsheetOperations::read(null, 'b3')[0]['range']);
	}

	public static function invalidProvider(): array
	{
		return [
			'empty' => [[]],
			'operation of a text document' => [[['type' => 'replaceText', 'paragraph' => 0, 'find' => 'a', 'replace' => 'b']]],
			'reply, which the editor can\'t save' => [[['type' => 'replyComment', 'cell' => 'A1', 'text' => 'a']]],
			'resolve' => [[['type' => 'resolveComment', 'cell' => 'A1']]],
			'without cell' => [[['type' => 'addComment', 'text' => 'a']]],
			'range as cell' => [[['type' => 'addComment', 'cell' => 'A1:B2', 'text' => 'a']]],
			'row 0' => [[['type' => 'addComment', 'cell' => 'A0', 'text' => 'a']]],
			'column too long' => [[['type' => 'addComment', 'cell' => 'ABCD1', 'text' => 'a']]],
			'cell with a formula' => [[['type' => 'addComment', 'cell' => '=A1', 'text' => 'a']]],
			'empty text' => [[['type' => 'addComment', 'cell' => 'A1', 'text' => '']]],
			'sheet name too long' => [[['type' => 'addComment', 'sheet' => str_repeat('s', SpreadsheetOperations::MAX_SHEET_LENGTH + 1), 'cell' => 'A1', 'text' => 'a']]],
			'sheet with a line break' => [[['type' => 'addComment', 'sheet' => "a\nb", 'cell' => 'A1', 'text' => 'a']]],
			'sheet not a string' => [[['type' => 'addComment', 'sheet' => 3, 'cell' => 'A1', 'text' => 'a']]],
		];
	}

	#[DataProvider('invalidProvider')]
	public function testRejects(mixed $operations): void
	{
		$this->expectException(\InvalidArgumentException::class);
		SpreadsheetOperations::check($operations);
	}

	public static function invalidRangeProvider(): array
	{
		return [
			'whole column' => ['A:A'],
			'formula' => ['=SUM(A1:A3)'],
			'three parts' => ['A1:B2:C3'],
			'other sheet' => ['Sheet2!A1'],
			'number' => [12],
		];
	}

	#[DataProvider('invalidRangeProvider')]
	public function testRejectsRange(mixed $range): void
	{
		$this->expectException(\InvalidArgumentException::class);
		SpreadsheetOperations::read(null, $range);
	}

	public function testCommentsDontChangeContent(): void
	{
		$this->assertFalse(Operations::changeContent(SpreadsheetOperations::check([['type' => 'addComment', 'cell' => 'A1', 'text' => 'a']])));
	}
}
