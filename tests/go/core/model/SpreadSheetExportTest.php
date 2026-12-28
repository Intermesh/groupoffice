<?php
namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\controller\SpreadSheetExport as SpreadSheetExportController;
use PHPUnit\Framework\TestCase;

/**
 * Saved spreadsheet exports belong to a user. Other users can't see them, change them or create them for others.
 */
class SpreadSheetExportTest extends TestCase
{
	private $authState;
	private User $owner;
	private User $other;
	private SpreadSheetExport $export;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->owner = $this->newUser();
		$this->other = $this->newUser();

		go()->setAuthState(new TemporaryState($this->owner->id));
		$this->export = new SpreadSheetExport();
		$this->export->setValues([
			'userId' => $this->owner->id,
			'name' => 'Test export',
			'entity' => 'User',
			'columns' => ['id', 'displayName']
		]);
		$this->assertTrue($this->export->save(), var_export($this->export->getValidationErrors(), true));
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		SpreadSheetExport::delete(['id' => $this->export->id]);
		User::delete(['id' => [$this->owner->id, $this->other->id]]);
		go()->setAuthState($this->authState);
	}

	private function newUser(): User
	{
		$name = uniqid('export');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		return $user;
	}

	public function testOwnerMayManage()
	{
		go()->setAuthState(new TemporaryState($this->owner->id));
		$this->assertSame(Acl::LEVEL_MANAGE, SpreadSheetExport::findById($this->export->id)->getPermissionLevel());
	}

	public function testOtherUserCantRead()
	{
		go()->setAuthState(new TemporaryState($this->other->id));
		$export = SpreadSheetExport::findById($this->export->id);
		$this->assertSame(0, $export->getPermissionLevel());

		$this->assertNotContains($this->export->id, $this->queryIds());
		$this->assertSame([], (new SpreadSheetExportController())->get(['ids' => [$this->export->id]])['list']);

		go()->setAuthState(new TemporaryState($this->owner->id));
		$this->assertEquals([$this->export->id], $this->queryIds());
	}

	private function queryIds(): array
	{
		return (new SpreadSheetExportController())->query(['filter' => []])['ids'];
	}

	public function testUserCannotCreateExportForOthers()
	{
		go()->setAuthState(new TemporaryState($this->other->id));
		$export = new SpreadSheetExport();
		$export->setValues(['userId' => $this->owner->id, 'name' => 'Not mine', 'entity' => 'User']);
		$this->assertFalse($export->hasPermissionLevel(Acl::LEVEL_CREATE));
	}

	public function testUserCannotTakeOverExport()
	{
		go()->setAuthState(new TemporaryState($this->other->id));
		$export = SpreadSheetExport::findById($this->export->id);
		$export->userId = $this->other->id;
		$this->assertFalse($export->hasPermissionLevel(Acl::LEVEL_WRITE));
	}

	/**
	 * Send a change through the API
	 *
	 * @return SpreadSheetExport|null The export as it's stored afterwards
	 */
	private function set(User $actingUser, array $params): ?SpreadSheetExport
	{
		go()->setAuthState(new TemporaryState($actingUser->id));
		(new SpreadSheetExportController())->set($params);
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		return SpreadSheetExport::findById($this->export->id);
	}

	/**
	 * The controller compared the user with the owner sent by the client
	 */
	public function testOtherUserCannotTakeOverExportWithTheApi()
	{
		$export = $this->set($this->other, ['update' => [$this->export->id => ['userId' => $this->other->id, 'name' => 'Mine']]]);
		$this->assertEquals($this->owner->id, $export->userId);
		$this->assertSame('Test export', $export->name);
	}

	public function testOtherUserCannotChangeOrDeleteWithTheApi()
	{
		$export = $this->set($this->other, ['update' => [$this->export->id => ['name' => 'Changed']]]);
		$this->assertSame('Test export', $export->name);
		$this->assertNotNull($this->set($this->other, ['destroy' => [$this->export->id]]));
	}

	public function testOwnerCannotGiveExportToAnotherUserWithTheApi()
	{
		$export = $this->set($this->owner, ['update' => [$this->export->id => ['userId' => $this->other->id]]]);
		$this->assertEquals($this->owner->id, $export->userId);
	}

	public function testOwnerMayChangeAndDeleteWithTheApi()
	{
		$export = $this->set($this->owner, ['update' => [$this->export->id => ['name' => 'Changed', 'columns' => ['id']]]]);
		$this->assertSame('Changed', $export->name);
		$this->assertSame(['id'], $export->getColumns());
		$this->assertNull($this->set($this->owner, ['destroy' => [$this->export->id]]));
	}
}
