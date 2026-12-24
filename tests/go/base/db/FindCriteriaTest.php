<?php
namespace go\base\db;

use GO\Base\Db\FindCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The ids and the name of a temporary table can come from the request, see {@see \GO\Base\Component\MultiSelectGrid}.
 * They are put in SQL that is not prepared, so they may only be numbers and a simple name.
 */
class FindCriteriaTest extends TestCase
{
	private function ids(string $table): array
	{
		return array_map('intval', \GO::getDbConnection()->query("SELECT id FROM `$table` ORDER BY id")->fetchAll(\PDO::FETCH_COLUMN));
	}

	public function testOnlyNumbersAreInserted(): void
	{
		FindCriteria::newInstance()->addInTemporaryTableCondition('ms_phpunit-ids', 'id', [
			'3',
			2,
			'2',
			'-1',
			'1),(99',
			'1); DROP TABLE core_user; --',
			'5 OR 1=1',
			'abc',
			['7'],
			null
		]);

		$this->assertSame([-1, 2, 3], $this->ids('ms_phpunit-ids'));
	}

	public function testOnlyInvalidIdsGiveEmptyTable(): void
	{
		FindCriteria::newInstance()->addInTemporaryTableCondition('ms_phpunit-empty', 'id', ['1) OR (1=1', 'x']);

		$this->assertSame([], $this->ids('ms_phpunit-empty'));
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function invalidTableNames(): array
	{
		return [
			'backtick' => ['ms_1` (id int); DROP TABLE core_user; -- '],
			'space' => ['ms_1 order_statuses'],
			'quote' => ["ms_'"],
			'empty' => [''],
			'array' => [['ms_books']],
		];
	}

	#[DataProvider('invalidTableNames')]
	public function testInvalidTableNameIsRefused(mixed $tableName): void
	{
		$this->expectException(\InvalidArgumentException::class);
		FindCriteria::newInstance()->addInTemporaryTableCondition($tableName, 'id', [1, 2]);
	}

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
