<?php

namespace go\core\imap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MailboxChangesTest extends TestCase
{
	public static function vanished(): array
	{
		return [
			// with QRESYNC and without known UIDs, a server may report everything below UIDNEXT
			'huge range' => ['1:4000000000', [3, 7, 4000000001], [3, 7]],
			'list and ranges' => ['41,43:116', [40, 41, 42, 43, 100, 117], [41, 43, 100]],
			'unsorted and overlapping' => ['50:60,1:100,5', [5, 55, 99, 101], [5, 55, 99]],
			'reversed range' => ['10:5', [4, 5, 10, 11], [5, 10]],
			'nothing vanished' => ['', [1, 2], []],
			'no UIDs' => ['1:10', [], []],
		];
	}

	#[DataProvider('vanished')]
	public function testVanishedUidsIn(string $vanished, array $uids, array $expected): void
	{
		$changes = new MailboxChanges(false, 1, 2, [], $vanished);
		$this->assertSame($expected, $changes->getVanishedUidsIn($uids));
	}

	public function testVanishedUidsInIsNullWhenUnknown(): void
	{
		$this->assertNull((new MailboxChanges(false, 1, 2))->getVanishedUidsIn([1]));
	}
}
