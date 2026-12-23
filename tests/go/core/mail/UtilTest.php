<?php

namespace go\core\mail;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class UtilTest extends TestCase
{
	public static function addresses(): array
	{
		return [
			'same' => ['john@example.com', 'john@example.com', true],
			'case' => ['John@Example.COM', 'john@example.com', true],
			'spaces around' => [' john@example.com ', 'john@example.com', true],
			'same with accent' => ['john@exämple.com', 'john@exämple.com', true],
			'accent in domain' => ['john@exämple.com', 'john@example.com', false],
			'accent in name' => ['jöhn@example.com', 'john@example.com', false],
			'full width letter' => ['john@ｅxample.com', 'john@example.com', false],
			'Kelvin sign' => ["\u{212A}arl@example.com", 'karl@example.com', false],
			'other' => ['john@example.com', 'jane@example.com', false],
			'null' => [null, null, false],
			'empty' => ['', ' ', false],
		];
	}

	#[DataProvider('addresses')]
	public function testIsSameAddress(?string $a, ?string $b, bool $expected): void
	{
		$this->assertSame($expected, Util::isSameAddress($a, $b));
		$this->assertSame($expected, Util::isSameAddress($b, $a));
	}
}
