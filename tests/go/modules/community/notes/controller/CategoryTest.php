<?php
namespace go\modules\community\notes\controller;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\notes\model\Category as CategoryModel;
use go\modules\community\notes\model\Note as NoteModel;
use go\modules\community\notes\model\NoteBook as NoteBookModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Personal categories are only visible to their owner, categories of a note book to everybody who can read it and
 * global categories to everybody.
 */
class CategoryTest extends TestCase
{
	private static $authState;
	private static User $owner;
	private static User $other;

	/** Managed by the owner, the other user can write notes in it */
	private static NoteBookModel $shared;
	/** Only for the owner */
	private static NoteBookModel $private;
	/** Only for the other user */
	private static NoteBookModel $ofOther;

	private static CategoryModel $global;
	private static CategoryModel $personal;
	private static CategoryModel $ofShared;
	private static CategoryModel $ofPrivate;

	/** @var string[] Categories created by a test */
	private array $created = [];

	private static function createUser(): User
	{
		$name = uniqid('notecat');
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

	/**
	 * @param array<int, int> $acl Permission level per group ID
	 */
	private static function createNoteBook(string $name, array $acl): NoteBookModel
	{
		$noteBook = new NoteBookModel();
		$noteBook->name = uniqid($name);
		$noteBook->setAcl($acl);
		self::assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());
		return $noteBook;
	}

	private static function createCategory(string $name, ?string $noteBookId = null, bool $isGlobal = false): CategoryModel
	{
		$category = new CategoryModel();
		$category->name = $name;
		$category->setNoteBookId($noteBookId);
		$category->setIsGlobal($isGlobal);
		self::assertTrue($category->save(), $category->getValidationErrorsAsString());
		return $category;
	}

	private static function actAs(User $user): void
	{
		go()->setAuthState(new TemporaryState($user->id));
	}

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			self::$owner = self::createUser();
			self::$other = self::createUser();
			$ownerGroup = self::$owner->getPersonalGroup()->id;
			$otherGroup = self::$other->getPersonalGroup()->id;

			self::$shared = self::createNoteBook('shared', [$ownerGroup => Acl::LEVEL_MANAGE, $otherGroup => Acl::LEVEL_WRITE]);
			self::$private = self::createNoteBook('private', [$ownerGroup => Acl::LEVEL_MANAGE]);
			self::$ofOther = self::createNoteBook('other', [$otherGroup => Acl::LEVEL_MANAGE]);

			self::$global = self::createCategory('Global', null, true);
			self::$ofShared = self::createCategory('Of shared', self::$shared->id);
			self::$ofPrivate = self::createCategory('Of private', self::$private->id);

