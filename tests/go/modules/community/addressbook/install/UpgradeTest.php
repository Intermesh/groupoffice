<?php

namespace go\modules\community\addressbook\install;

use go\core\db\Query;
use PHPUnit\Framework\TestCase;

/**
 * Checks the upgrade of the 26.0 database in go260.sql, see tests/bootstrap.php.
 *
 * Run with tools/phpunit -m upgrade.
 */
class UpgradeTest extends TestCase
{
	protected function setUp(): void
	{
		if (TEST_INSTALL_DB !== INSTALL_UPGRADE) {
			$this->markTestSkipped("Only after the upgrade of the test database");
		}
	}

	/**
	 * The sync module drops sync_addressbook_user, so the address book has to copy it before that.
	 */
	public function testAddressBooksStillSyncToDevices(): void
	{
		// The rows of sync_addressbook_user are (addressBookId, userId, isDefault)
		$this->assertSame(1, preg_match('/^INSERT INTO `sync_addressbook_user` VALUES(.*?);$/ms', file_get_contents(TEST_UPGRADE_DUMP), $insert));
		preg_match_all('/\((\d+),(\d+),\d+\)/', $insert[1], $rows, PREG_SET_ORDER);
		$expected = array_map(fn($row) => $row[1] . '-' . $row[2], $rows);
		$userIds = array_column($rows, 2);
		$this->assertNotEmpty($expected);

		$actual = (new Query())
			->selectSingleValue("concat(addressBookId, '-', userId)")
			->from("addressbook_addressbook_user")
			->where('syncToDevice', '=', 1)
			->andWhere('userId', 'IN', $userIds)
			->all();

		sort($expected);
		sort($actual);
		$this->assertSame($expected, $actual);
	}
}
