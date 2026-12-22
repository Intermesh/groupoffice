<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;
use go\core\model\User;

/**
 * A folder shared with a user who can't read its parent is at the top level for that user
 */
class FileSharedTopLevelTest extends FileNodeTestCase
{
	private function parentIdOf(int $userId, string $id): ?string
	{
		$get = $this->call($userId, 'FileNode/get', ['ids' => [$id], 'properties' => ['parentId']]);
		$this->assertArrayHasKey(0, $get['list'], json_encode($get));
		return $get['list'][0]['parentId'];
	}

	private function query(int $userId, array $filter): array
	{
		return $this->call($userId, 'FileNode/query', ['filter' => $filter])['ids'];
	}

	/**
	 * root (stranger can't read) / b (own ACL, stranger reads) / c and f.txt
	 *
	 * @return string[] b, c and the file
	 */
	private function sharedWithStranger(): array
	{
		$b = $this->folder('b', null, ['acl' => [self::$stranger->getPersonalGroup()->id => Acl::LEVEL_WRITE]]);
		return [$b, $this->folder('c', $b), $this->file('f.txt', $b)];
	}

	public function testASharedFolderIsAtTheTopLevel(): void
	{
		[$b, $c, $file] = $this->sharedWithStranger();

		$this->assertNull($this->parentIdOf(self::$stranger->id, $b));
		$this->assertSame($b, $this->parentIdOf(self::$stranger->id, $c), 'What is in it stays in it');
		$this->assertSame($b, $this->parentIdOf(self::$stranger->id, $file));
		$this->assertSame($this->root->id, $this->parentIdOf(self::$manager->id, $b));
		$this->assertSame($this->root->id, $this->parentIdOf(User::ID_SUPER_ADMIN, $b));

		foreach ([['isTopLevel' => true], ['parentId' => null]] as $filter) {
			$ids = $this->query(self::$stranger->id, $filter);
			$this->assertContains($b, $ids, json_encode($filter));
			$this->assertNotContains($c, $ids);
		}
		$ids = $this->query(self::$stranger->id, ['isTopLevel' => false]);
		$this->assertNotContains($b, $ids);
		$this->assertContains($c, $ids);
		$this->assertContains($file, $ids);

		$this->assertNotContains($b, $this->query(self::$manager->id, ['isTopLevel' => true]));
		$this->assertContains($b, $this->query(self::$manager->id, ['parentId' => $this->root->id]));
	}

	/**
	 * Users reach the folder of an entity, like a contact, through the entity or the navigation of its module
	 */
	public function testAnEntityFolderIsNotAtTheTopLevel(): void
	{
		[$b] = $this->sharedWithStranger();
		$folder = FileNode::findById($b);
		$folder->setEntityInternal(User::entityType()->getId(), self::$stranger->id);
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());

		foreach ([['isTopLevel' => true], ['parentId' => null]] as $filter) {
			$this->assertNotContains($b, $this->query(self::$stranger->id, $filter), json_encode($filter));
		}
		$this->assertContains($b, $this->query(self::$stranger->id, ['isTopLevel' => false]));
	}

	public function testTheHiddenParentIsNotRevealed(): void
	{
		[$b, $c, $file] = $this->sharedWithStranger();

		$this->assertSame([], $this->query(self::$stranger->id, ['parentId' => $this->root->id]));
		$this->assertSame([], $this->query(self::$stranger->id, ['ancestorId' => $this->root->id]));
		$this->assertEqualsCanonicalizing([$c, $file], $this->query(self::$stranger->id, ['ancestorId' => $b]));
		$this->assertSame([$b], $this->query(self::$stranger->id, ['descendantId' => $c]));
		$this->assertEqualsCanonicalizing([$b, $this->root->id], $this->query(self::$manager->id, ['descendantId' => $c]));
	}

	public function testAFolderBelowOneTheUserCantRead(): void
	{
		// root and a are readable, b is not, c is again
		$a = $this->folder('a');
		$b = $this->folder('b', $a, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$c = $this->folder('c', $b, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);

		$this->assertSame($this->root->id, $this->parentIdOf(self::$reader->id, $a));
		$this->assertNull($this->parentIdOf(self::$reader->id, $c));
		$this->assertContains($c, $this->query(self::$reader->id, ['isTopLevel' => true]));
		$this->assertSame([$a], $this->query(self::$reader->id, ['ancestorId' => $this->root->id]));
		$this->assertSame([], $this->query(self::$reader->id, ['descendantId' => $c]));
	}

	public function testSendingTheParentBackIsNotAMove(): void
	{
		[$b] = $this->sharedWithStranger();
		$set = $this->call(self::$stranger->id, 'FileNode/set', ['update' => [$b => ['parentId' => null, 'name' => 'b2']]]);
		$this->assertArrayHasKey($b, $set['updated'] ?? [], json_encode($set));
		$node = FileNode::findById($b);
		$this->assertSame($this->root->id, $node->parentId);
		$this->assertSame('b2', $node->name);
	}

	public function testGettingAccessToTheParentIsAChange(): void
	{
		[$b, $c] = $this->sharedWithStranger();
		// before the stranger reads anything: permission levels are cached for the request
		\go\core\orm\EntityType::push();
		$state = $this->call(self::$stranger->id, 'FileNode/get', ['ids' => []])['state'];

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$this->root->id => ['shareWith/' . self::$stranger->id => FileNode::rightsForLevel(Acl::LEVEL_READ)]]]);
		$this->assertArrayHasKey($this->root->id, $set['updated'] ?? [], json_encode($set));

		$changes = $this->call(self::$stranger->id, 'FileNode/changes', ['sinceState' => $state]);
		$this->assertContains($b, array_merge($changes['created'] ?? [], $changes['updated']), json_encode($changes));
		$this->assertNotContains($c, array_merge($changes['created'] ?? [], $changes['updated']), 'Only what the change is about');
		$this->assertSame($this->root->id, $this->parentIdOf(self::$stranger->id, $b));
	}

	/**
	 * The arrows in the tree
	 */
	public function testFoldersWithSubfolders(): void
	{
		$with = $this->folder('with');
		$this->folder('sub', $with);
		$files = $this->folder('only files');
		$this->file('a.txt', $files);
		$secret = $this->folder('secret inside');
		$this->folder('secret', $secret, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		// the reader can't read this one, but may read what's in it: that's at the top level
		$hidden = $this->folder('hidden', null, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$this->folder('shared', $hidden, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);

		$ids = [$with, $files, $secret, $hidden];
		$this->assertSame([$with], $this->call(self::$reader->id, 'FileNode/withSubfolders', ['ids' => $ids])['ids']);
		$this->assertEqualsCanonicalizing([$with, $secret, $hidden], $this->call(self::$manager->id, 'FileNode/withSubfolders', ['ids' => $ids])['ids']);
		$this->assertSame([], $this->call(self::$stranger->id, 'FileNode/withSubfolders', ['ids' => $ids])['ids']);
		$this->assertSame([], $this->call(self::$reader->id, 'FileNode/withSubfolders', ['ids' => []])['ids']);
	}
}