			self::actAs(self::$owner);
			self::$personal = self::createCategory('Personal');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach ([self::$global ?? null, self::$personal ?? null] as $category) {
			if (isset($category->id)) {
				CategoryModel::delete(['id' => $category->id]);
			}
		}
		foreach ([self::$shared ?? null, self::$private ?? null, self::$ofOther ?? null] as $noteBook) {
			if (isset($noteBook->id)) {
				NoteBookModel::delete(['id' => $noteBook->id]);
			}
		}
		foreach ([self::$owner ?? null, self::$other ?? null] as $user) {
			if (isset($user->id)) {
				User::delete(['id' => $user->id]);
			}
		}
		go()->setAuthState(self::$authState);
	}

	protected function tearDown(): void
	{
		foreach ($this->created as $id) {
			CategoryModel::delete(['id' => $id]);
		}
	}

	private function set(array $params): array
	{
		$result = (new Category())->set($params)->getArray();
		foreach ($result['created'] ?? [] as $created) {
			$this->created[] = $created['id'];
		}
		return $result;
	}

	/**
	 * @return string[]
	 */
	private function queryIds(array $filter = []): array
	{
		return (new Category())->query(['filter' => $filter])->getArray()['ids'];
	}

	public function testQueryAndGetReturnTheSameReadableCategories(): void
	{
		$all = [self::$global->id, self::$personal->id, self::$ofShared->id, self::$ofPrivate->id];

		$readable = [
			'owner' => $all,
			'other' => [self::$global->id, self::$ofShared->id]
		];

		foreach ($readable as $who => $expected) {
			self::actAs(self::$$who);

			$this->assertEqualsCanonicalizing($expected, array_intersect($this->queryIds(), $all), "query as $who");

			$result = (new Category())->get(['ids' => $all])->getArray();
			$this->assertEqualsCanonicalizing($expected, array_column($result['list'], 'id'), "get as $who");

			$result = (new Category())->get([])->getArray();
			$this->assertEqualsCanonicalizing($expected, array_intersect(array_column($result['list'], 'id'), $all), "get all as $who");
		}
	}

	public function testAdminDoesNotSeePersonalCategories(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$ids = $this->queryIds();
		$this->assertNotContains(self::$personal->id, $ids);
		$this->assertContains(self::$ofPrivate->id, $ids);
		$this->assertSame([self::$personal->id], (new Category())->get(['ids' => [self::$personal->id]])->getArray()['notFound']);
	}

	public function testFilters(): void
	{
		self::actAs(self::$owner);

		$mine = $this->queryIds(['mine' => true]);
		$this->assertContains(self::$global->id, $mine);
		$this->assertContains(self::$personal->id, $mine);
		$this->assertNotContains(self::$ofShared->id, $mine);

		$this->assertSame([self::$ofShared->id], $this->queryIds(['inNoteBooks' => [self::$shared->id]]));
		$this->assertSame([], $this->queryIds(['inNoteBooks' => []]));

		$panel = $this->queryIds(['operator' => 'OR', 'conditions' => [['mine' => true], ['inNoteBooks' => [self::$shared->id]]]]);
		$this->assertContains(self::$personal->id, $panel);
		$this->assertContains(self::$ofShared->id, $panel);
		$this->assertNotContains(self::$ofPrivate->id, $panel);
	}

	/**
	 * A note book ID in a filter may not give access to its categories
	 */
	public function testFilterDoesNotBypassPermissions(): void
	{
		self::actAs(self::$other);
		$this->assertSame([], $this->queryIds(['inNoteBooks' => [self::$private->id]]));
	}

	public function testUserCanManagePersonalCategory(): void
	{
		self::actAs(self::$other);

		$result = $this->set(['create' => ['c' => ['name' => 'Mine', 'color' => 'FF0000']]]);
		$id = $result['created']['c']['id'] ?? null;
		$this->assertNotNull($id, var_export($result, true));
		$this->assertEquals(self::$other->id, CategoryModel::findById($id)->getOwnerId());

		$this->assertArrayHasKey($id, $this->set(['update' => [$id => ['name' => 'Renamed']]])['updated'] ?? []);
		$this->assertContains($id, $this->set(['destroy' => [$id]])['destroyed'] ?? []);
	}

	public function testNormalUserCantCreateGlobalCategory(): void
	{
		self::actAs(self::$other);
		$result = $this->set(['create' => ['c' => ['name' => 'Everybody', 'isGlobal' => true]]]);
		$this->assertArrayHasKey('c', $result['notCreated'] ?? [], var_export($result, true));

		$this->assertArrayHasKey('c', $this->set(['create' => ['c' => ['name' => 'Mine', 'isGlobal' => false]]])['created'] ?? []);
	}

	public function testPersonalCategoryCantBeMadeGlobal(): void
	{
		self::actAs(self::$owner);
		$result = $this->set(['update' => [self::$personal->id => ['isGlobal' => true]]]);
		$this->assertArrayHasKey(self::$personal->id, $result['notUpdated'] ?? [], var_export($result, true));
		$this->assertEquals(self::$owner->id, CategoryModel::findById(self::$personal->id)->getOwnerId());
	}

	public function testOwnerIdIsNotWritable(): void
	{
		self::actAs(self::$owner);
		try {
			$this->set(['update' => [self::$personal->id => ['ownerId' => self::$other->id]]]);
		} catch (\Throwable $e) {
			// refusing the property is fine
		}
		$this->assertEquals(self::$owner->id, CategoryModel::findById(self::$personal->id)->getOwnerId());
	}

	public function testNoteBookCategoryNeedsManagePermission(): void
	{
		self::actAs(self::$other);
		foreach ([self::$shared, self::$private] as $noteBook) {
			$result = $this->set(['create' => ['c' => ['name' => 'No', 'noteBookId' => $noteBook->id]]]);
			$this->assertArrayHasKey('c', $result['notCreated'] ?? [], var_export($result, true));
		}

		self::actAs(self::$owner);
		$result = $this->set(['create' => ['c' => ['name' => 'Yes', 'noteBookId' => self::$shared->id]]]);
		$this->assertArrayHasKey('c', $result['created'] ?? [], var_export($result, true));
		$this->assertNull(CategoryModel::findById($result['created']['c']['id'])->getOwnerId());
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function categories(): array
	{
		return ['global' => ['global'], 'personal' => ['personal'], 'ofShared' => ['ofShared'], 'ofPrivate' => ['ofPrivate']];
	}

	/**
	 * The permission depends on properties that the client can send, so sending them may not give more permission
	 */
	#[DataProvider('categories')]
	public function testOtherUserCantTakeCategory(string $which): void
	{
		$category = self::$$which;
		self::actAs(self::$other);

		$changes = [
			['name' => 'hacked'],
			['name' => 'hacked', 'noteBookId' => self::$ofOther->id],
			['name' => 'hacked', 'noteBookId' => null],
			['name' => 'hacked', 'isGlobal' => false],
			['name' => 'hacked', 'isGlobal' => true]
		];
		foreach ($changes as $change) {
			$result = $this->set(['update' => [$category->id => $change]]);
			$this->assertArrayHasKey($category->id, $result['notUpdated'] ?? [], json_encode($change));
		}
		$result = $this->set(['destroy' => [$category->id]]);
		$this->assertArrayHasKey($category->id, $result['notDestroyed'] ?? []);

		$stored = CategoryModel::findById($category->id);
		$this->assertSame($category->name, $stored->name);
		$this->assertEquals($category->getNoteBookId(), $stored->getNoteBookId());
		$this->assertEquals($category->getOwnerId(), $stored->getOwnerId());
	}

	private function createNote(NoteBookModel $noteBook, array $categoryIds): NoteModel
	{
		$note = new NoteModel();
		$note->noteBookId = $noteBook->id;
		$note->name = 'Test';
		$note->content = 'Test';
		$note->categoryIds = $categoryIds;
		return $note;
	}

	public function testNoteCantUseUnreadableCategory(): void
	{
		self::actAs(self::$other);
		foreach ([self::$personal, self::$ofPrivate] as $category) {
			$note = $this->createNote(self::$shared, [$category->id]);
			$this->assertFalse($note->save());
			$this->assertArrayHasKey('categoryIds', $note->getValidationErrors());
		}
	}

	public function testOtherUserKeepsPersonalCategoryOnNote(): void
	{
		self::actAs(self::$owner);
		$note = $this->createNote(self::$shared, [self::$personal->id]);
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());

		self::actAs(self::$other);
		$note = NoteModel::findById($note->id);
		$note->categoryIds = [self::$personal->id, self::$global->id];
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());

		$note = NoteModel::findById($note->id);
		$this->assertEqualsCanonicalizing([self::$personal->id, self::$global->id], $note->categoryIds);
		$this->assertSame(['Global'], $note->categoryNames());
	}

	public function testMovingNoteRemovesCategoriesOfOldNoteBook(): void
	{
		self::actAs(self::$owner);
		$note = $this->createNote(self::$shared, [self::$ofShared->id, self::$personal->id]);
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());
		$this->assertCount(2, NoteModel::findById($note->id)->categoryIds);

		$note = NoteModel::findById($note->id);
		$note->noteBookId = self::$private->id;
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());
		$this->assertEquals([self::$personal->id], NoteModel::findById($note->id)->categoryIds);
	}

	public function testNotesFilterReturnsNoteOnce(): void
	{
		self::actAs(self::$owner);
		$ids = [self::$ofShared->id, self::$global->id];
		$note = $this->createNote(self::$shared, $ids);
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());
		$without = $this->createNote(self::$shared, []);
		$this->assertTrue($without->save(), $without->getValidationErrorsAsString());

		$found = (new Note())->query(['filter' => ['inCategories' => $ids]])->getArray()['ids'];
		$this->assertCount(1, array_keys($found, $note->id));
		$this->assertNotContains($without->id, $found);
	}

	public function testDeletingNoteBookDeletesItsCategories(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$noteBook = self::createNoteBook('temp', []);
		$category = self::createCategory('Temp', $noteBook->id);
		$this->assertTrue(NoteBookModel::delete(['id' => $noteBook->id]));
		$this->assertNull(CategoryModel::findById($category->id) ?: null);
	}
}
