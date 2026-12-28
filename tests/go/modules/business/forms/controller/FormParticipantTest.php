<?php

namespace go\modules\business\forms\controller;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\forms\model;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * A participant is one user with their answers and the token of their link. A user who may change the form can't turn it
 * into another user or choose the token.
 */
class FormParticipantTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;
	/** @var User[] */
	private static array $users = [];
	private static ?model\FormBook $book = null;
	/** @var model\Form[] */
	private static array $forms = [];

	private model\FormParticipant $participant;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			self::installModuleTables('business', 'forms', go()->getEnvironment()->getInstallPath() . '/go/modules/business/forms/install/install.sql');
			foreach (['writer', 'participant', 'other'] as $key) {
				$name = uniqid($key);
				$user = new User();
				$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$key] = $user;
			}
			self::grantModuleRights('business', 'forms', self::$users['writer'], []);
			self::$book = new model\FormBook();
			self::$book->name = uniqid('participants');
			self::$book->setAcl([self::$users['writer']->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			if (!self::$book->save()) {
				throw new \Exception(self::$book->getValidationErrorsAsString());
			}
			foreach ([0, 1] as $i) {
				$form = new model\Form();
				$form->setValues(['bookId' => self::$book->id, 'title' => 'Form ' . $i, 'description' => '']);
				if (!$form->save()) {
					throw new \Exception($form->getValidationErrorsAsString());
				}
				self::$forms[] = $form;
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
		if (isset(self::$book->id)) {
			model\FormBook::delete(['id' => self::$book->id]);
		}
		(new \ReflectionProperty(\go\core\model\Module::class, 'userRightsCache'))->setValue(null, []);
		foreach (self::$users as $user) {
			User::delete(['id' => $user->id]);
		}
		self::$book = null;
		self::$forms = self::$users = [];
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->participant = new model\FormParticipant();
		$this->participant->formId = self::$forms[0]->id;
		$this->participant->userId = self::$users['participant']->id;
		$this->participant->answers = ['q' => 'a'];
		$this->assertTrue($this->participant->save(), $this->participant->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		go()->getDbConnection()->delete('business_forms_form_participant', ['formId' => array_map(fn($f) => $f->id, self::$forms)])->execute();
	}

	/**
	 * Without a license the module is only available to administrators, so the constructor is skipped as if the user may
	 * use the module.
	 */
	private static function controller(): FormParticipant
	{
		return (new \ReflectionClass(FormParticipant::class))->newInstanceWithoutConstructor();
	}

	/**
	 * Set as the user with write permission on the form
	 */
	private function set(array $params): array
	{
		go()->setAuthState(new TemporaryState(self::$users['writer']->id));
		return self::controller()->set($params)->getArray();
	}

	private function stored(): array
	{
		return go()->getDbConnection()->select('formId, userId, token')
			->from('business_forms_form_participant')
			->where(['formId' => array_map(fn($f) => $f->id, self::$forms)])
			->all();
	}

	public function testParticipantCantBecomeAnotherUserOrForm(): void
	{
		$before = $this->stored();
		$id = $this->participant->id();
		foreach ([['userId' => self::$users['other']->id], ['formId' => self::$forms[1]->id]] as $values) {
			$result = $this->set(['update' => [$id => $values]]);
			$this->assertArrayHasKey($id, $result['notUpdated'] ?? [], var_export($result, true));
		}
		$this->assertEquals($before, $this->stored());
	}

	public function testClientCantChooseTheToken(): void
	{
		$before = $this->stored();
		$this->refusedOrIgnored(fn() => $this->set(['update' => [$this->participant->id() => ['token' => 'known']]]));
		$this->assertEquals($before, $this->stored());

		$this->refusedOrIgnored(fn() => $this->set(['create' => ['new' => [
			'formId' => self::$forms[0]->id, 'userId' => self::$users['other']->id, 'token' => 'known'
		]]]));
		$this->assertNotContains('known', array_column($this->stored(), 'token'));
	}

	private function refusedOrIgnored(\Closure $request): void
	{
		try {
			$request();
		} catch (\Exception $e) {
			$this->assertStringContainsString('token', $e->getMessage());
		}
	}

	public function testWriterCanStillAddAndChangeParticipants(): void
	{
		$id = $this->participant->id();
		$result = $this->set(['update' => [$id => ['answers' => ['q' => 'b'], 'userId' => self::$users['participant']->id]]]);
		$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result, true));

		$result = $this->set(['create' => ['new' => ['formId' => self::$forms[0]->id, 'userId' => self::$users['other']->id]]]);
		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result, true));
	}
}
