<?php
namespace go\modules\business\forms\cron;

use go\core\auth\TemporaryState;
use go\core\mail\Mailer;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\business\forms\model\Form;
use go\modules\business\forms\model\FormBook;
use go\modules\business\forms\model\FormParticipant;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The reminder of a form only goes to the participants that didn't submit it yet #38530
 */
class ReminderCronTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	/** @var User[] */
	private array $users = [];
	private ?FormBook $book = null;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		self::installModuleTables('business', 'forms', $path . 'forms/install/install.sql');
	}

	protected function tearDown(): void
	{
		Mailer::$sendingDisabled = null;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset($this->book->id)) {
			FormBook::delete(['id' => $this->book->id]);
		}
		foreach ($this->users as $user) {
			User::delete(['id' => $user->id]);
		}
		self::uninstallModuleTables();
		go()->setAuthState($this->authState);
	}

	private function createUser(): User
	{
		$name = uniqid('formuser');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
		$this->users[] = $user;
		return $user;
	}

	private function addParticipant(Form $form, User $user, bool $submitted): void
	{
		$participant = new FormParticipant();
		$participant->formId = $form->id;
		$participant->userId = $user->id;
		if ($submitted) {
			$participant->answers = ['q' => 'a'];
			$participant->submittedAt = new DateTime();
		}
		$this->assertTrue($participant->save(), $participant->getValidationErrorsAsString());
	}

	public function testOnlyParticipantsThatDidNotSubmitAreReminded(): void
	{
		$this->book = new FormBook();
		$this->book->name = uniqid('formbook');
		$this->assertTrue($this->book->save(), $this->book->getValidationErrorsAsString());

		$form = new Form();
		$form->bookId = $this->book->id;
		$form->title = uniqid('form');
		$form->description = '';
		$form->dateClosed = new DateTime('+1 day');
		$form->reminderInterval = 2;
		$form->reminderSubject = 'Reminder';
		$form->reminderText = 'Please fill in the form';
		$this->assertTrue($form->save(), $form->getValidationErrorsAsString());

		$submitted = $this->createUser();
		$open = $this->createUser();
		$this->addParticipant($form, $submitted, true);
		$this->addParticipant($form, $open, false);

		// Every attempt to send fails, so the cron reports each recipient it tried in an alert for the creator
		Mailer::$sendingDisabled = 'Sending is disabled in this test.';
		(new ReminderCron())->run(new \go\core\model\CronJobSchedule());

		$data = go()->getDbConnection()->selectSingleValue('data')->from('core_alert')
			->where(['entityTypeId' => Form::entityType()->getId(), 'entityId' => $form->id])
			->single();
		$this->assertNotEmpty($data, 'The reminder must be tried for the participant that did not submit');

		$this->assertStringContainsString($open->email, $data);
		$this->assertStringNotContainsString($submitted->email, $data);
	}
}
