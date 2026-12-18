<?php

namespace go\modules\community\files\model;

use go\core\mail\Message;
use go\core\model\Acl;
use go\core\model\User;

/**
 * E-mails about changes in folders: who may ask for them, what is queued for whom, and what is sent
 */
class FileNotificationTest extends FileNodeTestCase
{
	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('files_notification', ['userId' => [
			self::$manager->id, self::$writer->id, self::$reader->id, self::$stranger->id,
		]])->execute();
		parent::tearDown();
	}

	private function notify(int $userId, string $folderId, bool $notify = true): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$folderId => ['notify' => $notify]]]);
	}

	/**
	 * What is queued for a user, as "type name"
	 */
	private function queued(int $userId): array
	{
		$rows = go()->getDbConnection()->select('type, name, oldName, toPath')->from('files_notification')
			->where('userId', '=', $userId)->orderBy(['id' => 'ASC'])->all();
		return array_map(fn($r) => trim($r['type'] . ' ' . $r['name'] . ($r['oldName'] !== null ? ' from ' . $r['oldName'] : '')
			. ($r['toPath'] !== null ? ' to ' . $r['toPath'] : '')), $rows);
	}

	public function testReadersMayAskForNotificationsOfFolders(): void
	{
		$folder = $this->folder('watched');
		$changed = go()->getDbConnection()->selectSingleValue('changed')->from('files_node')->where('id', '=', $folder)->single();

		$set = $this->notify(self::$reader->id, $folder);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));
		$get = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$folder], 'properties' => ['notify']]);
		$this->assertTrue($get['list'][0]['notify']);
		$get = $this->call(self::$writer->id, 'FileNode/get', ['ids' => [$folder], 'properties' => ['notify']]);
		$this->assertFalse($get['list'][0]['notify'], 'Per user');
		$this->assertSame($changed, go()->getDbConnection()->selectSingleValue('changed')->from('files_node')->where('id', '=', $folder)->single(),
			'Not a change of the folder');

		$set = $this->notify(self::$stranger->id, $folder);
		$this->assertArrayNotHasKey($folder, $set['updated'] ?? [], json_encode($set));

		$file = $this->file('a.txt', $folder);
		$set = $this->notify(self::$reader->id, $file);
		$this->assertArrayHasKey($file, $set['notUpdated'] ?? [], 'Only folders: ' . json_encode($set));
	}

	public function testNotTheTrash(): void
	{
		$trash = FileNode::trash();
		$set = $this->notify(self::$reader->id, $trash->id);
		$this->assertArrayHasKey($trash->id, $set['notUpdated'] ?? [], 'Everyone may read the trash: ' . json_encode($set));

		$folder = $this->folder('trashed');
		FileNode::findById($folder)->moveToTrash();
		$set = $this->notify(self::$manager->id, $folder);
		$this->assertArrayHasKey($folder, $set['notUpdated'] ?? [], json_encode($set));
	}

	public function testChangesAreQueuedForOthersWhoMayReadTheFolder(): void
	{
		$folder = $this->folder('watched');
		$this->notify(self::$reader->id, $folder);
		$this->notify(self::$writer->id, $folder);

		$created = $this->create(self::$writer->id, ['f' => ['@type' => 'File', 'name' => 'a.txt', 'parentId' => $folder,
			'blobId' => $this->blobId('a', self::$writer->id)]]);
		$id = $created['created']['f']['id'];
		$this->call(self::$writer->id, 'FileNode/set', ['update' => [$id => ['name' => 'b.txt']]]);
		$this->call(self::$writer->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId('b', self::$writer->id)]]]);
		$this->call(self::$writer->id, 'FileNode/set', ['update' => [$id => ['comment' => 'not a change of the content']]]);

		$this->assertSame(['added a.txt', 'renamed b.txt from a.txt', 'updated b.txt'], $this->queued(self::$reader->id));
		$this->assertSame([], $this->queued(self::$writer->id), 'Not who made the change');

		$this->folder('private', $folder, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$this->assertSame(['added a.txt', 'renamed b.txt from a.txt', 'updated b.txt'], $this->queued(self::$reader->id),
			'Not a folder in it that the user may not read');

		$this->notify(self::$stranger->id, $folder);
		go()->getDbConnection()->replace('files_node_user', ['nodeId' => $folder, 'userId' => self::$stranger->id, 'notify' => true])->execute();
		$this->file('c.txt', $folder);
		$this->assertSame([], $this->queued(self::$stranger->id), 'Not who may not read it');
	}

	public function testChangesInSubfoldersToo(): void
	{
		$top = $this->folder('top');
		$sub = $this->folder('sub', $top);
		$this->notify(self::$reader->id, $top);
		$this->notify(self::$reader->id, $sub);
		$this->notify(self::$writer->id, $top);
		go()->getDbConnection()->delete('files_notification', ['userId' => [self::$reader->id, self::$writer->id]])->execute();

		$this->file('deep.txt', $this->folder('deeper', $sub));
		$this->assertSame(['added deeper', 'added deep.txt'], $this->queued(self::$reader->id), 'Once, also when notified of both');
		$this->assertSame(['added deeper', 'added deep.txt'], $this->queued(self::$writer->id));
		$this->assertSame($this->root->name . '/top/sub/deeper',
			go()->getDbConnection()->selectSingleValue('path')->from('files_notification')->where('userId', '=', self::$writer->id)
				->andWhere('name', '=', 'deep.txt')->single());
	}

	public function testAMoveOnlyTellsWhereToWhoMayReadIt(): void
	{
		$from = $this->folder('from');
		$open = $this->folder('open');
		$private = $this->folder('private', null, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$this->notify(self::$reader->id, $from);
		$this->notify(self::$writer->id, $from);
		$a = $this->file('a.txt', $from);
		$b = $this->file('b.txt', $from);
		go()->getDbConnection()->delete('files_notification', ['userId' => [self::$reader->id, self::$writer->id]])->execute();

		$this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['parentId' => $open], $b => ['parentId' => $private]]]);

		$this->assertSame(['moved a.txt to ' . $this->root->name . '/open', 'moved b.txt'], $this->queued(self::$reader->id));
		$this->assertSame(['moved a.txt to ' . $this->root->name . '/open', 'moved b.txt to ' . $this->root->name . '/private'],
			$this->queued(self::$writer->id));
		$lines = FileNotification::digest(self::$reader->id)['lines'];
		$this->assertStringContainsString('b.txt was moved out of', $lines[1]);
		$this->assertStringNotContainsString('private', implode("\n", $lines));
	}

	public function testDeletingQueuesOneChangePerDeletedNode(): void
	{
		$watched = $this->folder('watched');
		$this->notify(self::$reader->id, $watched);
		$gone = $this->folder('gone', $watched);
		$sub = $this->folder('sub', $gone);
		$this->notify(self::$reader->id, $gone);
		$this->file('x.txt', $sub);
		$trashed = $this->file('t.txt', $watched);
		go()->getDbConnection()->delete('files_notification', ['userId' => self::$reader->id])->execute();

		$this->assertTrue(FileNode::delete(['id' => [$gone, $sub]]));
		FileNode::findById($trashed)->moveToTrash();
		$this->assertSame(['deleted gone', 'deleted t.txt'], $this->queued(self::$reader->id));
	}

	public function testNothingFromAFolderInTheTrash(): void
	{
		$folder = $this->folder('watched');
		$this->notify(self::$reader->id, $folder);
		$file = $this->file('a.txt', $folder);
		FileNode::findById($folder)->moveToTrash();
		go()->getDbConnection()->delete('files_notification', ['userId' => self::$reader->id])->execute();

		$this->assertTrue(FileNode::delete(['id' => $file]));
		$this->assertSame([], $this->queued(self::$reader->id));
	}

	public function testNothingFromAFolderTheUserMayNotReadAnymore(): void
	{
		$folder = $this->folder('watched');
		$this->notify(self::$reader->id, $folder);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['acl' => [self::$reader->getPersonalGroup()->id => null]]]]);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));

		// a folder in it that the user may read
		$this->folder('shared', $folder, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$this->assertSame([], $this->queued(self::$reader->id));
	}

	public function testTheDestinationIsCheckedAgainWhenSent(): void
	{
		$from = $this->folder('from');
		$to = $this->folder('to');
		$this->notify(self::$reader->id, $from);
		$a = $this->file('a.txt', $from);
		go()->getDbConnection()->delete('files_notification', ['userId' => self::$reader->id])->execute();
		$this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['parentId' => $to]]]);
		$this->assertSame(['moved a.txt to ' . $this->root->name . '/to'], $this->queued(self::$reader->id));

		$this->call(self::$manager->id, 'FileNode/set', ['update' => [$to => ['acl' => [self::$reader->getPersonalGroup()->id => null]]]]);
		$lines = FileNotification::digest(self::$reader->id)['lines'];
		$this->assertCount(1, $lines);
		$this->assertStringNotContainsString('/to', $lines[0]);
	}

	public function testWhoLostAccessGetsNothing(): void
	{
		$folder = $this->folder('watched');
		$this->notify(self::$reader->id, $folder);
		$this->file('a.txt', $folder);
		$this->assertCount(1, FileNotification::digest(self::$reader->id)['lines']);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['acl' => [self::$reader->getPersonalGroup()->id => null]]]]);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));
		$digest = FileNotification::digest(self::$reader->id);
		$this->assertSame([], $digest['lines']);
		$this->assertCount(1, $digest['ids'], 'It is removed from the queue');
	}

	public function testTheCronJobSendsAndEmptiesTheQueue(): void
	{
		$folder = $this->folder('watched');
		$this->notify(self::$reader->id, $folder);
		$this->call(self::$writer->id, 'FileNode/set', ['create' => ['f' => ['@type' => 'Directory', 'name' => 'new', 'parentId' => $folder]]]);

		$sent = [];
		$count = FileNotification::sendAll(function (Message $message, User $user) use (&$sent) {
			if (in_array($user->id, [self::$manager->id, self::$writer->id, self::$reader->id, self::$stranger->id])) {
				$sent[$user->id] = $message->getBody();
			}
		});
		$this->assertGreaterThanOrEqual(1, $count);
		$this->assertEquals([self::$reader->id], array_keys($sent));
		$this->assertStringContainsString('new was added to ' . $this->root->name . '/watched by ' . self::$writer->displayName, $sent[self::$reader->id]);
		$this->assertSame([], $this->queued(self::$reader->id));
	}
}
