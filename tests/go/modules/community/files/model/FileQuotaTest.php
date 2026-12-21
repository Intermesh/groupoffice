<?php

namespace go\modules\community\files\model;

/**
 * Quota: the files in a folder count for the quota of its quota user, with their versions, also in subfolders and after
 * a move
 */
class FileQuotaTest extends FileNodeTestCase
{
	/**
	 * Content of 400 KB, three of them don't fit in a quota of 1 MB
	 */
	private static function content(string $tag): string
	{
		return str_pad($tag, 400 * 1024, '.');
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->root->setQuotaUserIdInternal((int) self::$writer->id);
		$this->assertTrue($this->root->save(), $this->root->getValidationErrorsAsString());
		$this->setDiskQuota((int) self::$writer->id, 1);
	}

	protected function tearDown(): void
	{
		$this->setDiskQuota((int) self::$writer->id, null);
		$this->setDiskQuota((int) self::$reader->id, null);
		parent::tearDown();
	}

	private function setDiskQuota(int $userId, ?int $megaBytes): void
	{
		go()->getDbConnection()->update('core_user', ['disk_quota' => $megaBytes], ['id' => $userId])->execute();
	}

	private function createFile(string $name, string $content, ?string $parentId = null): array
	{
		return $this->create(self::$manager->id, ['f' => [
			'@type' => 'File', 'name' => $name, 'parentId' => $parentId ?? $this->root->id,
			'blobId' => $this->blobId($content, self::$manager->id)
		]]);
	}

