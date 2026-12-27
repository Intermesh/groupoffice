<?php
namespace go\modules\community\history\controller;

use PHPUnit\Framework\TestCase;

/**
 * The history is only written by the server. A log entry has the permissions of the item it's about, so with
 * LogEntry/set a user who may change an item could change or delete its history.
 */
class LogEntryTest extends TestCase
{
	public function testClientsCantChangeTheHistory(): void
	{
		$this->assertFalse(method_exists(LogEntry::class, 'set'), "LogEntry/set may not exist");
		$this->assertTrue(method_exists(LogEntry::class, 'get'));
		$this->assertTrue(method_exists(LogEntry::class, 'query'));
	}
}
