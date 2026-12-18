<?php

namespace go\core\controller;

use go\core\jmap\Response;
use go\core\jmap\Router;
use PHPUnit\Framework\TestCase;

class LinkTest extends TestCase
{
	private function call(string $method, array $params): array
	{
		ob_start();
		(new Router())->run([[$method, $params, 'c1']], false);
		ob_end_clean();

		$responses = Response::get()->getData();
		return end($responses);
	}

	/**
	 * A string ID like "Task-1-Contact-2" with the wrong number of parts caused "Undefined array key 3" #38444
	 */
	public function testDestroyWithMalformedStringId(): void
	{
		$ids = ['Task-1', 'Foo-1-Bar-2', 'Contact-a-Contact-b'];
		$warnings = [];
		set_error_handler(function (int $errno, string $errstr) use (&$warnings) {
			$warnings[] = $errstr;
			return true;
		}, E_WARNING);
		try {
			$response = $this->call('Link/set', ['destroy' => $ids]);
		} finally {
			restore_error_handler();
		}

		$this->assertSame([], $warnings);
		$this->assertSame('Link/set', $response[0], json_encode($response));
		$this->assertEqualsCanonicalizing($ids, array_keys($response[1]['notDestroyed']));
		foreach ($response[1]['notDestroyed'] as $error) {
			$this->assertSame('notFound', $error['type']);
		}
	}

	/**
	 * The "Name" columns of the link grids sort on "to" and "name", which aren't columns #38444
	 */
	public function testSortOnName(): void
	{
		foreach (['to', 'name', 'toName'] as $property) {
			$response = $this->call('Link/query', ['sort' => [['property' => $property]], 'limit' => 5]);
			$this->assertSame('Link/query', $response[0], $property . ': ' . json_encode($response));
		}
	}
}
