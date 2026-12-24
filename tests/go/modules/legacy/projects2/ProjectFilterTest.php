<?php
namespace go\modules\legacy\projects2;

use GO\Base\Db\FindParams;
use GO\Base\Model\Acl;
use GO\Projects2\Controller\ProjectController;
use GO\Projects2\Model\Project;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/ProjectsTrait.php';

/**
 * The "filter" parameter of the project list is a filter of the new framework. Its values come from the client and
 * may not end up in the SQL of the old framework.
 */
class ProjectFilterTest extends TestCase
{
	use ProjectsTrait;

	private Project $project;

	protected function setUp(): void
	{
		$this->setUpProjects();
		$this->project = $this->createProject($this->createType(Acl::READ_PERMISSION));
	}

	protected function tearDown(): void
	{
		$this->tearDownProjects();
	}

	/**
	 * @return int[] the ids of the projects that are found with the filter
	 */
	private function find(array $filter): array
	{
		$this->actAs(User::ID_SUPER_ADMIN);

		$findParams = FindParams::newInstance();
		$method = new \ReflectionMethod(ProjectController::class, 'handleJmapFilter');
		$method->setAccessible(true);
		$method->invoke(new ProjectController(), json_encode($filter), $findParams);

		$ids = [];
		foreach (Project::model()->find($findParams) as $project) {
			$ids[] = (int) $project->id;
		}
		return $ids;
	}

	public function testFilterFindsProject(): void
	{
		$this->assertSame([(int) $this->project->id], $this->find(['name' => $this->project->name]));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function injections(): array
	{
		return [
			'backslash and quote' => ["\\' OR 1=1 #"],
			'quote' => ["' OR 1=1 #"],
			'backslash and quote with subselect' => ["\\') OR t.id IN (SELECT id FROM pr2_projects) #"],
			'placeholder' => ['? OR 1=1'],
			'backreference' => ['$0\\0'],
		];
	}

	#[DataProvider('injections')]
	public function testFilterValueIsNotUsedAsSql(string $value): void
	{
		// a value is text to search for, and no project has a name like this
		$this->assertSame([], $this->find(['name' => $value]));
	}
}
