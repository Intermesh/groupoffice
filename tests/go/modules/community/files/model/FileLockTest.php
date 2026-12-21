<?php

namespace go\modules\community\files\model;

use go\core\model\User;
use go\modules\community\files\service\FileLocked;

/**
 * Locks of files: a user's own lock through JMAP, the lock that editors share by its ID, and what a lock blocks
 */
class FileLockTest extends FileNodeTestCase
{
	private function lockAs(int $userId, string $id, ?int $lockedBy): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$id => ['lockedBy' => $lockedBy]]]);
	}

	private function update(int $userId, string $id, array $props): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$id => $props]]);
	}

	private function node(string $id): FileNode
	{
		return FileNode::findById($id);
	}

	/**
	 * A user lock of the writer on a new file
	 */
	private function lockedFile(): string
	{
		$id = $this->file(uniqid() . '.txt', $this->root->id);
		$set = $this->lockAs(self::$writer->id, $id, self::$writer->id);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		return $id;
	}

	public function testAUserLocksAFileForThemselves(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$before = $this->node($id);

		$this->lockAs(self::$writer->id, $id, self::$writer->id);

		$get = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$id]]);
		$file = $get['list'][0];
		$this->assertSame(self::$writer->id, $file['lockedBy']);
		$this->assertNull($file['lockExpiresAt'], "A user's lock doesn't expire");
		$this->assertArrayNotHasKey('lockId', $file, 'Whoever has the lock ID holds the lock');
		$this->assertStringNotContainsString((string) $this->node($id)->activeLock()->id, json_encode($get));

		$after = $this->node($id);
		$this->assertEquals($before->modified, $after->modified, "Locking doesn't change the content");
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('files_version')->where('nodeId', '=', $id)->single());

		$folder = $this->call(self::$manager->id, 'FileNode/get', ['ids' => [$this->root->id]]);
		$this->assertArrayNotHasKey('lockedBy', $folder['list'][0], 'A folder has no lock');
	}

	public function testOthersCantChangeALockedFile(): void
	{
		$id = $this->lockedFile();
		$name = $this->node($id)->name;
		$target = $this->folder('target');

		foreach ([
			'rename' => ['name' => 'b.txt'],
			'move' => ['parentId' => $target],
			'replace' => ['blobId' => $this->blobId('other', self::$manager->id)],
			'comment' => ['comment' => 'mine'],
		] as $what => $props) {
			$set = $this->update(self::$manager->id, $id, $props);
			$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], $what . ': ' . json_encode($set));
		}

		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$id]]);
		$this->assertArrayHasKey($id, $set['notDestroyed'] ?? [], json_encode($set));

		$folder = $this->folder('sub');
		$inside = $this->file('in.txt', $folder);
		$this->lockAs(self::$writer->id, $inside, self::$writer->id);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$folder], 'onDestroyRemoveChildren' => true]);
		$this->assertArrayHasKey($folder, $set['notDestroyed'] ?? [], 'Not with its folder: ' . json_encode($set));

		[$status] = $this->request(self::$manager->id, $id, 'PUT', [], 'other');
		$this->assertSame(423, $status);

		$node = $this->node($id);
		$this->assertSame($name, $node->name);
		$this->assertSame(sha1($name), $node->blobId);

		// the one who holds the lock may
		$set = $this->update(self::$writer->id, $id, ['name' => 'b.txt']);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		[$status] = $this->request(self::$writer->id, $id, 'PUT', [], 'mine');
		$this->assertSame(200, $status);
	}

	public function testAReaderCantLock(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$set = $this->lockAs(self::$reader->id, $id, self::$reader->id);
		$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], json_encode($set));
		$this->assertNull($this->node($id)->activeLock());
	}

	public function testOnlyTheUserWhoLockedOrAnAdminUnlocks(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$set = $this->lockAs(self::$manager->id, $id, self::$writer->id);
		$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], 'Not for another user: ' . json_encode($set));

		$id = $this->lockedFile();
		foreach ([null, self::$manager->id] as $lockedBy) {
			$set = $this->lockAs(self::$manager->id, $id, $lockedBy);
			$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], json_encode($set));
		}
		$this->assertSame((int) self::$writer->id, $this->node($id)->activeLock()->userId);

		$set = $this->lockAs(User::ID_SUPER_ADMIN, $id, null);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertNull($this->node($id)->activeLock());

		$id = $this->lockedFile();
		$set = $this->lockAs(self::$writer->id, $id, null);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertNull($this->node($id)->activeLock());
	}

	/**
	 * The lock that a replace reads again is in UTC, also when PHP runs in another time zone
	 */
	public function testTheLockOfAnEditorHoldsInAnyTimeZone(): void
	{
		$id = $this->file('zone.txt', $this->root->id);
		$two = $this->blobId('two', self::$manager->id);
		self::actAs(self::$writer->id);
		$this->node($id)->lock('editor-1');

		self::actAs(self::$manager->id);
		$timeZone = date_default_timezone_get();
		// east of UTC, so a lock of 30 minutes read as local time looks expired
		date_default_timezone_set('Asia/Tokyo');
		try {
			$this->node($id)->replaceContent($two);
			$this->fail('Replaced without the lock ID');
		} catch (FileLocked) {
		} finally {
			date_default_timezone_set($timeZone);
		}
	}

	public function testEditorsShareALockByItsId(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$two = $this->blobId('two', self::$manager->id);
		self::actAs(self::$writer->id);
		$this->node($id)->lock('editor-1');

		self::actAs(self::$manager->id);
		$node = $this->node($id);
		$this->assertTrue($node->isLockedFor());
		$this->assertNotNull($node->getLockExpiresAt(), 'The lock of an editor expires');
		try {
			$node->replaceContent($two);
			$this->fail('Replaced without the lock ID');
		} catch (FileLocked) {
		}
		try {
			$this->node($id)->lock('editor-2');
			$this->fail('Locked over the lock of another user');
		} catch (FileLocked) {
		}

		self::actAs(self::$manager->id);
		$this->assertTrue($this->node($id)->replaceContent($two, null, null, 'editor-1'));
		$this->assertSame(sha1('two'), $this->node($id)->blobId);

		$node = $this->node($id);
		$node->lock('editor-2', 'editor-1');
		$this->assertSame((int) self::$manager->id, $this->node($id)->activeLock()->userId, 'Relocked with the old ID');

		$node = $this->node($id);
		$node->unlock('editor-2');
		$this->assertNull($this->node($id)->activeLock());
		self::actAs(User::ID_SUPER_ADMIN);
	}

	/**
	 * The files service works on the model, without the checks of the JMAP controller
	 */
	public function testTheModelChecksLocksWithoutTheController(): void
	{
		$id = $this->lockedFile();

		self::actAs(self::$manager->id);
		try {
			FileNode::delete(['id' => $id]);
			$this->fail('Deleted a file that another user locked');
		} catch (FileLocked) {
		}
		try {
			$this->node($id)->unlock('not-the-lock-id');
			$this->fail('Unlocked with another lock ID');
		} catch (FileLocked) {
		}

		$free = $this->file(uniqid() . '.txt', $this->root->id);
		self::actAs(self::$reader->id);
		$node = $this->node($free);
		$node->setValues(['lockedBy' => self::$reader->id]);
		$this->assertFalse($node->save(), 'A reader may not lock');
		self::actAs(User::ID_SUPER_ADMIN);

		$this->assertNotNull($this->node($id));
		$this->assertSame((int) self::$writer->id, $this->node($id)->activeLock()->userId);
		$this->assertNull($this->node($free)->activeLock());
	}

	public function testAUserLockSurvivesAnEditor(): void
	{
		$id = $this->lockedFile();

		self::actAs(self::$writer->id);
		$this->node($id)->lock('editor');
		$this->node($id)->unlock('editor');
		self::actAs(User::ID_SUPER_ADMIN);

		$lock = $this->node($id)->activeLock();
		$this->assertSame((int) self::$writer->id, $lock->userId);
		$this->assertTrue($lock->isUserLock());
		$this->assertNotSame('editor', $lock->id);
	}

	public function testAnExpiredLockDoesntBlock(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		self::actAs(self::$writer->id);
		$this->node($id)->lock('editor');
		self::actAs(User::ID_SUPER_ADMIN);
		go()->getDbConnection()->update('files_node', ['lockExpiresAt' => new \go\core\util\DateTime('-1 minute')], ['id' => $id])->execute();

		$set = $this->update(self::$manager->id, $id, ['name' => 'b.txt']);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$get = $this->call(self::$manager->id, 'FileNode/get', ['ids' => [$id]]);
		$this->assertNull($get['list'][0]['lockedBy']);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$id]]);
		$this->assertContains($id, $set['destroyed'] ?? [], json_encode($set));
	}
}
