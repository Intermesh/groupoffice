<?php

namespace go\core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class EnvironmentTest extends TestCase
{
	public static function sizes(): array
	{
		return [
			['64k', 65536],
			['256M', 268435456],
			['1G', 1073741824],
			['268435456', 268435456],
			['0', 0],
			['-1', -1],
		];
	}

	#[DataProvider('sizes')]
	public function testConfigToBytes(string $value, int $bytes)
	{
		$this->assertSame($bytes, Environment::configToBytes($value));
	}

	public function testSetMemoryLimitOnlyRaises()
	{
		$limit = ini_get('memory_limit');
		try {
			foreach ([['1G', '2G', '2G'], ['2G', '1G', '2G'], ['1073741824', '512M', '1073741824'], ['-1', '2G', '-1']] as [$current, $new, $expected]) {
				ini_set('memory_limit', $current);
				go()->getEnvironment()->setMemoryLimit($new);
				$this->assertSame($expected, ini_get('memory_limit'), "$current to $new");
			}
		} finally {
			ini_set('memory_limit', $limit);
		}
	}
}
