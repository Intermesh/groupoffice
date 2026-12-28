<?php
namespace go\modules\community\calendar\controller;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\calendar\model\Calendar as CalendarModel;
use go\modules\community\calendar\model\Category as CategoryModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The permission of a category depends on its calendar. A user may not get write permission on a category of
 * somebody else by sending the ID of their own calendar in the same update (GHSA-hq29-f9f5-c5h7).
 */
class CalendarCategoryTakeOverTest extends TestCase
{
	private static $authState;
	private static User $owner;
	private static User $other;
	private static CalendarModel $ownerCalendar;
	private static CalendarModel $otherCalendar;
	private static CategoryModel $global;
	private static CategoryModel $ofCalendar;

	private static function createUser(): User
	{
		$name = uniqid('calcat');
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
			self::$other = self::createUser();
			self::$ownerCalendar = CalendarModel::createDefault(self::$owner);
			self::$otherCalendar = CalendarModel::createDefault(self::$other);

			self::$global = new CategoryModel();
			self::$global->name = 'Global';
			self::$global->setOwnerId(null);
			self::assertTrue(self::$global->save(), self::$global->getValidationErrorsAsString());

			self::$ofCalendar = new CategoryModel();
			self::$ofCalendar->name = 'Of calendar';
			self::$ofCalendar->setOwnerId(self::$owner->id);
			self::$ofCalendar->calendarId = (string) self::$ownerCalendar->id;
			self::assertTrue(self::$ofCalendar->save(), self::$ofCalendar->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach ([self::$global ?? null, self::$ofCalendar ?? null] as $category) {
			if (isset($category->id)) {
				CategoryModel::delete(['id' => $category->id]);
			}
		}
		foreach ([self::$ownerCalendar ?? null, self::$otherCalendar ?? null] as $calendar) {
			if (isset($calendar->id)) {
				CalendarModel::delete(['id' => $calendar->id]);
			}
		}
		foreach ([self::$owner ?? null, self::$other ?? null] as $user) {
			if (isset($user->id)) {
				User::delete(['id' => $user->id]);
			}
		}
		go()->setAuthState(self::$authState);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function categories(): array
	{
		return ['global' => ['global'], 'of calendar' => ['ofCalendar']];
	}

	#[DataProvider('categories')]
	public function testOtherUserCantTakeCategory(string $which): void
	{
		$category = self::$$which;
		go()->setAuthState(new TemporaryState(self::$other->id));

		$result = (new Category())->set(['update' => [$category->id => ['name' => 'hacked']]])->getArray();
		$this->assertArrayHasKey($category->id, $result['notUpdated'] ?? [], "Rename without calendar");

		$result = (new Category())->set(['update' => [$category->id => [
			'name' => 'hacked',
			'calendarId' => (string) self::$otherCalendar->id
		]]])->getArray();
		$this->assertArrayHasKey($category->id, $result['notUpdated'] ?? [], var_export($result, true));

		$stored = CategoryModel::findById($category->id);
		$this->assertSame($category->name, $stored->name);
		$this->assertEquals($category->calendarId, $stored->calendarId);
	}

	public function testOwnerCanChangeCategoryOfOwnCalendar(): void
	{
		go()->setAuthState(new TemporaryState(self::$owner->id));

		$result = (new Category())->set(['update' => [self::$ofCalendar->id => ['name' => 'Of calendar']]])->getArray();

		$this->assertArrayHasKey(self::$ofCalendar->id, $result['updated'] ?? [], var_export($result, true));
	}

	/** @return array{bool, bool} Is it in the list, and can it be read by ID */
	private function visible(User $user, CategoryModel $category): array
	{
		go()->setAuthState(new TemporaryState($user->id));
		// Permission levels are cached for the request, but the test changes them
		(new \ReflectionProperty(\go\core\model\Acl::class, 'permissionLevelCache'))->setValue(null, []);
		(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);
		$filter = ['operator' => 'OR', 'conditions' => [['inCalendars' => []], ['inCalendars' => [$category->calendarId ?? 0]], ['mine' => true]]];
		$all = array_map('strval', array_column((new Category())->get([])['list'], 'id'));
		$listed = in_array((string) $category->id, $all, true);
		$this->assertSame($listed, in_array((string) $category->id, array_map('strval', (new Category())->query(['filter' => $filter, 'limit' => 1000])['ids']), true));

		return [$listed, count((new Category())->get(['ids' => [$category->id]])['list']) === 1];
	}

	private function shareCalendar(?int $level): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$calendar = CalendarModel::findById(self::$ownerCalendar->id);
		$calendar->setAcl([
			\go\core\model\Group::ID_INTERNAL => null,
			self::$owner->getPersonalGroup()->id => \go\core\model\Acl::LEVEL_MANAGE,
			self::$other->getPersonalGroup()->id => $level
		]);
		$this->assertTrue($calendar->save(), $calendar->getValidationErrorsAsString());
	}

	/**
	 * A personal category is only visible for others on an event that they can read. Private events hide it.
	 */
	public function testOthersSeePersonalCategoryOnlyOnSharedEvent(): void
	{
		go()->setAuthState(new TemporaryState(self::$owner->id));
		$personal = new CategoryModel();
		$personal->name = 'Personal';
		$this->assertTrue($personal->save(), $personal->getValidationErrorsAsString());
		$this->assertEquals(self::$owner->id, $personal->getOwnerId());

		$event = new \go\modules\community\calendar\model\CalendarEvent();
		$event->setValues([
			'calendarId' => self::$ownerCalendar->id, 'title' => 'Category', 'start' => '2030-01-02T10:00:00', 'duration' => 'PT1H',
			'timeZone' => 'Europe/Amsterdam', 'privacy' => 'private', 'categoryIds' => [$personal->id]
		]);
		$this->assertTrue($event->save(), $event->getValidationErrorsAsString());

		try {
			$this->shareCalendar(null);
			$this->assertSame([false, false], $this->visible(self::$other, $personal));
			$this->assertSame([false, false], $this->visible(self::$other, self::$ofCalendar));

			$this->shareCalendar(\go\core\model\Acl::LEVEL_READ);
			$this->assertSame([true, true], $this->visible(self::$other, self::$ofCalendar));
			$this->assertSame([true, true], $this->visible(self::$other, self::$global));
			$this->assertSame([false, false], $this->visible(self::$other, $personal), 'private event');

			go()->setAuthState(new TemporaryState(self::$owner->id));
			$event = $event::findById($event->id);
			$event->privacy = 'public';
			$this->assertTrue($event->save(), $event->getValidationErrorsAsString());
			$this->assertSame([false, true], $this->visible(self::$other, $personal));
		} finally {
			$this->shareCalendar(null);
			$event::delete(['id' => $event->id]);
			CategoryModel::delete(['id' => $personal->id]);
		}
	}
}
