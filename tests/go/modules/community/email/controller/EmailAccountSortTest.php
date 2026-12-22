<?php

namespace go\modules\community\email\controller;

use go\modules\community\email\AccountFixtureTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * The order of the accounts in the tree is a property of each user, which a reader of the account may set, and which
 * doesn't change the order of other users or the account itself.
 */
class EmailAccountSortTest extends TestCase
{
	use AccountFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		$this->tearDownAccount();
	}

	private function sortOrder(): ?int
	{
		$list = (new EmailAccount())->get(['ids' => [$this->account->id], 'properties' => ['sortOrder']])->getArray()['list'];
		$this->assertCount(1, $list);
		return $list[0]['sortOrder'];
	}

	public function testReaderSortsTheAccountForThemselves(): void
	{
		$this->actAs('reader');
		$this->assertNull($this->sortOrder());

		$result = (new EmailAccount())->set(['update' => [$this->account->id => ['sortOrder' => 3]]])->getArray();
		$this->assertArrayHasKey($this->account->id, $result['updated'], json_encode($result['notUpdated'] ?? null));
		$this->assertSame(3, $this->sortOrder());

		// other users keep their own order
		$this->actAs('owner');
		$this->assertNull($this->sortOrder());
	}

	public function testReaderCantChangeTheAccountWithTheOrder(): void
	{
		$this->actAs('reader');
		$result = (new EmailAccount())->set(['update' => [$this->account->id => ['sortOrder' => 1, 'host' => 'evil.example.com']]])->getArray();
		$this->assertArrayHasKey($this->account->id, $result['notUpdated']);

		$this->actAs('owner');
		$this->assertNull($this->sortOrder());
	}

	public function testStrangerCantSortTheAccount(): void
	{
		$this->actAs('stranger');
		$result = (new EmailAccount())->set(['update' => [$this->account->id => ['sortOrder' => 1]]])->getArray();
		$this->assertArrayHasKey($this->account->id, $result['notUpdated']);
	}
}
