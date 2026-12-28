<?php

namespace go\modules\business\forms\controller;

use go\core\auth\TemporaryState;
use go\core\jmap\State;
use go\core\model\Acl;
use go\core\model\User;
use go\core\TemplateParser;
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
			foreach (['writer', 'reader', 'participant', 'other'] as $key) {
				$name = uniqid($key);
				$user = new User();
				$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$key] = $user;
			}
			self::grantModuleRights('business', 'forms', self::$users['writer'], []);
			self::grantModuleRights('business', 'forms', self::$users['reader'], []);
			self::$book = new model\FormBook();
			self::$book->name = uniqid('participants');
			self::$book->setAcl([
				self::$users['writer']->getPersonalGroup()->id => Acl::LEVEL_WRITE,
				self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_READ
			]);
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

	/**
	 * Get the participant from the API as the given user
	 */
	private function getAs(string $user, array $params = []): array
	{
		go()->setAuthState(new TemporaryState(self::$users[$user]->id));
		$result = self::controller()->get($params + ['ids' => [$this->participant->id()]])->getArray();
		$this->assertCount(1, $result['list'], var_export($result, true));
		return $result['list'][0];
	}

	/**
	 * Everybody with the link can submit the form as the participant
	 */
	public function testReaderDoesNotGetTheLink(): void
	{
		$participant = $this->getAs('reader');
		$this->assertSame(['q' => 'a'], (array) $participant['answers']);
		$this->assertNull($participant['token']);
		$this->assertNull($participant['url']);

		$participant = $this->getAs('reader', ['properties' => ['token', 'url']]);
		$this->assertNull($participant['token']);
		$this->assertNull($participant['url']);
	}

	public function testWriterGetsTheLink(): void
	{
		$participant = $this->getAs('writer');
		$this->assertSame($this->participant->token, $participant['token']);
		$this->assertStringEndsWith('/' . $this->participant->token, $participant['url']);
	}

	/**
	 * The page of the link needs the token to submit the answers
	 */
	public function testParticipantGetsTheirOwnLink(): void
	{
		go()->setAuthState(new State());
		$participant = model\FormParticipant::authenticate(self::$forms[0]->id, self::$users['participant']->id, $this->participant->token);
		$this->assertSame($this->participant->token, $participant->toArray()['token']);
	}

	/**
	 * Everybody who may read the form can read the history
	 */
	public function testHistoryDoesNotShowTheToken(): void
	{
		$new = new model\FormParticipant();
		$new->formId = self::$forms[0]->id;
		$new->userId = self::$users['other']->id;
		$log = json_encode($new->historyLog());
		$this->assertStringContainsString('userId', $log);
		$this->assertStringNotContainsString($new->token, $log);
	}

	/**
	 * The invitation is sent by a user with write permission and the reminder by the cron job
	 */
	public function testInvitationAndReminderContainTheLink(): void
	{
		foreach ([new TemporaryState(self::$users['writer']->id), new \go\core\cli\State()] as $state) {
			go()->setAuthState($state);
			$parser = (new TemplateParser())->addModel('participant', model\FormParticipant::findById($this->participant->id()));
			$this->assertStringEndsWith('/' . $this->participant->token, $parser->parse('{{participant.url}}'), get_class($state));
		}
	}
}
