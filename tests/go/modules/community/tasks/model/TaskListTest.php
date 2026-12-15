<?php
namespace go\modules\community\tasks\model;

use go\core\auth\TemporaryState;
use go\core\http\PostResponseProcessor;
use go\core\model\Link;
use go\core\model\User;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * Deleting a list deletes its tasks through the ORM, so nothing of them stays behind #38444
 */
class TaskListTest extends TestCase
{
	private $authState;
	/** @var int[] */
	private array $listIds = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
	}

	protected function tearDown(): void
	{
		// Run what the deletes deferred, so the next test starts clean
		PostResponseProcessor::get()->runTasks();
		if (!empty($this->listIds)) {
			TaskList::delete(['id' => $this->listIds]);
			PostResponseProcessor::get()->runTasks();
		}
		go()->setAuthState($this->authState);
	}

	private function createList(): TaskList
	{
		$list = new TaskList();
		$list->name = uniqid('tasklisttest');
		$this->assertTrue($list->save(), $list->getValidationErrorsAsString());
		$this->listIds[] = $list->id;
		return $list;
	}

	private function createTask(TaskList $list): Task
	{
		$task = new Task();
		$task->tasklistId = $list->id;
		$task->title = uniqid('task');
		$this->assertTrue($task->save(), $task->getValidationErrorsAsString());
		return $task;
	}

	/**
	 * Give the task a files folder and return its ID
	 */
	private function createFolder(Task $task): int
	{
		$folder = Folder::model()->findByPath($task->buildFilesPath(), true);
		go()->getDbConnection()->update('tasks_task', ['filesFolderId' => $folder->id], ['id' => $task->id])->execute();
		return (int) $folder->id;
	}

	private function folderExists(int $folderId): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('fs_folders')->where('id', '=', $folderId)->single();
	}

	private function searchExists(Task $task): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('core_search')
			->where(['entityTypeId' => Task::entityType()->getId(), 'entityId' => $task->id])->single();
	}

	private function linkExists(Task $task): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('core_link')
			->where(['fromEntityTypeId' => Task::entityType()->getId(), 'fromId' => $task->id])
			->orWhere(['toEntityTypeId' => Task::entityType()->getId(), 'toId' => $task->id])
			->single();
	}

	public function testDeleteListDeletesSearchLinksAndFolderOfTasks(): void
	{
		$list = $this->createList();
		$task = $this->createTask($list);
		$other = $this->createTask($this->createList());
		$this->assertNotFalse(Link::create($task, $other));
		$folderId = $this->createFolder($task);

		$this->assertTrue($this->searchExists($task));
		$this->assertTrue($this->linkExists($task));

		$this->assertTrue(TaskList::delete(['id' => $list->id]));

		$this->assertFalse($this->searchExists($task), "The search record of the task is deleted with the list");
		$this->assertFalse($this->linkExists($task), "The links of the task are deleted with the list");
		$this->assertTrue($this->folderExists($folderId), "The folder is deleted after the response");

		PostResponseProcessor::get()->runTasks();
		$this->assertFalse($this->folderExists($folderId), "The folder of the task is deleted with the list");
	}

	public function testFolderStaysWhenDeleteIsRolledBack(): void
	{
		$task = $this->createTask($this->createList());
		$folderId = $this->createFolder($task);

		$db = go()->getDbConnection();
		$db->beginTransaction();
		$this->assertTrue(Task::delete(['id' => $task->id]));
		$db->rollBack();

		PostResponseProcessor::get()->runTasks();
		$this->assertNotNull(Task::findById($task->id), "The delete was rolled back");
		$this->assertTrue($this->folderExists($folderId), "The folder of a task that still exists is kept");
	}
}
