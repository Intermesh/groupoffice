<?php

namespace go\core\customfield;

use go\core\model\Field;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Options of a custom field come from the client and some are used in the SQL that creates the column. They may only
 * be used as numbers there.
 */
class FieldSqlTest extends TestCase
{
	private function sql(string $type, array $options): string
	{
		$field = new Field();
		$field->type = $type;
		$field->databaseName = 'fieldSqlTest';
		$field->setOptions($options);

		$method = new \ReflectionMethod($field->getDataType(), 'getFieldSQL');
		$method->setAccessible(true);
		return $method->invoke($field->getDataType());
	}

	/**
	 * @return array<string, array{string, array, string}>
	 */
	public static function options(): array
	{
		$injection = "10) NULL, ADD COLUMN injected INT -- ";
		return [
			'text' => ['Text', ['maxLength' => 50], "VARCHAR(50) NOT NULL DEFAULT ''"],
			'text default' => ['Text', [], "VARCHAR(190) NOT NULL DEFAULT ''"],
			'text long' => ['Text', ['maxLength' => 500], "VARCHAR(500) NOT NULL DEFAULT ''"],
			'text injection' => ['Text', ['maxLength' => $injection], "VARCHAR(10) NOT NULL DEFAULT ''"],
			'text no number' => ['Text', ['maxLength' => "x) NULL, ADD COLUMN injected INT -- "], "VARCHAR(190) NOT NULL DEFAULT ''"],
			'text negative' => ['Text', ['maxLength' => -1], "VARCHAR(190) NOT NULL DEFAULT ''"],
			'function' => ['FunctionField', ['numberDecimals' => 2], "decimal(19,4) DEFAULT NULL"],
			'function injection' => ['FunctionField', ['numberDecimals' => "2), ADD COLUMN injected INT -- "], "decimal(19,4) DEFAULT NULL"],
			'number injection' => ['Number', ['numberDecimals' => "2), ADD COLUMN injected INT -- "], "decimal(19,4) DEFAULT NULL"],
		];
	}

	#[DataProvider('options')]
	public function testOptionIsUsedAsNumber(string $type, array $options, string $expected): void
	{
		$this->assertSame($expected, $this->sql($type, $options));
	}
}
