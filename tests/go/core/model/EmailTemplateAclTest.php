<?php

namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\controller\EmailTemplate as EmailTemplateController;
use go\core\exception\Forbidden;
use go\modules\community\test\Module as TestModule;
use PHPUnit\Framework\TestCase;

/**
 * E-mail templates of a module with permissions of their own, see {@see \go\core\Module::emailTemplatesHaveAcl()}, and
 * of a module without
 */
class EmailTemplateAclTest extends TestCase
{
	private static User $owner;
	private static User $other;
	private static User $noAccess;
	private static Group $group;
	private static Module $module;
	private static $authState;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			self::$owner = self::newUser();
			self::$other = self::newUser();
			self::$noAccess = self::newUser();

			// the owner and the other user may use the test module
			self::$group = new Group();
			self::$group->name = uniqid('tplacl');
			self::$group->users = [self::$owner->id, self::$other->id];
			self::assertTrue(self::$group->save());

			self::$module = Module::findByName('community', 'test');
			self::$module->permissions[self::$group->id] = new Permission(self::$module);
			self::assertTrue(self::$module->save());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		TestModule::$emailTemplatesHaveAcl = false;
		if (isset(self::$module, self::$group->id)) {
			EmailTemplate::delete(['moduleId' => self::$module->id]);
			$module = Module::findByName('community', 'test');
			unset($module->permissions[self::$group->id]);
			$module->save();
			Group::delete(['id' => self::$group->id]);
		}
		$ids = array_filter([self::$owner->id ?? null, self::$other->id ?? null, self::$noAccess->id ?? null]);
		if ($ids) {
			User::delete(['id' => $ids]);
		}
		go()->setAuthState(self::$authState);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		EmailTemplate::delete(['moduleId' => self::$module->id]);
		TestModule::$emailTemplatesHaveAcl = false;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private static function newUser(): User
	{
		$name = uniqid('tplacluser');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		return $user;
	}

