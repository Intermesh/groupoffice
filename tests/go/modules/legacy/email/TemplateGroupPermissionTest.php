<?php

namespace go\modules\legacy\email;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Model\Template;
use GO\Base\Model\TemplateGroup;
use GO\Email\Controller\TemplateController;
use GO\Email\Controller\TemplateGroupController;
use PHPUnit\Framework\TestCase;

/**
 * The groups of e-mail templates are shared by all users. Only managers of the e-mail module may change them, and
 * their name is shown as HTML in the template grids.
 */
class TemplateGroupPermissionTest extends TestCase
{
	private const SCRIPT = '<img src=x onerror=alert(1)>';

	private $authState;
	private bool $disableModelCache;
	private User $user;
	private TemplateGroup $group;
	private Template $template;

	protected function setUp(): void
	{
		if (!\GO::modules()->isInstalled('email')) {
			$this->markTestSkipped('The email module is required');
		}

		$this->authState = go()->getAuthState();
		$this->disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		$name = uniqid('tplgroup');
		$this->user = new User();
		$this->user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), var_export($this->user->getValidationErrors(), true));

		$this->actAs(User::ID_SUPER_ADMIN);
		$this->group = new TemplateGroup();
		$this->group->name = 'Group ' . self::SCRIPT;
		$this->assertTrue($this->group->save(), var_export($this->group->getValidationErrors(), true));

		$this->template = new Template();
		$this->template->setAttributes([
			'user_id' => $this->user->id,
			'name' => 'Grouped template',
			'type' => Template::TYPE_EMAIL,
			'group_id' => $this->group->id,
			'content' => "Subject: Template\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=utf-8\r\n\r\n<p>Hi</p>\r\n"
		], false);
		$this->assertTrue($this->template->save(true), var_export($this->template->getValidationErrors(), true));
	}

	protected function tearDown(): void
	{
		if (!isset($this->authState)) {
			return;
		}
		$this->actAs(User::ID_SUPER_ADMIN);
		if (isset($this->template)) {
			$this->template->delete(true);
		}
		if (isset($this->group)) {
			go()->getDbConnection()->delete('go_template_group', ['id' => $this->group->id])->execute();
		}
		User::delete(['id' => $this->user->id]);

		go()->setAuthState($this->authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$disableModelCache = $this->disableModelCache;
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function invoke(object $controller, string $action, array $params)
	{
		\GO::request()->get['security_token'] = '';
		$method = new \ReflectionMethod($controller, $action);
		ob_start();
		try {
			return $method->invokeArgs($controller, [$params]);
		} finally {
			ob_end_clean();
		}
	}

	private function storedName(): string
	{
		return go()->getDbConnection()->selectSingleValue('name')->from('go_template_group')->where(['id' => $this->group->id])->single();
	}

	public function testUserCantRenameAGroup(): void
	{
		$this->actAs($this->user->id);
		try {
			$this->invoke(new TemplateGroupController(), 'actionSubmit', ['id' => $this->group->id, 'name' => 'Renamed']);
		} catch (\GO\Base\Exception\AccessDenied $e) {
		}
		$this->assertSame('Group ' . self::SCRIPT, $this->storedName());
	}

	public function testUserCantCreateOrDeleteAGroup(): void
	{
		$this->actAs($this->user->id);
		$name = uniqid('newgroup');
		try {
			$this->invoke(new TemplateGroupController(), 'actionSubmit', ['name' => $name]);
		} catch (\GO\Base\Exception\AccessDenied $e) {
		}
		$this->assertFalse(TemplateGroup::model()->findSingleByAttribute('name', $name));

		try {
			$this->invoke(new TemplateGroupController(), 'actionDelete', ['id' => $this->group->id]);
		} catch (\GO\Base\Exception\AccessDenied $e) {
		}
		$this->assertNotEmpty($this->storedName());
	}

	public function testUserCanReadTheGroups(): void
	{
		$this->actAs($this->user->id);
		$response = $this->invoke(new TemplateGroupController(), 'actionStore', []);
		$this->assertContains((int) $this->group->id, array_map('intval', array_column($response['results'], 'id')));
	}

	public function testAdminCanRenameAGroup(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$this->invoke(new TemplateGroupController(), 'actionSubmit', ['id' => $this->group->id, 'name' => 'Renamed']);
		$this->assertSame('Renamed', $this->storedName());
	}

	public function testGroupNameIsEncodedInTheTemplateStore(): void
	{
		$this->actAs($this->user->id);
		$response = $this->invoke(new TemplateController(), 'actionStore', []);
		$names = array_column($response['results'], 'group_name', 'id');
		$this->assertArrayHasKey($this->template->id, $names);
		$this->assertStringNotContainsString('<img', $names[$this->template->id]);
		$this->assertStringContainsString('&lt;img', $names[$this->template->id]);
	}
}
