<?php

namespace go\core\cron;

use go\core\model\CronJobSchedule;
use PHPUnit\Framework\TestCase;

class CalculateDiskUsageTest extends TestCase
{
	public function testSavesTheUsage(): void
	{
		$settings = go()->getSettings();
		$settings->databaseUsage = 0;
		$settings->fileStorageUsage = 0;
		$settings->save();

		(new CalculateDiskUsage())->run(new CronJobSchedule());

		// Read back what was saved
		$saved = go()->getDbConnection()
			->selectSingleValue("value")
			->from("core_setting")
			->where(["moduleId" => 1, "name" => "databaseUsage"])
			->single();

		$this->assertGreaterThan(0, (int) $saved);
		$this->assertGreaterThanOrEqual(0, $settings->fileStorageUsage);
		$this->assertGreaterThanOrEqual(0, $settings->mailboxUsage);
	}
}
