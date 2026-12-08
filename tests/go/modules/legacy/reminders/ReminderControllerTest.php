<?php
namespace go\modules\legacy\reminders;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Reminder;
use GO\Reminders\Controller\ReminderController;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * The reminders module manages manual reminders only. Reminders of events and tasks must not be deleted or changed
 * through it.
 */
class ReminderControllerTest extends TestCase
{
	private $authState;
	private Reminder $reminder;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = false;

		$this->reminder = new Reminder();
		$this->reminder->name = 'Reminder controller test';
		$this->reminder->time = time();
		$this->reminder->vtime = time();
		$this->reminder->model_id = 0;
		$this->reminder->model_type_id = 0;
		$this->reminder->manual = 1;
		$this->assertTrue($this->reminder->save(true));
	}

	protected function tearDown(): void
	{
		\GO::$ignoreAclPermissions = false;
		$this->reminder->delete(true);
		go()->setAuthState($this->authState);
	}

	private function invokeAction(string $action, array $params)
	{
		$method = new ReflectionMethod(ReminderController::class, $action);
		return $method->invoke(new ReminderController(), $params);
	}

	/**
	 * The store deletes the delete_keys without beforeDelete(). Reminders of events and tasks must not be deleted.
	 */
	public function testStoreDoesNotDeleteReminderThatIsNotManual()
	{
		$this->reminder->manual = 0;
		$this->assertTrue($this->reminder->save(true));

		try {
			$this->invokeAction('actionStore', ['delete_keys' => json_encode([$this->reminder->id])]);
			$this->fail("Deleting a reminder that wasn't made in the reminders module must be denied");
		} catch (AccessDenied $e) {
			$this->assertNotEmpty(Reminder::model()->findByPk($this->reminder->id, false, true));
		}
	}

	public function testStoreDeletesManualReminder()
	{
		$this->invokeAction('actionStore', ['delete_keys' => json_encode([$this->reminder->id])]);

		$this->assertEmpty(Reminder::model()->findByPk($this->reminder->id, false, true));
	}

	/**
	 * submitMultiple saves without beforeSubmit(). It would turn reminders of events and tasks into manual ones.
	 */
	public function testSubmitMultipleIsDenied()
	{
		$this->reminder->manual = 0;
		$this->assertTrue($this->reminder->save(true));

		try {
			$this->invokeAction('actionSubmitMultiple', ['records' => json_encode([['id' => $this->reminder->id, 'manual' => 1]])]);
			$this->fail("submitMultiple must be denied");
		} catch (AccessDenied $e) {
			$this->assertEquals(0, Reminder::model()->findByPk($this->reminder->id, false, true)->manual);
		}
	}
}
