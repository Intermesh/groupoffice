<?php

namespace GO\Base\Cron;

use PHPUnit\Framework\TestCase;

class CronJobTest extends TestCase
{
	/**
	 * An upgrade saves "Calculate disk usage" while the PHP time zone is UTC. The next run must still be at 01:01 in the
	 * system time zone and not an hour later #38392
	 */
	public function testNextRunUsesSystemTimeZone(): void
	{
		$settings = go()->getSettings();
		$oldTimezone = $settings->defaultTimezone;
		$settings->defaultTimezone = "Europe/Amsterdam";
		$settings->save();

		$oldPhpTimezone = date_default_timezone_get();
		date_default_timezone_set("UTC");

		$cron = new CronJob();
		$cron->name = 'Test next run time zone';
		$cron->job = 'GO\Base\Cron\CalculateDiskUsage';
		$cron->active = false;
		$cron->minutes = '1';
		$cron->hours = '1';
		$cron->monthdays = '*';
		$cron->months = '*';
		$cron->weekdays = '*';

		try {
			$this->assertTrue($cron->save());

			$nextRun = new \DateTime('@' . $cron->nextrun);
			$nextRun->setTimezone(new \DateTimeZone("Europe/Amsterdam"));
			$this->assertEquals("01:01", $nextRun->format("H:i"));
		} finally {
			$cron->delete();
			date_default_timezone_set($oldPhpTimezone);
			$settings->defaultTimezone = $oldTimezone;
			$settings->save();
		}
	}
}
