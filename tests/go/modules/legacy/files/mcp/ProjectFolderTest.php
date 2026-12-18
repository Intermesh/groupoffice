<?php

namespace go\modules\legacy\files\mcp;

use GO\Base\Model\Acl;
use go\core\event\Listeners;
use go\core\model\User;
use GO\Files\FilesModule;
use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\Folder;
use GO\Projects2\Model\Project;
use GO\Projects2\Model\Type;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\Server;
use go\modules\legacy\projects2\ProjectsTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../community/mcp/McpFixtureTrait.php';
require_once __DIR__ . '/../../projects2/fixtures/ProjectsTrait.php';

/**
 * files_entity_folder also finds the folders of legacy modules, like a project of projects2, with the permissions of
 * the user on the project
 */
class ProjectFolderTest extends TestCase
{
	use \go\modules\community\mcp\McpFixtureTrait;
	use ProjectsTrait;

	/** @var Folder[] Folders of projects, removed after the test */
	private array $folders = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Server::class)) {
			self::markTestSkipped('The MCP module is required');
		}
		if (!\GO::modules()->isInstalled('files')) {
			self::markTestSkipped('The files module is required');
		}
		self::setUpMcp();
	}

	public static function tearDownAfterClass(): void
	{
		Listeners::get()->clear();
		if (class_exists(Server::class)) {
			self::tearDownMcp();
		}
	}

	protected function setUp(): void
	{
		$this->setUpProjects();
		// FilesModule only adds the tools with a license, which the tests don't have. Listeners added at runtime last
		// until the listeners are loaded again, which uninstalling projects2 does.
		Server::on(Server::EVENT_TOOL_PROVIDERS, FilesModule::class, 'onMcpToolProviders');
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		foreach ($this->folders as $folder) {
			$folder = Folder::model()->findByPk($folder->id, false, true);
			if ($folder) {
				$folder->delete(true);
			}
		}
		$this->tearDownProjects();
	}

	/**
	 * A key of the user of ProjectsTrait with all files, not saved
	 */
	private function key(bool $mayWrite): McpKey
	{
		$key = new McpKey();
		$key->userId = (string) $this->user->id;
		$key->name = 'test';
		$entity = new McpKeyEntity($key);
		$entity->entityTypeId = (string) Folder::entityType()->getId();
		$entity->entityId = FilesToolProvider::ALL;
		$entity->mayWrite = $mayWrite;
		$key->entities = [$entity];
		return $key;
	}

	private function call(bool $mayWrite, Project $project): array
	{
		$this->actAs($this->user->id);
		try {
			$arguments = ['entity' => 'Project', 'entityId' => (string) $project->id];
			$response = (new Server($this->key($mayWrite)))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'files_entity_folder', 'arguments' => $arguments]], []);
			return $response['body']['result'];
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
		}
	}

	private function ok(bool $mayWrite, Project $project): array
	{
		$result = $this->call($mayWrite, $project);
		$this->assertFalse($result['isError'] ?? false, json_encode($result['structuredContent']));
		return $result['structuredContent'];
	}

	private function error(bool $mayWrite, Project $project, string $error): void
	{
		$result = $this->call($mayWrite, $project);
		$this->assertTrue($result['isError'] ?? false, 'should fail: ' . json_encode($result['structuredContent']));
		$this->assertStringContainsString($error, $result['structuredContent']['error']);
	}

	private function folderId(Project $project): int
	{
		return (int) Project::model()->findByPk($project->id, false, true)->files_folder_id;
	}

	/**
	 * A project the user may read: the folder is returned, but only created with a key that may change files and
	 * write permission on the project
	 */
	public function testReadableProject(): void
	{
		$project = $this->createProject($this->createType(Acl::READ_PERMISSION));
		$this->assertSame(0, $this->folderId($project), 'saving a project doesn\'t create its folder');

		$this->assertNull($this->ok(false, $project)['folder'], 'a key that may only read doesn\'t create the folder');
		$this->error(true, $project, 'don\'t have permission to create');
		$this->assertSame(0, $this->folderId($project));

		$folder = Project::model()->findByPk($project->id, false, true)->getFilesFolder();
		$this->folders[] = $folder;
		$result = $this->ok(false, $project)['folder'];
		$this->assertSame((string) $folder->id, $result['folderId']);
		$this->assertFalse($result['mayChange']);
	}

	public function testWritableProject(): void
	{
		$project = $this->createProject($this->createType(Acl::WRITE_PERMISSION));
		$this->assertNull($this->ok(false, $project)['folder']);

		$result = $this->ok(true, $project)['folder'];
		$this->folders[] = Folder::model()->findByPk($result['folderId'], false, true);
		$this->assertSame((string) $this->folderId($project), $result['folderId'], 'the folder is saved to the project');
		$this->assertTrue($result['mayChange']);
	}

	/**
	 * A project the user may not read isn't revealed, also when it has a folder
	 */
	public function testHiddenProject(): void
	{
		$type = new Type();
		$type->name = uniqid('hidden');
		$this->assertTrue($type->save(), var_export($type->getValidationErrors(), true));
		$this->types[] = $type;
		$project = $this->createProject($type);
		$this->folders[] = Project::model()->findByPk($project->id, false, true)->getFilesFolder();

		$this->error(true, $project, 'wasn\'t found');
		$this->error(false, $project, 'wasn\'t found');
	}
}
