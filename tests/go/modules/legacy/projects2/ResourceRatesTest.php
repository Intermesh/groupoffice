<?php
namespace go\modules\legacy\projects2;

use GO\Base\Model\Acl;
use GO\Projects2\Controller\ResourceController;
use GO\Projects2\Model\Project;
use GO\Projects2\Model\Resource;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/ProjectsTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';

/**
 * A user who may edit a project but not see the rates of the employees can still add an employee. The dialog has no
 * rates to send then, so the server must use those of the employee, not 0.
 */
class ResourceRatesTest extends TestCase
{
	use ProjectsTrait;
	use ModuleTablesTrait;

	private ?Project $project = null;

	protected function setUp(): void
	{
		$this->setUpProjects();
		self::installModuleTables('business', 'business', go()->getEnvironment()->getInstallPath() . '/go/modules/business/business/install/install.sql');
		$db = go()->getDbConnection();
		$db->insert('business_business', ['name' => uniqid('rates'), 'aclId' => 1])->execute();
		$businessId = (int) $db->getPDO()->lastInsertId();
		$db->insert('business_employee', ['id' => User::ID_SUPER_ADMIN, 'businessId' => $businessId, 'hourlyRevenue' => 120, 'hourlyCosts' => 55])->execute();
		$db->insert('business_activity', ['name' => 'Work', 'code' => 'W1', 'type' => 1, 'units' => 1, 'description' => ''])->execute();
		$db->insert('business_activity_rate', ['employeeId' => User::ID_SUPER_ADMIN, 'activityId' => (int) $db->getPDO()->lastInsertId(), 'externalRate' => 150])->execute();

		$this->project = $this->createProject($this->createType(Acl::WRITE_PERMISSION));
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$this->tearDownProjects();
		self::uninstallModuleTables();
	}

	private function submit(array $params): Resource
	{
		$this->actAs($this->user->id);
		$method = new \ReflectionMethod(ResourceController::class, 'actionSubmit');
		ob_start();
		try {
			$method->invoke(new ResourceController(), $params + [
				'user_id' => User::ID_SUPER_ADMIN, 'project_id' => $this->project->id, 'budgeted_units' => 1, 'internal_fee' => '', 'externalRates' => '[]'
			]);
		} finally {
			$output = ob_get_clean();
			$this->actAs(User::ID_SUPER_ADMIN);
		}
		$resource = Resource::model()->findByPk(['user_id' => User::ID_SUPER_ADMIN, 'project_id' => $this->project->id]);
		$this->assertInstanceOf(Resource::class, $resource, $output);
		return $resource;
	}

	public function testHiddenRatesOfTheEmployeeAreUsed(): void
	{
		$resource = $this->submit(['external_fee' => '']);

		$this->assertEquals(120, $resource->external_fee);
		$this->assertNull($resource->internal_fee, 'Empty means the rate of the employee');
		$this->assertEquals([150], array_column($resource->getExternalRates(), 'external_rate'));
	}

	public function testAnEnteredFeeIsKept(): void
	{
		$this->assertEquals(0, $this->submit(['external_fee' => '0'])->external_fee);
	}
}
