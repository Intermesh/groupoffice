<?php
namespace go\modules\business\finance\controller;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The status report has columns per item category, with the category name in the column alias. The name is typed
 * by a user and may not become SQL.
 */
class StatusReportTest extends TestCase
{
	/**
	 * @return array<string, array{string, string}>
	 */
	public static function names(): array
	{
		return [
			'plain' => ['Hours', 'Hours'],
			'space, dash and dot' => ['Extra work - 2.0', 'Extra_work___2_0'],
			'accents' => ['Uren détachering', 'Uren_détachering'],
			'comment instead of space' => ['x,(SELECT/**/password/**/FROM/**/core_user/**/LIMIT/**/1)AS/**/y', 'x__SELECT____password____FROM____core_user____LIMIT____1_AS____y'],
			'tab' => ["x,\tSLEEP(5)\tAS\ty", 'x__SLEEP_5__AS_y'],
			'backtick and quote' => ["a`b'c\"d", 'a_b_c_d'],
			'empty' => ['', 'category7'],
			'invalid UTF-8' => ["a\xffb", 'category7'],
		];
	}

	#[DataProvider('names')]
	public function testCategoryAliasIsSafeInSql(string $name, string $expected): void
	{
		$method = new \ReflectionMethod(StatusReport::class, 'categoryAlias');
		$method->setAccessible(true);

		$alias = $method->invoke(null, $name, 7);

		$this->assertSame($expected, $alias);
		$this->assertMatchesRegularExpression('/^[\p{L}\p{N}_]+$/u', $alias);
	}
}
