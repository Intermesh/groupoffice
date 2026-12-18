<?php
namespace go\modules\community\documentserver\agent;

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

	/**
	 * The image itself is added by the server (Images::resolve()), never taken from the client
	 */
	public function testInsertImage(): void
	{
		$ops = Operations::check([
			['type' => 'insertImage', 'after' => -1, 'fileId' => '12', 'src' => 'http://internal.example.com/secret', 'widthEmu' => 1, 'heightEmu' => 1],
			['type' => 'insertImage', 'after' => 3, 'fileId' => 13, 'width' => 80, 'description' => 'A map'],
		]);

		$this->assertSame([
			['type' => 'insertImage', 'after' => -1, 'fileId' => 12, 'width' => null, 'description' => null],
			['type' => 'insertImage', 'after' => 3, 'fileId' => 13, 'width' => 80, 'description' => 'A map'],
		], $ops);
	}

	public function testTables(): void
	{
		$ops = Operations::check([
			['type' => 'insertTable', 'after' => -1, 'rows' => [['Name', "a\r\nb"], ['', '3']], 'header' => true],
			['type' => 'insertTable', 'after' => 2, 'rows' => [['x']]],
			['type' => 'insertTableRows', 'table' => 1, 'after' => -1, 'rows' => [['a', 'b']]],
			['type' => 'deleteTableRows', 'table' => 1, 'row' => 2],
			['type' => 'deleteTableRows', 'table' => 1, 'row' => 0, 'count' => 3],
			['type' => 'setTableCell', 'table' => 1, 'row' => 0, 'column' => 1, 'text' => 'x'],
			['type' => 'replaceText', 'paragraph' => 1, 'row' => 2, 'column' => 0, 'find' => 'a', 'replace' => 'b'],
			['type' => 'addComment', 'paragraph' => 1, 'row' => 0, 'column' => 3, 'text' => 'Why?'],
		]);

		$this->assertSame([
			['type' => 'insertTable', 'after' => -1, 'rows' => [['Name', "a\nb"], ['', '3']], 'header' => true],
			['type' => 'insertTable', 'after' => 2, 'rows' => [['x']], 'header' => false],
			['type' => 'insertTableRows', 'table' => 1, 'after' => -1, 'rows' => [['a', 'b']]],
			['type' => 'deleteTableRows', 'table' => 1, 'row' => 2, 'count' => 1],
			['type' => 'deleteTableRows', 'table' => 1, 'row' => 0, 'count' => 3],
			['type' => 'setTableCell', 'table' => 1, 'row' => 0, 'column' => 1, 'text' => 'x'],
			['type' => 'replaceText', 'paragraph' => 1, 'find' => 'a', 'replace' => 'b', 'row' => 2, 'column' => 0],
			['type' => 'addComment', 'paragraph' => 1, 'find' => null, 'text' => 'Why?', 'row' => 0, 'column' => 3],
		], $ops);
	}

	public function testParagraphsFormattingLinksAndReplies(): void
	{
		$ops = Operations::check([
			['type' => 'insertParagraphs', 'after' => 0, 'text' => "a\nb", 'style' => 'Heading 2', 'list' => 'numbered'],
			['type' => 'deleteParagraphs', 'paragraph' => 3],
			['type' => 'formatParagraphs', 'paragraph' => 1, 'count' => 2, 'style' => 'Quote'],
			['type' => 'formatText', 'paragraph' => 1, 'find' => 'x', 'bold' => true, 'italic' => false],
			['type' => 'formatText', 'paragraph' => 1, 'row' => 0, 'column' => 1, 'find' => 'x', 'strikeout' => true],
			['type' => 'addLink', 'paragraph' => 2, 'find' => 'site', 'url' => 'https://example.com/a?b=c'],
			['type' => 'addLink', 'paragraph' => 2, 'find' => 'mail', 'url' => 'mailto:info@example.com'],
			['type' => 'replyComment', 'comment' => '1584364171', 'text' => "Yes\nreally"],
			['type' => 'resolveComment', 'comment' => '12'],
			['type' => 'resolveComment', 'comment' => '12', 'solved' => false],
		]);

		$this->assertSame([
			['type' => 'insertParagraphs', 'after' => 0, 'text' => "a\nb", 'style' => 'Heading 2', 'list' => 'numbered'],
			['type' => 'deleteParagraphs', 'paragraph' => 3, 'count' => 1],
			['type' => 'formatParagraphs', 'paragraph' => 1, 'count' => 2, 'style' => 'Quote'],
			['type' => 'formatText', 'paragraph' => 1, 'find' => 'x', 'bold' => true, 'italic' => false],
			['type' => 'formatText', 'paragraph' => 1, 'find' => 'x', 'row' => 0, 'column' => 1, 'strikeout' => true],
			['type' => 'addLink', 'paragraph' => 2, 'find' => 'site', 'url' => 'https://example.com/a?b=c'],
			['type' => 'addLink', 'paragraph' => 2, 'find' => 'mail', 'url' => 'mailto:info@example.com'],
			['type' => 'replyComment', 'comment' => '1584364171', 'text' => "Yes\nreally"],
			['type' => 'resolveComment', 'comment' => '12', 'solved' => true],
			['type' => 'resolveComment', 'comment' => '12', 'solved' => false],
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
			'image without file' => [[['type' => 'insertImage', 'after' => 0]]],
			'image file not an ID' => [[['type' => 'insertImage', 'after' => 0, 'fileId' => '../12']]],
			'image file 0' => [[['type' => 'insertImage', 'after' => 0, 'fileId' => '0']]],
			'image too narrow' => [[['type' => 'insertImage', 'after' => 0, 'fileId' => '1', 'width' => Operations::MIN_IMAGE_WIDTH - 1]]],
			'image too wide' => [[['type' => 'insertImage', 'after' => 0, 'fileId' => '1', 'width' => Operations::MAX_IMAGE_WIDTH + 1]]],
			'image width as string' => [[['type' => 'insertImage', 'after' => 0, 'fileId' => '1', 'width' => '80']]],
			'image description with a line break' => [[['type' => 'insertImage', 'after' => 0, 'fileId' => '1', 'description' => "a\nb"]]],
			'image after below -1' => [[['type' => 'insertImage', 'after' => -2, 'fileId' => '1']]],
			'table without rows' => [[['type' => 'insertTable', 'after' => 0, 'rows' => []]]],
			'table rows not a list' => [[['type' => 'insertTable', 'after' => 0, 'rows' => ['a' => ['x']]]]],
			'table row not a list' => [[['type' => 'insertTable', 'after' => 0, 'rows' => ['x']]]],
			'table row without cells' => [[['type' => 'insertTable', 'after' => 0, 'rows' => [[]]]]],
			'table cell not text' => [[['type' => 'insertTable', 'after' => 0, 'rows' => [[1]]]]],
			'table cell with a control character' => [[['type' => 'insertTable', 'after' => 0, 'rows' => [["a\x07"]]]]],
			'table cell too long' => [[['type' => 'insertTable', 'after' => 0, 'rows' => [[str_repeat('a', Operations::MAX_CELL_LENGTH + 1)]]]]],
			'too many table rows' => [[['type' => 'insertTable', 'after' => 0, 'rows' => array_fill(0, Operations::MAX_TABLE_ROWS + 1, ['a'])]]],
			'too many table columns' => [[['type' => 'insertTable', 'after' => 0, 'rows' => [array_fill(0, Operations::MAX_TABLE_COLUMNS + 1, 'a')]]]],
			'table text too long' => [[['type' => 'insertTable', 'after' => 0, 'rows' => array_fill(0, 11, [str_repeat('a', Operations::MAX_CELL_LENGTH)])]]],
			'table header not a boolean' => [[['type' => 'insertTable', 'after' => 0, 'rows' => [['a']], 'header' => 'yes']]],
			'table rows without table' => [[['type' => 'insertTableRows', 'after' => 0, 'rows' => [['a']]]]],
			'table rows after below -1' => [[['type' => 'insertTableRows', 'table' => 0, 'after' => -2, 'rows' => [['a']]]]],
			'delete rows from -1' => [[['type' => 'deleteTableRows', 'table' => 0, 'row' => -1]]],
			'delete 0 rows' => [[['type' => 'deleteTableRows', 'table' => 0, 'row' => 0, 'count' => 0]]],
			'cell without column' => [[['type' => 'setTableCell', 'table' => 0, 'row' => 0, 'text' => 'a']]],
			'cell with empty text' => [[['type' => 'setTableCell', 'table' => 0, 'row' => 0, 'column' => 0, 'text' => '']]],
			'replace in a row without column' => [[['type' => 'replaceText', 'paragraph' => 0, 'row' => 0, 'find' => 'a', 'replace' => 'b']]],
			'comment in a column without row' => [[['type' => 'addComment', 'paragraph' => 0, 'column' => 0, 'text' => 'a']]],
			'unknown style' => [[['type' => 'insertParagraphs', 'after' => 0, 'text' => 'a', 'style' => 'Evil']]],
			'unknown list' => [[['type' => 'insertParagraphs', 'after' => 0, 'text' => 'a', 'list' => 'none']]],
			'format paragraphs without style' => [[['type' => 'formatParagraphs', 'paragraph' => 0]]],
			'format paragraphs as a list' => [[['type' => 'formatParagraphs', 'paragraph' => 0, 'list' => 'bullet']]],
			'delete 0 paragraphs' => [[['type' => 'deleteParagraphs', 'paragraph' => 0, 'count' => 0]]],
			'format text without format' => [[['type' => 'formatText', 'paragraph' => 0, 'find' => 'a']]],
			'format text not a boolean' => [[['type' => 'formatText', 'paragraph' => 0, 'find' => 'a', 'bold' => 1]]],
			'format text without find' => [[['type' => 'formatText', 'paragraph' => 0, 'bold' => true]]],
			'javascript link' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => 'javascript:alert(1)']]],
			'file link' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => 'file:///etc/passwd']]],
			'link without scheme' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => 'example.com']]],
			'link with a space' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => 'https://example.com/a b']]],
			'link with a line break' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => "https://example.com/\njavascript:x"]]],
			'mailto with a subject' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => 'mailto:a@example.com?subject=x']]],
			'link too long' => [[['type' => 'addLink', 'paragraph' => 0, 'find' => 'a', 'url' => 'https://example.com/' . str_repeat('a', Operations::MAX_URL_LENGTH)]]],
			'reply without comment' => [[['type' => 'replyComment', 'text' => 'a']]],
			'reply to a comment id with odd characters' => [[['type' => 'replyComment', 'comment' => '1"; x', 'text' => 'a']]],
			'reply to a comment number' => [[['type' => 'replyComment', 'comment' => 12, 'text' => 'a']]],
			'empty reply' => [[['type' => 'replyComment', 'comment' => '12', 'text' => '']]],
			'resolve not a boolean' => [[['type' => 'resolveComment', 'comment' => '12', 'solved' => 'yes']]],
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
		$this->assertTrue(Operations::changeContent([['type' => 'insertImage']]));
		$this->assertTrue(Operations::changeContent([['type' => 'deleteTableRows']]));
		$this->assertFalse(Operations::changeContent([['type' => 'replyComment'], ['type' => 'resolveComment'], ['type' => 'addComment']]));
		$this->assertTrue(Operations::changeContent([['type' => 'replyComment'], ['type' => 'addLink']]));
	}
}