	public function testFilesCountForTheQuotaUserOfTheirFolder(): void
	{
		$sub = $this->folder('sub');
		$this->assertSame((int) self::$writer->id, FileNode::findById($sub)->getQuotaUserId(), 'A subfolder inherits it');

		$set = $this->createFile('a.txt', self::content('a'), $sub);
		$id = $set['created']['f']['id'];
		$this->assertSame(400 * 1024, FileNode::usage((int) self::$writer->id));

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId(self::content('b'), self::$manager->id)]]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertSame(800 * 1024, FileNode::usage((int) self::$writer->id), 'The version counts too');
		$this->assertSame(0, FileNode::usage((int) self::$manager->id), 'Not for the user who uploaded it');
	}

	public function testContentThatDoesntFitIsRefused(): void
	{
		$this->assertArrayHasKey('f', $this->createFile('a.txt', self::content('a'))['created'] ?? []);
		$id = $this->createFile('b.txt', self::content('b'))['created']['f']['id'];

		$set = $this->createFile('c.txt', self::content('c'));
		$this->assertSame('overQuota', $set['notCreated']['f']['type'] ?? null, json_encode($set));

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId(self::content('d'), self::$manager->id)]]]);
		$this->assertSame('overQuota', $set['notUpdated'][$id]['type'] ?? null, json_encode($set));

		[$status] = $this->request(self::$manager->id, $id, 'PUT', [], self::content('e'));
		$this->assertSame(507, $status);

		$this->assertSame(sha1(self::content('b')), FileNode::findById($id)->blobId);
		$this->assertSame(800 * 1024, FileNode::usage((int) self::$writer->id));

		// smaller content fits, and without a quota anything does
		$this->assertArrayHasKey('f', $this->createFile('small.txt', 'small')['created'] ?? []);
		$this->setDiskQuota((int) self::$writer->id, null);
		$this->assertArrayHasKey('f', $this->createFile('c.txt', self::content('c'))['created'] ?? []);
	}

	public function testAMoveCountsForTheQuotaUserOfTheTarget(): void
	{
		$other = $this->folder('other');
		$otherNode = FileNode::findById($other);
		$otherNode->setQuotaUserIdInternal((int) self::$reader->id);
		$this->assertTrue($otherNode->save());

		$folder = $this->folder('moving');
		$sub = $this->folder('deeper', $folder);
		$this->createFile('a.txt', self::content('a'), $sub);
		$this->assertSame(400 * 1024, FileNode::usage((int) self::$writer->id));

		$this->setDiskQuota((int) self::$reader->id, null);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['parentId' => $other]]]);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));

		$this->assertSame(0, FileNode::usage((int) self::$writer->id));
		$this->assertSame(400 * 1024, FileNode::usage((int) self::$reader->id), 'The whole subtree moved to the other quota');
		$this->assertSame((int) self::$reader->id, FileNode::findById($sub)->getQuotaUserId());

		// back into a quota that has no room for it
		$this->createFile('b.txt', self::content('b'));
		$this->createFile('c.txt', self::content('c'));
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['parentId' => $this->root->id]]]);
		$this->assertSame('overQuota', $set['notUpdated'][$folder]['type'] ?? null, json_encode($set));
		$this->assertSame((int) self::$reader->id, FileNode::findById($sub)->getQuotaUserId());
	}

	private static function jmapQuotaUsed(int $userId): ?int
	{
		$used = go()->getDbConnection()->selectSingleValue('used')->from('core_quota')
			->where(['userId' => $userId, 'provider' => 'community/files'])->single();
		return $used === null || $used === false ? null : (int) $used;
	}

	/**
	 * When the new module is in use, the JMAP Quota follows the usage after the response: on new content, versions,
	 * moves to another quota and deletes
	 */
	public function testTheJmapQuotaFollowsTheFiles(): void
	{
		$writer = (int) self::$writer->id;
		$reader = (int) self::$reader->id;
		go()->getDbConnection()->delete('core_quota', ['userId' => [$writer, $reader]])->execute();
		$this->setDiskQuota($writer, 10);

		// the old module is in use: its quota counts its own files
		\go\core\http\PostResponseProcessor::get()->runTasks();
		\go\modules\community\files\service\FilesService::useImplementation(\go\modules\community\files\service\LegacyFilesService::class);
		$before = self::jmapQuotaUsed($writer);
		$this->createFile('old.txt', self::content('old'));
		\go\core\http\PostResponseProcessor::get()->runTasks();
		$this->assertSame($before, self::jmapQuotaUsed($writer));

		\go\modules\community\files\service\FilesService::useImplementation(\go\modules\community\files\service\FileNodeFilesService::class);
		try {
			$id = $this->createFile('a.txt', self::content('a'))['created']['f']['id'];
			\go\core\http\PostResponseProcessor::get()->runTasks();
			$this->assertSame(800 * 1024, self::jmapQuotaUsed($writer));

			$this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId(self::content('b'), self::$manager->id)]]]);
			\go\core\http\PostResponseProcessor::get()->runTasks();
			$this->assertSame(1200 * 1024, self::jmapQuotaUsed($writer), 'with the version');

			$other = $this->folder('other');
			$otherNode = FileNode::findById($other);
			$otherNode->setQuotaUserIdInternal($reader);
			$this->assertTrue($otherNode->save());
			$this->setDiskQuota($reader, 10);
			$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['parentId' => $other]]]);
			$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
			\go\core\http\PostResponseProcessor::get()->runTasks();
			$this->assertSame(400 * 1024, self::jmapQuotaUsed($writer), 'the file left this quota');
			$this->assertSame(800 * 1024, self::jmapQuotaUsed($reader), 'and came in this one');

			$this->assertTrue(FileNode::delete(['id' => $other]));
			\go\core\http\PostResponseProcessor::get()->runTasks();
			$this->assertSame(0, self::jmapQuotaUsed($reader), 'deleted with its folder');
		} finally {
			\go\modules\community\files\service\FilesService::useImplementation(null);
			go()->getDbConnection()->delete('core_quota', ['userId' => [$writer, $reader]])->execute();
		}
	}

	/**
	 * Set the config, with the quota of the installation in KB as "quota"
	 */
	private function setConfig(array $config): void
	{
		go()->setConfig($config);
		// the free space is calculated once per request
		$property = new \ReflectionProperty(go(), 'storageFreeSpace');
		$property->setValue(go(), null);
	}

	public function testTheInstallationQuotaOnlyCountsNewContent(): void
	{
		$this->setDiskQuota((int) self::$writer->id, null);
		$other = $this->folder('other');
		$otherNode = FileNode::findById($other);
		$otherNode->setQuotaUserIdInternal((int) self::$reader->id);
		$this->assertTrue($otherNode->save());
		$folder = $this->folder('moving');
		$this->createFile('a.txt', self::content('a'), $folder);

		// room for 100 KB more
		$config = go()->getConfig();
		$this->setConfig(['quota' => intdiv(go()->getSettings()->fileStorageUsage, 1024) + 100] + $config);
		try {
			$set = $this->createFile('b.txt', self::content('b'));
			$this->assertSame('overQuota', $set['notCreated']['f']['type'] ?? null, json_encode($set));

			$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['parentId' => $other]]]);
			$this->assertArrayHasKey($folder, $set['updated'] ?? [], 'A move adds nothing to the disk: ' . json_encode($set));
		} finally {
			$this->setConfig($config);
		}
	}
}
