<?php
namespace go\modules\community\calendar\controller;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\calendar\model\Calendar as CalendarModel;
use PHPUnit\Framework\TestCase;

/**
 * A user with read permission may change their own settings of a calendar, like the color. The time zone is also a column
 * of the table with these settings, but it's a property of the calendar for everybody.
 */
class CalendarSharedPropertiesTest extends TestCase
{
	private static $authState;
	private static ?User $reader = null;
	private static ?CalendarModel $calendar = null;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$name = uniqid('calreader');
			self::$reader = new User();
			self::$reader->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			if (!self::$reader->save()) {
				throw new \Exception(self::$reader->getValidationErrorsAsString());
			}
			self::$calendar = new CalendarModel();
			self::$calendar->setValues(['name' => $name, 'timeZone' => 'Europe/Amsterdam']);
			self::$calendar->setAcl([self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
			if (!self::$calendar->save()) {
				throw new \Exception(self::$calendar->getValidationErrorsAsString());
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset(self::$calendar->id)) {
			CalendarModel::delete(['id' => self::$calendar->id]);
		}
		if (isset(self::$reader->id)) {
			User::delete(['id' => self::$reader->id]);
		}
		self::$calendar = self::$reader = null;
		go()->setAuthState(self::$authState);
	}

	private function update(array $values): array
	{
		go()->setAuthState(new TemporaryState(self::$reader->id));
		return (new Calendar())->set(['update' => [self::$calendar->id => $values]])->getArray();
	}

	public function testReaderCantChangeTheTimeZone(): void
	{
		foreach ([['timeZone' => 'Asia/Tokyo'], ['timeZone' => 'Asia/Tokyo', 'color' => '00FF00']] as $values) {
			$result = $this->update($values);
			$this->assertArrayHasKey(self::$calendar->id, $result['notUpdated'] ?? [], var_export($result, true));
		}
		$stored = go()->getDbConnection()->selectSingleValue('timeZone')->from('calendar_calendar')->where(['id' => self::$calendar->id])->single();
		$this->assertSame('Europe/Amsterdam', $stored);
	}

	public function testReaderCanChangeTheirOwnSettings(): void
	{
		$result = $this->update(['color' => '00FF00', 'isSubscribed' => true, 'syncToDevice' => true, 'includeInAvailability' => 'none']);
		$this->assertArrayHasKey(self::$calendar->id, $result['updated'] ?? [], var_export($result, true));
	}
}
