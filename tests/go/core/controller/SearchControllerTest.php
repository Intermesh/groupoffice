<?php
namespace go\core\controller;

use PHPUnit\Framework\TestCase;

/**
 * The search index is only written by the server. A search record has the permissions of the item it's about, so
 * with Search/set a user who may change an item could change or delete its search record.
 */
class SearchControllerTest extends TestCase
{
	public function testClientsCantChangeTheSearchIndex(): void
	{
		$this->assertFalse(method_exists(Search::class, 'set'), "Search/set may not exist");
		$this->assertTrue(method_exists(Search::class, 'get'));
		$this->assertTrue(method_exists(Search::class, 'query'));
	}
}
