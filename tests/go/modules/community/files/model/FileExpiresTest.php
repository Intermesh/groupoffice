<?php

namespace go\modules\community\files\model;

/**
 * The date that the content of a file expires, which is only a reminder
 */
class FileExpiresTest extends FileNodeTestCase
{
	private function setExpires(int $userId, string $id, ?string $date): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$id => ['expiresAt' => $date]]]);
	}

	private function expired(int $userId): array
	{
		return $this->call($userId, 'FileNode/query', ['filter' => ['isExpired' => true], 'sort' => [['property' => 'expiresAt', 'isAscending' => true]]])['ids'];
	}

	public function testOnlyWhoMayChangeTheFile(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->assertArrayHasKey($id, $this->setExpires(self::$reader->id, $id, '2026-01-01T00:00:00Z')['notUpdated'] ?? []);
		$set = $this->setExpires(self::$writer->id, $id, '2026-01-01T00:00:00Z');
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));

		$node = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$id], 'properties' => ['expiresAt']])['list'][0];
		$this->assertSame('2026-01-01', substr($node['expiresAt'], 0, 10));

		$this->setExpires(self::$writer->id, $id, null);
		$this->assertNull(FileNode::findById($id)->expiresAt);
	}

	public function testTheExpiredFiles(): void
	{
		$late = $this->file('late.txt', $this->root->id);
		$early = $this->file('early.txt', $this->root->id);
		$later = $this->file('later.txt', $this->root->id);
		$never = $this->file('never.txt', $this->root->id);
		$trashed = $this->file('trashed.txt', $this->root->id);
		$secret = $this->file('secret.txt', $this->folder('secret', null, ['acl' => [self::$reader->getPersonalGroup()->id => null]]));
		$this->setExpires(self::$manager->id, $late, '2026-02-01T00:00:00Z');
		foreach ([$early, $trashed, $secret] as $id) {
			$this->setExpires(self::$manager->id, $id, '2026-01-01T00:00:00Z');
		}
		$this->setExpires(self::$manager->id, $later, gmdate('Y-m-d\TH:i:s\Z', time() + 86400));
		FileNode::findById($trashed)->moveToTrash();

		$this->assertSame([$early, $late], $this->expired(self::$reader->id));
		$this->assertSame([], $this->expired(self::$stranger->id));

		$others = $this->call(self::$reader->id, 'FileNode/query', ['filter' => ['parentId' => $this->root->id, 'isExpired' => false]])['ids'];
		$this->assertContains($later, $others);
		$this->assertContains($never, $others);
		$this->assertNotContains($late, $others);
	}
}
