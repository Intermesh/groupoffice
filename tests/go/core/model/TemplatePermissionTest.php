<?php

namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\controller\EmailTemplate as EmailTemplateController;
use go\core\controller\PdfTemplate as PdfTemplateController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Users of a module may use its templates. Only users who manage the module may change them.
 */
class TemplatePermissionTest extends TestCase
{
	private static $authState;
	private static ?User $user = null;
	private static int $moduleId;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			$name = uniqid('tplperm');
			self::$user = new User();
			self::$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			if (!self::$user->save()) {
				throw new \Exception(self::$user->getValidationErrorsAsString());
			}
			self::$moduleId = Module::findByName('community', 'addressbook')->id;
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$user) {
			User::delete(['id' => self::$user->id]);
			self::$user = null;
		}
		go()->setAuthState(self::$authState);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$this->setRights(null);
		EmailTemplate::delete(['moduleId' => self::$moduleId]);
		PdfTemplate::delete(['moduleId' => self::$moduleId]);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/** @param int|null $level Permission level of the user on the module */
	private function setRights(?int $level): void
	{
		$cache = new \ReflectionProperty(Module::class, 'userRightsCache');
		$value = $cache->getValue();
		unset($value[self::$moduleId][self::$user->id]);
		if (isset($level)) {
			$value[self::$moduleId][self::$user->id] = (object) ['mayRead' => $level > 0, 'mayManage' => $level >= Acl::LEVEL_MANAGE];
		}
		$cache->setValue(null, $value);
	}

	public static function templates(): array
	{
		return [
			'email' => [EmailTemplate::class, EmailTemplateController::class],
			'pdf' => [PdfTemplate::class, PdfTemplateController::class],
		];
	}

	/** An e-mail template can't be saved without these in this version */
	private static function content(string $model): array
	{
		return $model === EmailTemplate::class ? ['subject' => 'Test', 'body' => 'Test'] : [];
	}

	private function attempt(string $model, string $controller, int $level): array
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$template = new $model();
		$template->setValues(['moduleId' => self::$moduleId, 'name' => 'Original'] + self::content($model));
		$this->assertTrue($template->save(), $template->getValidationErrorsAsString());

		$this->setRights($level);
		self::actAs(self::$user->id);
		$c = new $controller();
		$result = json_decode(json_encode($c->set([
			'create' => ['new' => ['moduleId' => self::$moduleId, 'name' => 'New'] + self::content($model)],
			'update' => [$template->id => ['name' => 'Changed']]
		])->getArray()), true);
		$read = count($c->get(['ids' => [$template->id]])->getArray()['list']);
		$destroyed = $c->set(['destroy' => [$template->id]])->getArray()['destroyed'];

		return [
			'read' => $read,
			'created' => isset($result['created']['new']),
			'updated' => array_key_exists($template->id, $result['updated'] ?? []),
			'destroyed' => !empty($destroyed)
		];
	}

	#[DataProvider('templates')]
	public function testUserOfTheModuleMayOnlyRead(string $model, string $controller): void
	{
		$this->assertSame(['read' => 1, 'created' => false, 'updated' => false, 'destroyed' => false], $this->attempt($model, $controller, Acl::LEVEL_READ));
	}

	#[DataProvider('templates')]
	public function testManagerOfTheModuleMayChange(string $model, string $controller): void
	{
		$this->assertSame(['read' => 1, 'created' => true, 'updated' => true, 'destroyed' => true], $this->attempt($model, $controller, Acl::LEVEL_MANAGE));
	}
}
