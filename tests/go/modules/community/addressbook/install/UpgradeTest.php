<?php

namespace go\modules\community\addressbook\install;

use go\core\db\Query;
use PHPUnit\Framework\TestCase;

/**
 * Checks the upgrade of the 26.0 database in tests/upgradetest/go260.sql.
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
		// The rows of sync_addressbook_user in go260.sql
		$expected = [];
		for ($userId = 2; $userId <= 12; $userId++) {
			$expected[] = ($userId + 1) . '-' . $userId;
		}

		$actual = (new Query())
			->selectSingleValue("concat(addressBookId, '-', userId)")
			->from("addressbook_addressbook_user")
			->where('syncToDevice', '=', 1)
			->andWhere('userId', '>=', 2)
			->andWhere('userId', '<=', 12)
			->all();

		sort($expected);
		sort($actual);
		$this->assertSame($expected, $actual);
	}
}
