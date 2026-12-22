<?php

namespace go\modules\community\files\model;

/**
 * Comments on files and folders, and links between them and other items: for who may read them
 */
class FileCommentsLinksTest extends FileNodeTestCase
{
	private function comment(int $userId, string $nodeId): array
	{
		return $this->call($userId, 'Comment/set', ['create' => ['c' => ['entity' => 'FileNode', 'entityId' => $nodeId, 'text' => 'Looks good']]]);
	}

	private function comments(int $userId, string $nodeId): array
	{
		$ids = $this->call($userId, 'Comment/query', ['filter' => ['entity' => 'FileNode', 'entityId' => $nodeId]])['ids'];
		return $ids ? $this->call($userId, 'Comment/get', ['ids' => $ids])['list'] : [];
	}

	public function testComments(): void
	{
		foreach ([$this->file('a.txt', $this->root->id), $this->folder('folder')] as $id) {
			$set = $this->comment(self::$reader->id, $id);
			$this->assertArrayHasKey('c', $set['created'] ?? [], json_encode($set));
			$this->assertSame(['Looks good'], array_column($this->comments(self::$writer->id, $id), 'text'));

			$this->assertArrayHasKey('c', $this->comment(self::$stranger->id, $id)['notCreated'] ?? []);
			$this->assertSame([], $this->comments(self::$stranger->id, $id));
		}
	}

	public function testLinks(): void
	{
		$file = $this->file('a.txt', $this->root->id);
		$folder = $this->folder('folder');
		$link = ['fromEntity' => 'FileNode', 'fromId' => $file, 'toEntity' => 'FileNode', 'toId' => $folder];

		$this->assertArrayHasKey('l', $this->call(self::$stranger->id, 'Link/set', ['create' => ['l' => $link]])['notCreated'] ?? []);
		$set = $this->call(self::$reader->id, 'Link/set', ['create' => ['l' => $link]]);
		$this->assertArrayHasKey('l', $set['created'] ?? [], json_encode($set));

		// both ways, by the type that the client shows them with
		foreach ([[$file, 'Directory'], [$folder, 'File']] as [$from, $type]) {
			$filter = ['entity' => 'FileNode', 'entityId' => $from, 'entities' => [['name' => 'FileNode', 'filter' => $type]]];
			$this->assertCount(1, $this->call(self::$reader->id, 'Link/query', ['filter' => $filter])['ids']);
			$this->assertSame([], $this->call(self::$stranger->id, 'Link/query', ['filter' => $filter])['ids']);
		}
	}
}
