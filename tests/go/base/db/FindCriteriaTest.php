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
}
