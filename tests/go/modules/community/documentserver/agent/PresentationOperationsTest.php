<?php
namespace go\modules\community\documentserver\agent;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * In a presentation an AI assistant only reads and comments on slides
 */
class PresentationOperationsTest extends TestCase
{
	public function testNormalises(): void
	{
		$this->assertSame(
			[['type' => 'addComment', 'slide' => 2, 'text' => "Add\na chart"]],
			PresentationOperations::check([['type' => 'addComment', 'slide' => 2, 'text' => "Add\r\na chart", 'x' => 1]])
		);
	}

	public static function invalidProvider(): array
	{
		return [
			'empty' => [[]],
			'not a list' => [['type' => 'addComment', 'slide' => 0, 'text' => 'a']],
			'operation of a text document' => [[['type' => 'insertParagraphs', 'after' => 0, 'text' => 'a']]],
			'negative slide' => [[['type' => 'addComment', 'slide' => -1, 'text' => 'a']]],
			'slide as string' => [[['type' => 'addComment', 'slide' => '1', 'text' => 'a']]],
			'without text' => [[['type' => 'addComment', 'slide' => 0]]],
			'control character' => [[['type' => 'addComment', 'slide' => 0, 'text' => "a\x07"]]],
		];
	}

	#[DataProvider('invalidProvider')]
	public function testRejects(mixed $operations): void
	{
		$this->expectException(\InvalidArgumentException::class);
		PresentationOperations::check($operations);
	}
}
