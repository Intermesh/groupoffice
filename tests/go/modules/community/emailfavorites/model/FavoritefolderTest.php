<?php

namespace go\modules\community\emailfavorites\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\emailfavorites\Module;
use PHPUnit\Framework\TestCase;

/**
 * Favorite folders belong to a user. Other users may not see their id's.
 */
class FavoritefolderTest extends TestCase
{
	private $authState;
	private User $other;
	private array $ids = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (!go()->getModule('community', 'emailfavorites')) {
			$this->assertNotFalse(Module::get()->install(), 'Could not install emailfavorites module');
		}

		$name = uniqid('favorites');
		$this->other = new User();
		$this->other->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com']);
		$this->assertTrue($this->other->save(), $this->other->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('em_folders_favorites', ['id' => $this->ids])->execute();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		User::delete(['id' => $this->other->id]);
		go()->setAuthState($this->authState);
	}

	private function createFor(int $userId): string
	{
		go()->setAuthState(new TemporaryState($userId));
		$folder = new Favoritefolder();
		$folder->setValues(['userId' => $userId, 'account_id' => 1, 'mailbox' => 'INBOX', 'name' => 'Inbox']);
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		\go\core\orm\EntityType::push();
		return $this->ids[] = $folder->id();
	}

	public function testQueryDoesNotReturnFavoritesOfOthers(): void
	{
		$admins = $this->createFor(User::ID_SUPER_ADMIN);
		$own = $this->createFor($this->other->id);

		$ids = array_map('strval', Favoritefolder::find(['id'])->selectSingleValue('eff.id')->filter(['permissionLevel' => \go\core\model\Acl::LEVEL_READ])->all());
		$this->assertContains((string) $own, $ids);
		$this->assertNotContains((string) $admins, $ids);
	}

	public function testChangesDoNotReturnFavoritesOfOthers(): void
	{
		go()->setAuthState(new TemporaryState($this->other->id));
		$state = Favoritefolder::getState();

		$admins = $this->createFor(User::ID_SUPER_ADMIN);
		$own = $this->createFor($this->other->id);

		$changed = array_map('strval', Favoritefolder::getChanges($state, 100)['changed']);
		$this->assertContains((string) $own, $changed);
		$this->assertNotContains((string) $admins, $changed);
	}

	public function testChangesReturnDeletedFavorites(): void
	{
		$own = $this->createFor($this->other->id);
		$state = Favoritefolder::getState();
		Favoritefolder::delete(['id' => $own]);
		\go\core\orm\EntityType::push();

		$this->assertContains((string) $own, array_map('strval', Favoritefolder::getChanges($state, 100)['removed']));
	}
}
