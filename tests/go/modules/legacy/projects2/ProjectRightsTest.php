<?php
namespace go\modules\legacy\projects2;

use GO\Base\Exception\AccessDenied;
use GO\Projects2\Controller\ProjectController;
use GO\Projects2\Controller\ReportController;
use GO\Projects2\Model\Project;
use GO\Projects2\Model\TimeEntry;
use GO\Projects2\Report\TimeTrackingReport;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/ProjectsTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * "Manage projects" is for the day-to-day work of project managers. "Manage" only allows changing the module settings,
 * the administration and the permissions. "Finance" keeps what the write permission on the module gave it.
 */
class ProjectRightsTest extends TestCase
{
	use ProjectsTrait;
	use ModuleRightsTrait;

	private ?string $csvFile = null;

	protected function setUp(): void
	{
		$this->setUpProjects();
	}

	protected function tearDown(): void
	{
		if ($this->csvFile) {
			unlink($this->csvFile);
			unset($_FILES['files']);
		}
		if (isset($this->user)) {
			self::revokeModuleRights('legacy', 'projects2', $this->user);
		}
		$this->tearDownProjects();
	}

	/**
	 * Run a function as the user with the given rights. Returns false when the access was denied.
	 */
	private function allowed(array $rights, callable $fn): bool
	{
		self::grantModuleRights('legacy', 'projects2', $this->user, $rights);
		$this->actAs($this->user->id);
		ob_start();
		try {
			$fn();
			return true;
		} catch (AccessDenied $e) {
			return false;
		} finally {
			ob_end_clean();
			$this->actAs(User::ID_SUPER_ADMIN);
		}
	}

	public function testReportOfAllProjects(): void
	{
		$report = function () {
			(new \ReflectionMethod(ReportController::class, 'checkReportPermission'))->invoke(new ReportController(), new TimeTrackingReport(), null);
		};
		$this->assertTrue($this->allowed(['mayManageProjects'], $report));
		$this->assertFalse($this->allowed([], $report));
		$this->assertFalse($this->allowed(['mayManage'], $report));
		$this->assertFalse($this->allowed(['mayFinance'], $report));
	}

	public function testImport(): void
	{
		$this->csvFile = tempnam(sys_get_temp_dir(), 'pr2import');
		file_put_contents($this->csvFile, "foo\nbar\n");
		$_FILES['files'] = ['tmp_name' => [$this->csvFile]];

		$import = function () {
			try {
				(new \ReflectionMethod(ProjectController::class, 'actionImportCsv'))->invoke(new ProjectController(), []);
			} catch (AccessDenied $e) {
				throw $e;
			} catch (\Exception $e) {
				// Past the permission check
				$this->assertStringContainsString("'name' column", $e->getMessage());
			}
		};
		$this->assertTrue($this->allowed(['mayManageProjects'], $import));
		$this->assertFalse($this->allowed([], $import));
		$this->assertFalse($this->allowed(['mayManage'], $import));
	}

	/**
	 * Top level projects need "Manage projects" or "Finance". Sub projects need permission on the parent project.
	 */
	public function testTopLevelProject(): void
	{
		$check = function () {
			$project = new Project();
			$project->parent_project_id = 0;
			(new \ReflectionMethod(ProjectController::class, 'checkTopLevelPermission'))->invoke(new ProjectController(), $project);
		};
		$this->assertTrue($this->allowed(['mayManageProjects'], $check));
		$this->assertTrue($this->allowed(['mayFinance'], $check));
		$this->assertFalse($this->allowed([], $check));
		$this->assertFalse($this->allowed(['mayManage'], $check));
	}

	/**
	 * Users with "Manage projects" may change the time entries of others
	 */
	public function testTimeEntriesOfOthers(): void
	{
		$check = function () {
			$timeEntry = new TimeEntry();
			$timeEntry->user_id = User::ID_SUPER_ADMIN;
			if (!$timeEntry->checkPermissionLevel(\GO\Base\Model\Acl::WRITE_PERMISSION)) {
				throw new AccessDenied();
			}
		};
		$this->assertTrue($this->allowed(['mayManageProjects'], $check));
		$this->assertFalse($this->allowed([], $check));
		$this->assertFalse($this->allowed(['mayManage'], $check));
		$this->assertFalse($this->allowed(['mayFinance'], $check));
	}
}
