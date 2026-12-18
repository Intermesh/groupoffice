<?php
namespace go\modules\community\documentserver\model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Guests and agents get editor user ids that can never be taken for a GroupOffice user
 */
class AuthorTest extends TestCase
{
	public function testIdsHaveTheirKind(): void
	{
		$this->assertSame(Author::KIND_USER, Author::kind(Author::user(12)));
		$this->assertSame(Author::KIND_AGENT, Author::kind(Author::agent(3, 12)));
		$this->assertSame(Author::KIND_GUEST, Author::kind(Author::guest(7)));
	}

	public static function ids(): array
	{
		return [
			'user' => ['12', Author::KIND_USER, 12],
			'agent' => ['agent-3-12', Author::KIND_AGENT, 12],
			'guest' => ['guest-7', Author::KIND_GUEST, null],
			'leading zero' => ['012', null, null],
			'guest with user id' => ['guest-7-12', null, null],
			'agent without user' => ['agent-3', null, null],
			'other prefix' => ['uid-Claude', null, null],
			'empty' => ['', null, null],
			'number in name' => ['12 ', null, null],
		];
	}

	#[DataProvider('ids')]
	public function testKindAndUser(string $id, ?string $kind, ?int $userId): void
	{
		$this->assertSame($kind, Author::kind($id));
		$this->assertSame($userId, Author::userId($id));
	}
}
