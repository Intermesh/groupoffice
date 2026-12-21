<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\service\FileNodeFilesService;
use go\modules\community\files\service\FilesService;

/**
 * FileNode/homeFolder: users find their own home folder, and only administrators that of another user
 */
class FileHomeFolderTest extends FileNodeTestCase
{
	/**
	 * The users of the fixtures were created while the old module was in use, so they have no home folder yet
	 *
	 * @var string[]
	 */
	private array $homeFolderIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		FilesService::useImplementation(FileNodeFilesService::class);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			if ($this->homeFolderIds) {
				FileNode::deleteInternal(['id' => $this->homeFolderIds]);
			}
		} finally {
			FilesService::useImplementation(null);
			parent::tearDown();
		}
	}

	private function homeFolder(int $userId, array $params = []): array
	{
		$response = $this->callRaw($userId, 'FileNode/homeFolder', $params);
		if (isset($response[1]['folderId'])) {
			$this->homeFolderIds[] = $response[1]['folderId'];
		}
		return $response;
	}

	public function testAUserFindsTheirHomeFolder(): void
	{
		$response = $this->homeFolder(self::$writer->id);
		$this->assertSame('FileNode/homeFolder', $response[0], json_encode($response));
		$folderId = $response[1]['folderId'];

		$home = FileNode::findById($folderId);
		$this->assertSame(FileNode::ROLE_HOME, $home->getRole());
		$this->assertSame((int) self::$writer->id, $home->getQuotaUserId());
		$this->assertSame(User::findById(self::$writer->id, ['homeDir'])->homeDir, FilesService::system()->folderPath((int) $folderId));
		self::actAs(self::$writer->id);
		$this->assertSame(Acl::LEVEL_MANAGE, FileNode::findById($folderId)->getPermissionLevel());

		$this->assertSame($folderId, $this->homeFolder(self::$writer->id)[1]['folderId'], 'it is made once');
		$this->assertSame($folderId, $this->homeFolder(self::$writer->id, ['userId' => (string) self::$writer->id])[1]['folderId']);
	}

	public function testOnlyAnAdministratorFindsTheHomeFolderOfAnotherUser(): void
	{
		$response = $this->homeFolder(self::$reader->id, ['userId' => (string) self::$writer->id]);
		$this->assertSame(['error', 'forbidden'], [$response[0], $response[1]['type'] ?? null], json_encode($response));

		$response = $this->homeFolder(User::ID_SUPER_ADMIN, ['userId' => (string) self::$writer->id]);
		$this->assertSame('FileNode/homeFolder', $response[0], json_encode($response));
		$this->assertSame(FileNode::ROLE_HOME, FileNode::findById($response[1]['folderId'])->getRole());
		$this->assertSame((int) self::$writer->id, FileNode::findById($response[1]['folderId'])->getQuotaUserId());
	}

	public function testOnlyWhenTheNewModuleIsInUse(): void
	{
		FilesService::useImplementation(null);
		$response = $this->homeFolder(self::$writer->id);
		$this->assertSame('error', $response[0], json_encode($response));
	}
}
