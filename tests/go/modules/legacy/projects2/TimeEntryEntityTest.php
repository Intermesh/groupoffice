<?php
namespace go\modules\legacy\projects2;

use GO\Projects2\Controller\TimeEntryEntityController;
use GO\Projects2\Model\TimeEntryEntity;
use go\core\model\Acl as CoreAcl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\tasks\model\Task;
use go\modules\community\tasks\model\TaskList;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/ProjectsTrait.php';

/**
 * The JMAP entity for time entries is for reading and exporting. It only checks the permission of the project, so it
 * may not be used to change the entries of other users or to read a task the user has no access to.
 */
class TimeEntryEntityTest extends TestCase
{
	use ProjectsTrait;

	private ?TaskList $taskList = null;
	private ?Task $task = null;

	protected function setUp(): void
	{
		if (!class_exists(TimeEntryEntityController::class) || !go()->getModule('community', 'tasks')) {
			$this->markTestSkipped('The projects2 and tasks modules are required');
		}

		$this->setUpProjects();

		$this->taskList = new TaskList();
		$this->taskList->name = uniqid('private');
		$this->taskList->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null, Group::ID_ADMINS => CoreAcl::LEVEL_MANAGE]);
		$this->assertTrue($this->taskList->save(), $this->taskList->getValidationErrorsAsString());

		$this->task = new Task();
		$this->task->tasklistId = $this->taskList->id;
		$this->task->title = 'Private task';
		$this->assertTrue($this->task->save(), $this->task->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		if (!isset($this->authState)) {
			return;
		}
		$this->actAs(User::ID_SUPER_ADMIN);
		if (isset($this->taskList->id)) {
			TaskList::delete(['id' => $this->taskList->id]);
		}
		$this->tearDownProjects();
	}

	public function testClientsCantChangeTimeEntriesThroughJmap(): void
	{
		$this->assertFalse(method_exists(TimeEntryEntityController::class, 'set'), "TimeEntryEntity/set may not exist");
		$this->assertTrue(method_exists(TimeEntryEntityController::class, 'get'));
	}

	public function testTaskTitleIsOnlyShownWhenTheUserMayReadTheTask(): void
	{
		$entry = new TimeEntryEntity();
		$entry->task_id = (string) $this->task->id;
		$this->assertSame('Private task', $entry->getTask());

		$this->actAs($this->user->id);

		$entry = new TimeEntryEntity();
		$entry->task_id = (string) $this->task->id;
		$this->assertSame('-', $entry->getTask());
	}
}
