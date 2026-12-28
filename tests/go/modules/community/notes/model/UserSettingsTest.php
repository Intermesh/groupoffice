<?php

namespace go\modules\community\notes\model;

use go\core\auth\TemporaryState;
use go\core\controller\User as UserController;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * The note books that a user syncs are set through the settings of the user. Only for a user that may be changed.
 */
class UserSettingsTest extends TestCase
{
	private static User $owner;
	private static User $other;
	private static NoteBook $noteBook;

	private $authState;

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		try {
			self::$owner = self::newUser();
			self::$other = self::newUser();

			go()->setAuthState(new TemporaryState(self::$owner->id));
			self::$noteBook = new NoteBook();
			self::$noteBook->name = uniqid('usersettings');
			self::assertTrue(self::$noteBook->save(), self::$noteBook->getValidationErrorsAsString());
		} catch (\Throwable $e) {
			go()->setAuthState($authState);
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			if (isset(self::$noteBook) && !self::$noteBook->isNew()) {
				NoteBook::delete(['id' => self::$noteBook->id]);
			}
			foreach (['owner', 'other'] as $name) {
				if (isset(self::$$name) && !self::$$name->isNew()) {
					// The note book that getDefaultNoteBookId() made for the user
					NoteBook::delete(['createdBy' => self::$$name->id]);
					User::delete(['id' => self::$$name->id]);
				}
			}
		} finally {
			go()->setAuthState($authState);
		}
	}

	private static function newUser(): User
	{
		$name = uniqid('notessettings');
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

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
	}

	/**
	 * @return string[]
	 */
	private function syncIds(): array
	{
		return array_map('strval', User::findById(self::$owner->id)->notesSettings->getSyncNoteBookIds()->all());
	}

	private function setSyncIds(int $asUserId, array $ids): array
	{
		go()->setAuthState(new TemporaryState($asUserId));
		return (new UserController())->set(['update' => [self::$owner->id => ['notesSettings' => ['syncNoteBookIds' => $ids]]]])->getArray();
	}

	public function testUserSetsOwnSyncNoteBooks(): void
	{
		$this->assertContains((string) self::$noteBook->id, $this->syncIds());

		$response = $this->setSyncIds(self::$owner->id, []);
		$this->assertArrayHasKey(self::$owner->id, $response['updated'] ?? [], var_export($response, true));
		$this->assertNotContains((string) self::$noteBook->id, $this->syncIds());

		$response = $this->setSyncIds(self::$owner->id, [self::$noteBook->id]);
		$this->assertArrayHasKey(self::$owner->id, $response['updated'] ?? [], var_export($response, true));
		$this->assertContains((string) self::$noteBook->id, $this->syncIds());
	}

	public function testListView(): void
	{
		$this->assertSame(UserSettings::VIEW_COMPACT, User::findById(self::$owner->id)->notesSettings->listView);

		go()->setAuthState(new TemporaryState(self::$owner->id));
		$set = fn(string $view) => (new UserController())->set(['update' => [self::$owner->id => ['notesSettings' => ['listView' => $view]]]])->getArray();

		$this->assertArrayHasKey(self::$owner->id, $set(UserSettings::VIEW_TABLE)['updated'] ?? []);
		$this->assertArrayHasKey(self::$owner->id, $set('cards')['notUpdated'] ?? []);
		$this->assertSame(UserSettings::VIEW_TABLE, User::findById(self::$owner->id)->notesSettings->listView);
	}

	/**
	 * The setter runs before the permission check of the update. It must not write anything yet.
	 */
	public function testAnotherUserCantChangeSyncNoteBooks(): void
	{
		$this->setSyncIds(self::$owner->id, [self::$noteBook->id]);
		$this->assertContains((string) self::$noteBook->id, $this->syncIds());

		$response = $this->setSyncIds(self::$other->id, []);
		$this->assertArrayHasKey(self::$owner->id, $response['notUpdated'] ?? [], var_export($response, true));
		$this->assertContains((string) self::$noteBook->id, $this->syncIds(), 'A refused update changed the note books that the user syncs');
	}
}
