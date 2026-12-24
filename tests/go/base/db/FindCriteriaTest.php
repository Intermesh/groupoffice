<?php
namespace go\base\db;

use GO\Base\Db\FindCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Column names and table aliases are put between backticks in the SQL. They can come from the request, so a name
 * with a backtick in it must be refused.
 */
class FindCriteriaTest extends TestCase
{
	/**
	 * @return array<string, array{string, string}>
	 */
	public static function injectedNames(): array
	{
		return [
			'field' => ['id` = 1 OR `t`.`id', 't'],
			'field with comment' => ['id` IS NOT NULL -- ', 't'],
			'alias' => ['id', 't` JOIN core_user u ON 1 WHERE `t'],
			'empty field' => ['', 't'],
		];
	}

	/**
	 * Column names can come from the request, like the columns to find existing items with in an import
	 */
	#[DataProvider('injectedNames')]
	public function testNameWithBacktickIsRefused(string $field, string $alias): void
	{
		foreach ([
			fn() => FindCriteria::newInstance()->addCondition($field, 1, '=', $alias),
			fn() => FindCriteria::newInstance()->addInCondition($field, [1], $alias),
			fn() => FindCriteria::newInstance()->addMatchCondition($field, 'x', $alias),
			fn() => FindCriteria::newInstance()->addInTemporaryTableCondition('ms_phpunit-names', $field, [1], $alias),
		] as $add) {
			try {
				$add();
				$this->fail("The name was accepted");
			} catch (\InvalidArgumentException $e) {
				$this->assertSame("Invalid column name or table alias", $e->getMessage());
			}
		}
	}

	public function testFindByAttributesRefusesInjectedColumn(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		\GO\Base\Model\User::model()->findSingleByAttributes(['id` > 0 OR `t`.`username' => 'nobody']);
	}

	public function testNormalNamesWork(): void
	{
		$user = \GO\Base\Model\User::model()->findSingleByAttributes(['id' => 1]);
		$this->assertEquals(1, $user->id);

		$criteria = FindCriteria::newInstance()->addCondition('id', 1)->addInCondition('id', [1, 2]);
		$this->assertStringContainsString('`t`.`id` =', $criteria->getCondition());
	}
}
