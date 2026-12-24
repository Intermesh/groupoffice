<?php

namespace go\modules\legacy\workflow;

use go\modules\business\ModuleTablesTrait;
use go\modules\legacy\PermissionFixturesTrait;
use GO\Base\Model\Acl;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use GO\Workflow\Model\ActionType;
use GO\Workflow\Model\Approver;
use GO\Workflow\Model\ApproverGroup;
use GO\Workflow\Model\Model;
use GO\Workflow\Model\Process;
use GO\Workflow\Model\Step;
use GO\Workflow\Model\StepHistory;
use GO\Workflow\Model\Trigger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../fixtures/PermissionFixturesTrait.php';

/**
 * Steps, approvers, triggers and running workflows have no ACL. A user with access to the workflow module may only
 * change them with write permission on the process, or on the item of the workflow. Action types hold a class name
 * and are for administrators.
 */
class WorkflowPermissionTest extends TestCase
{
	use ModuleTablesTrait;
	use PermissionFixturesTrait;

	private static \go\core\model\User $owner;
	private static \go\core\model\User $other;
	private static Process $process;
	private static Step $step;
	private static Folder $ownerHome;
	private static File $file;

	/** @var \GO\Base\Db\ActiveRecord[] Removed after each test */
	private array $created = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Process::class) || !\GO::modules()->isInstalled('files')) {
			self::markTestSkipped('The workflow and files modules are required');
		}

		self::startPermissionFixtures();
		try {
			self::installModuleTables(null, 'workflow', dirname(__DIR__, 5) . '/www/promodules/workflow/install/install.sql');

			self::$owner = self::createUser('wfowner');
			self::$other = self::createUser('wfother');

			// the users have no permissions on the module, so only an administrator can make a process
			self::actAsAdmin();
			self::$process = new Process();
			self::$process->name = 'Test process';
			self::$process->user_id = self::$owner->id;
			self::$process->save();
			self::$process->acl->addGroup(self::groupOf(self::$owner), Acl::MANAGE_PERMISSION);
			// the other user may start this process, but not change it
			self::$process->acl->addGroup(self::groupOf(self::$other), Acl::READ_PERMISSION);

			self::actAs(self::$owner->id);

			self::$step = new Step();
			self::$step->process_id = self::$process->id;
			self::$step->name = 'First';
			self::$step->description = '';
			self::$step->due_in = 1;
			self::$step->save();

			self::$ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			file_put_contents(self::$ownerHome->fsFolder->path() . '/contract.txt', 'contract');
			self::$file = self::$ownerHome->addFile('contract.txt', true);
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAsAdmin();
		\GO::$ignoreAclPermissions = true;
		try {
			foreach (['step', 'process', 'ownerHome'] as $prop) {
				if (isset(self::$$prop)) {
					self::$$prop->delete(true);
				}
			}
		} finally {
			self::uninstallModuleTables();
			self::stopPermissionFixtures();
		}
	}

	protected function setUp(): void
	{
		self::actAs(self::$other->id);
	}

	protected function tearDown(): void
	{
		self::actAsAdmin();
		foreach (array_reverse($this->created) as $model) {
			$model->delete(true);
		}
		go()->getDbConnection()->delete('wf_approvers', ['step_id' => self::$step->id])->execute();
		go()->getDbConnection()->delete('wf_approvers_groups', ['step_id' => self::$step->id])->execute();
		go()->getDbConnection()->update('wf_action_types', ['class_name' => \GO\Workflow\Action\Approve::class], ['id' => 1])->execute();
	}

	private function startWorkflow(): Model
	{
		$workflow = new Model();
		$workflow->model_id = self::$file->id;
		$workflow->model_type_id = File::model()->modelTypeId();
		$workflow->process_id = self::$process->id;
		$workflow->step_id = self::$step->id;
		$workflow->due_time = time() + 3600;
		return $workflow;
	}

	/**
	 * A workflow on the file of the owner, started by the owner
	 */
	private function createWorkflow(): Model
	{
		self::actAs(self::$owner->id);
		$workflow = $this->startWorkflow();
		$this->assertTrue($workflow->save());
		$this->created[] = $workflow;
		self::actAs(self::$other->id);
		return Model::model()->findByPk($workflow->id);
	}

	public function testStepCantBeChangedWithoutWritePermissionOnProcess(): void
	{
		$step = Step::model()->findByPk(self::$step->id);
		$step->copy_to_folder = 'users/' . self::$other->username;
		$step->action_type_id = 2;

		$this->assertDenied(fn() => $step->save(), 'Changing the step');
		$this->assertDenied(fn() => Step::model()->findByPk(self::$step->id)->delete(), 'Deleting the step');
	}

	public function testStepCantBeAddedWithoutWritePermissionOnProcess(): void
	{
		$step = new Step();
		$step->process_id = self::$process->id;
		$step->name = 'Injected';
		$step->description = '';
		$step->due_in = 1;

		$this->assertDenied(fn() => $step->save(), 'Adding a step');
	}

	public function testApproversCantBeChangedWithoutWritePermissionOnProcess(): void
	{
		$approver = new Approver();
		$approver->step_id = self::$step->id;
		$approver->user_id = self::$other->id;
		$this->assertDenied(fn() => $approver->save(), 'Adding an approver');

		$group = new ApproverGroup();
		$group->step_id = self::$step->id;
		$group->group_id = self::groupOf(self::$other);
		$this->assertDenied(fn() => $group->save(), 'Adding an approver group');

		self::actAs(self::$owner->id);
		$approver = new Approver();
		$approver->step_id = self::$step->id;
		$approver->user_id = self::$owner->id;
		$this->assertTrue($approver->save());

		self::actAs(self::$other->id);
		$existing = Approver::model()->findByPk(['step_id' => self::$step->id, 'user_id' => self::$owner->id]);
		$this->assertDenied(fn() => $existing->delete(), 'Removing an approver');
	}

	public function testTriggerCantBeAddedWithoutWritePermissionOnProcess(): void
	{
		$trigger = new Trigger();
		$trigger->model_type_id = File::model()->modelTypeId();
		$trigger->model_attribute = 'folder_id';
		$trigger->model_attribute_value = self::$ownerHome->id;
		$trigger->process_id = self::$process->id;

		$this->assertDenied(fn() => $trigger->save(), 'Adding a trigger');
	}

	public function testActionTypeIsForAdministrators(): void
	{
		$type = ActionType::model()->findByPk(1);
		$type->class_name = \ArrayObject::class;
		$this->assertDenied(fn() => $type->save(), 'Changing an action type');

		$new = new ActionType();
		$new->name = 'Injected';
		$new->class_name = \ArrayObject::class;
		$this->assertDenied(fn() => $new->save(), 'Adding an action type');

		self::actAs(self::$owner->id);
		$this->assertDenied(fn() => ActionType::model()->findByPk(1)->delete(), 'Deleting an action type');
	}

	public function testProcessOnlyRunsActionClasses(): void
	{
		// even when the name is in the database, an object of another class is never made
		go()->getDbConnection()->update('wf_action_types', ['class_name' => \ArrayObject::class], ['id' => 1])->execute();

		self::actAs(self::$owner->id);
		try {
			Process::model()->findByPk(self::$process->id)->validateModel(self::$file);
			$this->fail('The class was used as an action');
		} catch (\Exception $e) {
			$this->assertStringContainsString('Invalid workflow action', $e->getMessage());
		}
	}

	public function testWorkflowCantBeStartedOrDeletedWithoutWritePermissionOnItem(): void
	{
		$this->assertDenied(fn() => $this->startWorkflow()->save(), 'Starting a workflow on a file of another user');

		$workflow = $this->createWorkflow();
		$this->assertDenied(fn() => $workflow->delete(), 'Deleting the workflow of another user');
	}

	public function testStepOfRunningWorkflowIsOnlyChangedBySystem(): void
	{
		$this->createWorkflow();

		// the owner of the file may not skip the approval either
		self::actAs(self::$owner->id);
		$workflow = Model::model()->findByPk($this->created[0]->id);
		$workflow->step_id = -1;
		$this->assertDenied(fn() => $workflow->save(), 'Finishing the workflow');

		// approving a step moves the workflow on, for an approver without permission on the file
		self::actAs(self::$other->id);
		$workflow = Model::model()->findByPk($this->created[0]->id);
		$workflow->setNextStep(false, true);
		$this->assertEquals(-1, Model::model()->findByPk($workflow->id)->step_id);
	}

	public function testHistoryCantBeChangedAfterwards(): void
	{
		$workflow = $this->createWorkflow();

		$history = new StepHistory();
		$history->process_model_id = $workflow->id;
		$history->step_id = self::$step->id;
		$history->user_id = self::$other->id;
		$history->comment = 'Declined';
		$history->status = Step::STATUS_REJECTED;
		$this->assertTrue($history->save());
		$this->created[] = $history;

		$history->status = Step::STATUS_APPROVED;
		$this->assertDenied(fn() => $history->save(), 'Changing the history');
		$this->assertDenied(fn() => StepHistory::model()->findByPk($history->id)->delete(), 'Deleting the history');
	}

	/**
	 * The names of the item, process and step come from joined tables and are shown as HTML in the grids
	 */
	public function testNamesInStoreAreEncoded(): void
	{
		$columnModel = new \GO\Base\Data\ColumnModel(Model::class);
		$method = new \ReflectionMethod(\GO\Workflow\Controller\WorkflowController::class, 'formatColumns');
		$method->invoke(new \GO\Workflow\Controller\WorkflowController(), $columnModel);

		$columns = array_flip(array_map(fn($column) => $column->getDataIndex(), $columnModel->getColumns()));
		foreach (['name', 'processname', 'stepname'] as $dataIndex) {
			$this->assertArrayHasKey($dataIndex, $columns);
			$column = $columnModel->getColumns()[$columns[$dataIndex]];
			$column->setModelFormatType('html');

			// a row of the store, with the columns of the joined tables
			$row = (object) [$dataIndex => '<img src=x onerror=alert(1)>'];
			$this->assertSame('&lt;img src=x onerror=alert(1)&gt;', $column->render($row));
		}
	}

	public function testOwnerCanChangeProcessAndStartWorkflow(): void
	{
		self::actAs(self::$owner->id);

		$step = Step::model()->findByPk(self::$step->id);
		$step->name = 'Renamed';
		$this->assertTrue($step->save());

		$workflow = $this->startWorkflow();
		$this->assertTrue($workflow->save());
		$this->created[] = $workflow;
		$this->assertTrue(Model::model()->findByPk($workflow->id)->delete());
		array_pop($this->created);
	}
}
