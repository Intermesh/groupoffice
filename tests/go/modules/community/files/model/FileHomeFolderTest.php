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
	 * The home folders that the test made. The users of the fixtures were created while the old module was in use, so
	 * they have no home folder yet; the administrator may have one.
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
		$homeOf = (int) ($params['userId'] ?? $userId);
		$existed = FileNode::find()->selectSingleValue('node.id')->where('node.role', '=', FileNode::ROLE_HOME)
			->andWhere('node.quotaUserId', '=', $homeOf)->single();
		$response = $this->callRaw($userId, 'FileNode/homeFolder', $params);
		if (!$existed && isset($response[1]['folderId'])) {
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

	/**
	 * GroupOffice has one JMAP account, so the role "home" is only the user's own home folder, also for an administrator
	 * who sees the home folders of all users
	 */
	public function testHomeIsOnlyTheRoleOfTheOwnHomeFolder(): void
	{
		$writerHome = $this->homeFolder(self::$writer->id)[1]['folderId'];
		$adminHome = $this->homeFolder(User::ID_SUPER_ADMIN)[1]['folderId'];

		$role = fn(int $userId, string $id) => $this->call($userId, 'FileNode/get', ['ids' => [$id], 'properties' => ['role']])['list'][0]['role'];
		$this->assertSame(FileNode::ROLE_HOME, $role(self::$writer->id, $writerHome));
		$this->assertNull($role(User::ID_SUPER_ADMIN, $writerHome));
		$this->assertSame(FileNode::ROLE_HOME, $role(User::ID_SUPER_ADMIN, $adminHome));

		$query = fn(int $userId, array $filter) => $this->call($userId, 'FileNode/query', ['filter' => $filter])['ids'];
		$this->assertSame([$writerHome], $query(self::$writer->id, ['role' => FileNode::ROLE_HOME]));
		$this->assertSame([$adminHome], $query(User::ID_SUPER_ADMIN, ['role' => FileNode::ROLE_HOME]));

		$this->assertContains($writerHome, $query(self::$writer->id, ['hasAnyRole' => true]));
		$this->assertNotContains($writerHome, $query(User::ID_SUPER_ADMIN, ['hasAnyRole' => true]));
		$this->assertContains($adminHome, $query(User::ID_SUPER_ADMIN, ['hasAnyRole' => true]));
		$this->assertContains($writerHome, $query(User::ID_SUPER_ADMIN, ['hasAnyRole' => false, 'parentId' => FileNode::findById($writerHome)->parentId]));
		$this->assertNotContains($adminHome, $query(User::ID_SUPER_ADMIN, ['hasAnyRole' => false, 'parentId' => FileNode::findById($adminHome)->parentId]));

		$this->assertTrue(FileNode::findById($writerHome)->isProtected(), 'it stays protected for everyone');
	}

	public function testOnlyWhenTheNewModuleIsInUse(): void
	{
		FilesService::useImplementation(\go\modules\community\files\service\LegacyFilesService::class);
		$response = $this->homeFolder(self::$writer->id);
		$this->assertSame('error', $response[0], json_encode($response));
	}
}