	/**
	 * Create a template of the test module as a user
	 */
	private function create(int $userId, array $values = []): string
	{
		self::actAs($userId);
		$result = (new EmailTemplateController())->set(['create' => ['new' => array_merge([
			'module' => ['package' => 'community', 'name' => 'test'],
			'name' => 'Template ' . uniqid(),
			'subject' => 'Hi',
			'body' => '<p>Hi</p>'
		], $values)]])->getArray();
		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result, true));
		return (string) $result['created']['new']['id'];
	}

	private function get(int $userId, string $id): array
	{
		self::actAs($userId);
		return (new EmailTemplateController())->get(['ids' => [$id]])->getArray();
	}

	private function query(int $userId): array
	{
		self::actAs($userId);
		return (new EmailTemplateController())->query([
			'filter' => ['module' => ['package' => 'community', 'name' => 'test']]
		])->getArray()['ids'];
	}

	private function update(int $userId, string $id, array $values): array
	{
		self::actAs($userId);
		try {
			return (new EmailTemplateController())->set(['update' => [$id => $values]])->getArray();
		} catch (Forbidden) {
			return ['notUpdated' => [$id => 'forbidden']];
		}
	}

	private function destroy(int $userId, string $id): array
	{
		self::actAs($userId);
		try {
			return (new EmailTemplateController())->set(['destroy' => [$id]])->getArray();
		} catch (Forbidden) {
			return ['notDestroyed' => [$id => 'forbidden']];
		}
	}

	public function testATemplateOfAModuleWithPermissionsIsPrivate(): void
	{
		TestModule::$emailTemplatesHaveAcl = true;
		$id = $this->create(self::$owner->id);

		self::actAs(User::ID_SUPER_ADMIN);
		$tpl = EmailTemplate::findById($id);
		$this->assertNotNull($tpl->findAclId(), "it has an ACL");
		$this->assertEquals(self::$owner->id, Acl::findById($tpl->findAclId())->ownedBy);

		$this->assertSame([$id], array_map('strval', array_column($this->get(self::$owner->id, $id)['list'], 'id')));
		$this->assertContains($id, array_map('strval', $this->query(self::$owner->id)));

		// another user of the module
		$this->assertSame([$id], $this->get(self::$other->id, $id)['notFound']);
		$this->assertNotContains($id, array_map('strval', $this->query(self::$other->id)));
		$this->assertArrayHasKey($id, $this->update(self::$other->id, $id, ['name' => 'Taken'])['notUpdated'] ?? []);
		$this->assertArrayHasKey($id, $this->destroy(self::$other->id, $id)['notDestroyed'] ?? []);
		// nor can the other user give itself access
		$this->assertArrayHasKey($id, $this->update(self::$other->id, $id, ['acl' => [self::$other->getPersonalGroup()->id => Acl::LEVEL_MANAGE]])['notUpdated'] ?? []);

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertNotSame('Taken', EmailTemplate::findById($id)->name);
	}

	public function testTheChangesOfAPrivateTemplateAreOnlyForWhoMayReadIt(): void
	{
		TestModule::$emailTemplatesHaveAcl = true;
		self::actAs(self::$other->id);
		$state = EmailTemplate::getState();

		$id = $this->create(self::$owner->id);

		self::actAs(self::$other->id);
		$changes = (new EmailTemplateController())->changes(['sinceState' => $state])->getArray();
		$this->assertNotContains($id, array_map('strval', $changes['changed']));

		self::actAs(self::$owner->id);
		$changes = (new EmailTemplateController())->changes(['sinceState' => $state])->getArray();
		$this->assertContains($id, array_map('strval', $changes['changed']));
	}

	public function testTheOwnerSharesATemplate(): void
	{
		TestModule::$emailTemplatesHaveAcl = true;
		$id = $this->create(self::$owner->id);

		$result = $this->update(self::$owner->id, $id, ['acl' => [self::$other->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result, true));

		$this->assertSame([$id], array_map('strval', array_column($this->get(self::$other->id, $id)['list'], 'id')));
		// reading isn't changing
		$this->assertArrayHasKey($id, $this->update(self::$other->id, $id, ['name' => 'Changed'])['notUpdated'] ?? []);
	}

	public function testANewTemplateHasAnACLOfItsOwn(): void
	{
		TestModule::$emailTemplatesHaveAcl = true;
		$first = $this->create(self::$owner->id);
		self::actAs(User::ID_SUPER_ADMIN);
		$firstAclId = EmailTemplate::findById($first)->findAclId();

		// an ACL ID from the client isn't taken
		try {
			$this->create(self::$other->id, ['aclId' => $firstAclId]);
			$this->fail("The ACL ID was taken");
		} catch (\InvalidArgumentException) {
		}
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertSame(1, EmailTemplate::find()->where(['moduleId' => self::$module->id])->selectSingleValue('count(*)')->single());

		$second = $this->create(self::$other->id);
		self::actAs(User::ID_SUPER_ADMIN);
		$secondAclId = EmailTemplate::findById($second)->findAclId();
		$this->assertNotNull($secondAclId);
		$this->assertNotSame($firstAclId, $secondAclId);
		$this->assertSame([$first], $this->get(self::$other->id, $first)['notFound']);
	}

	public function testATemplateOfAModuleWithoutPermissionsIsForEveryUserOfTheModule(): void
	{
		$id = $this->create(self::$owner->id);

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertNull(EmailTemplate::findById($id)->findAclId());

		$this->assertSame([$id], array_map('strval', array_column($this->get(self::$other->id, $id)['list'], 'id')));
		$this->assertContains($id, array_map('strval', $this->query(self::$other->id)));
		$this->assertArrayHasKey($id, $this->update(self::$other->id, $id, ['name' => 'Changed'])['updated'] ?? []);

		// permissions can't be given to such a template
		$result = $this->update(self::$owner->id, $id, ['acl' => [self::$other->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$this->assertArrayHasKey($id, $result['notUpdated'] ?? [], var_export($result, true));

		// nor is it for someone without access to the module
		$this->assertSame([$id], $this->get(self::$noAccess->id, $id)['notFound']);
		$this->assertArrayHasKey($id, $this->destroy(self::$noAccess->id, $id)['notDestroyed'] ?? []);
	}

	public function testATemplateWithoutAUserIsFound(): void
	{
		TestModule::$emailTemplatesHaveAcl = true;
		$id = $this->create(self::$owner->id);

		// like a cron job that sends with a template
		go()->setAuthState(new TemporaryState());
		try {
			$tpl = EmailTemplate::findById($id);
			$this->assertNotNull($tpl);
			$this->assertSame('Hi', $tpl->toMessage(new \go\core\TemplateParser())->getSubject());
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}
}
