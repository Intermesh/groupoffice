<?php
namespace go\modules\community\calendar\controller;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\calendar\model\Calendar as CalendarModel;
use PHPUnit\Framework\TestCase;

/**
 * The owner of a calendar sees the private events in it. A user who may only write in a shared calendar may not make
 * themselves its owner.
 */
class CalendarOwnerTest extends TestCase
{
	private static $authState;
	private static User $owner;
	private static User $writer;
	private static User $manager;
	private static CalendarModel $calendar;

	private static function createUser(): User
	{
		$name = uniqid('calowner');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			self::$owner = self::createUser();
			self::$writer = self::createUser();
			self::$manager = self::createUser();

			self::$calendar = CalendarModel::createDefault(self::$owner);
			self::$calendar->setAcl([
				Group::ID_ADMINS => Acl::LEVEL_MANAGE,
				self::$owner->getPersonalGroup()->id => Acl::LEVEL_MANAGE,
				self::$manager->getPersonalGroup()->id => Acl::LEVEL_MANAGE,
				self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE
			]);
			self::assertTrue(self::$calendar->save(), self::$calendar->getValidationErrorsAsString());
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
		foreach ([self::$owner ?? null, self::$writer ?? null, self::$manager ?? null] as $user) {
			if (isset($user->id)) {
				User::delete(['id' => $user->id]);
			}
		}
		go()->setAuthState(self::$authState);
	}

	private function storedOwnerId(): int
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		return (int) CalendarModel::findById(self::$calendar->id)->getOwnerId();
	}

	public function testWriterCantBecomeOwner(): void
	{
		go()->setAuthState(new TemporaryState(self::$writer->id));

		$result = (new Calendar())->set(['update' => [self::$calendar->id => ['ownerId' => self::$writer->id]]])->getArray();

		$this->assertArrayHasKey(self::$calendar->id, $result['notUpdated'] ?? [], var_export($result, true));
		$this->assertSame((int) self::$owner->id, $this->storedOwnerId());
	}

	public function testWriterCanStillChangeTheCalendar(): void
	{
		go()->setAuthState(new TemporaryState(self::$writer->id));

		$result = (new Calendar())->set(['update' => [self::$calendar->id => [
			'color' => '00FF00',
			'ownerId' => self::$owner->id
		]]])->getArray();

		$this->assertArrayHasKey(self::$calendar->id, $result['updated'] ?? [], var_export($result, true));
	}

	public function testManagerCanChangeOwner(): void
	{
		go()->setAuthState(new TemporaryState(self::$manager->id));

		$result = (new Calendar())->set(['update' => [self::$calendar->id => ['ownerId' => self::$manager->id]]])->getArray();

		$this->assertArrayHasKey(self::$calendar->id, $result['updated'] ?? [], var_export($result, true));
		$this->assertSame((int) self::$manager->id, $this->storedOwnerId());

		$calendar = CalendarModel::findById(self::$calendar->id);
		$calendar->setOwnerId(self::$owner->id);
		$this->assertTrue($calendar->save());
	}
}
