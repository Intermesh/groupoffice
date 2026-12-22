<?php

namespace go\modules\community\files\model;

use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\model\User;

/**
 * The trash: deleting moves a node there with the ACL and quota it had, and FileNode/restore moves it back
 */
class FileTrashTest extends FileNodeTestCase
{
	private string $trashId;

	private static bool $createdTrash = false;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::$createdTrash = FileNode::findTrashId() === null;
	}

	public static function tearDownAfterClass(): void
	{
		$trashId = FileNode::findTrashId();
		if (self::$createdTrash && $trashId !== null) {
			go()->getDbConnection()->delete('files_node', ['id' => $trashId])->execute();
			$reset = new \ReflectionProperty(FileNode::class, 'trashId');
			$reset->setValue(null, null);
		}
		parent::tearDownAfterClass();
	}

	protected function setUp(): void
	{
		parent::setUp();
		$this->trashId = FileNode::trash()->id;
	}

	private function toTrash(int $userId, string $id): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$id => ['parentId' => $this->trashId]]]);
	}

	private function restore(int $userId, array $ids): array
	{
		return $this->call($userId, 'FileNode/restore', ['ids' => $ids]);
	}

	private function node(string $id): FileNode
	{
		return FileNode::findById($id);
	}

	public function testAClientFindsTheTrashFolder(): void
	{
		foreach ([self::$manager->id, self::$stranger->id] as $userId) {
			$this->assertSame(['folderId' => $this->trashId], $this->call($userId, 'FileNode/trashFolder', []));
		}
	}

	public function testTheTrashFolderIsMadeForAUserWhoIsNoAdministrator(): void
	{
		if (FileNode::findById($this->trashId)->hasChildren()) {
			$this->markTestSkipped('The trash folder of the database has nodes in it');
		}
		go()->getDbConnection()->delete('files_node', ['id' => $this->trashId])->execute();
		(new \ReflectionProperty(FileNode::class, 'trashId'))->setValue(null, null);

		$id = $this->file('deleted.txt', $this->folder('sub'));
		$trashId = $this->call(self::$manager->id, 'FileNode/trashFolder', [])['folderId'];
		$this->assertSame($trashId, FileNode::findTrashId());
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['parentId' => $trashId]]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertTrue($this->node($id)->isInTrash());
	}

	public function testAFileInTheTrashKeepsItsAclAndQuota(): void
	{
		$sub = $this->folder('sub');
		$id = $this->file('a.txt', $sub);
		$aclId = $this->aclIdOf($id);
		$this->root->setQuotaUserIdInternal((int) self::$writer->id);
		$this->assertTrue($this->root->save());

		$set = $this->toTrash(self::$manager->id, $id);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));

		$node = $this->node($id);
		$this->assertSame($this->trashId, $node->parentId);
		$this->assertSame($aclId, $this->aclIdOf($id), 'Only those with access where it was find it');
		$this->assertSame((int) self::$writer->id, $node->getQuotaUserId(), 'It still counts for the quota');
		$this->assertTrue($node->isInTrash());

		$record = $node->findTrashRecord();
		$this->assertSame($sub, (string) $record['originalParentId']);
		$this->assertSame('a.txt', $record['originalName']);
		$this->assertSame([$this->root->id, $sub], array_column($record['originalPath'], 'id'));
		$this->assertSame((string) self::$manager->id, (string) $record['deletedBy']);

		$query = $this->call(self::$reader->id, 'FileNode/query', ['filter' => ['parentId' => $this->trashId]]);
		$this->assertContains($id, $query['ids']);
		$query = $this->call(self::$stranger->id, 'FileNode/query', ['filter' => ['parentId' => $this->trashId]]);
		$this->assertNotContains($id, $query['ids']);
	}

	public function testMovingToTheTrashIsDeleting(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$set = $this->toTrash(self::$writer->id, $id);
		$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], 'Write permission is not enough: ' . json_encode($set));

		self::actAs(self::$writer->id);
		try {
			$this->node($id)->moveToTrash();
			$this->fail('The model moved it without delete permission');
		} catch (Forbidden) {
		}
		self::actAs(User::ID_SUPER_ADMIN);

		// not with a file someone else locked in it
		$folder = $this->folder('locked');
		$locked = $this->file('in.txt', $folder);
		$this->call(self::$writer->id, 'FileNode/set', ['update' => [$locked => ['lockedBy' => self::$writer->id]]]);
		$set = $this->toTrash(self::$manager->id, $folder);
		$this->assertArrayHasKey($folder, $set['notUpdated'] ?? [], json_encode($set));

		// not with a folder in it that the user may not delete
		$folder = $this->folder('mixed');
		$this->folder('readonly', $folder, ['hasOwnAcl' => true, 'acl' => [self::$manager->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$set = $this->toTrash(self::$manager->id, $folder);
		$this->assertArrayHasKey($folder, $set['notUpdated'] ?? [], json_encode($set));

		// the manager may, without permission to add to the trash folder
		$set = $this->toTrash(self::$manager->id, $id);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
	}

	public function testNothingElseGoesIntoTheTrash(): void
	{
		$set = $this->create(User::ID_SUPER_ADMIN, ['f' => ['@type' => 'Directory', 'name' => 'new', 'parentId' => $this->trashId]]);
		$this->assertArrayHasKey('f', $set['notCreated'] ?? [], json_encode($set));

		$folder = $this->folder('deleted');
		$this->toTrash(self::$manager->id, $folder);
		$id = $this->file('a.txt', $this->root->id);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['parentId' => $folder]]]);
		$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], 'Not into a folder in the trash: ' . json_encode($set));

		// a node in a folder in the trash is in the trash already: it would come back in the trash
		$inside = $this->file('in.txt', $this->folder('deleted too'));
		$this->toTrash(self::$manager->id, $this->node($inside)->parentId);
		$set = $this->toTrash(self::$manager->id, $inside);
		$this->assertArrayHasKey($inside, $set['notUpdated'] ?? [], json_encode($set));
		$this->assertNull($this->node($inside)->findTrashRecord());

		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$this->trashId]]);
		$this->assertArrayHasKey($this->trashId, $set['notDestroyed'] ?? [], json_encode($set));
	}

	public function testTheSameNameGetsANumberInTheTrash(): void
	{
		$a = $this->file('a.txt', $this->folder('one'));
		$b = $this->file('a.txt', $this->folder('two'));
		$this->toTrash(self::$manager->id, $a);
		$this->toTrash(self::$manager->id, $b);

		$this->assertSame('a.txt', $this->node($a)->name);
		$this->assertSame('a (1).txt', $this->node($b)->name);

		$set = $this->restore(self::$manager->id, [$b]);
		$this->assertSame([$b], $set['restored'], json_encode($set));
		$this->assertSame('a.txt', $this->node($b)->name, 'It gets its own name back');
	}

	public function testRestoreMovesItBack(): void
	{
		$sub = $this->folder('sub');
		$id = $this->file('a.txt', $sub);
		$aclId = $this->aclIdOf($id);
		$this->toTrash(self::$manager->id, $id);

		$set = $this->restore(self::$reader->id, [$id]);
		$this->assertSame('forbidden', $set['notRestored'][$id]['type'] ?? null, 'Restoring adds to the folder: ' . json_encode($set));
		$set = $this->restore(self::$stranger->id, [$id]);
		$this->assertSame('notFound', $set['notRestored'][$id]['type'] ?? null, json_encode($set));

		$set = $this->restore(self::$manager->id, [$id]);
		$this->assertSame([$id], $set['restored'], json_encode($set));
		$node = $this->node($id);
		$this->assertSame($sub, $node->parentId);
		$this->assertSame($aclId, $this->aclIdOf($id));
		$this->assertNull($node->findTrashRecord());
		$this->assertFalse($node->isInTrash());

		$set = $this->restore(self::$manager->id, [$id]);
		$this->assertSame('notFound', $set['notRestored'][$id]['type'] ?? null, 'Not in the trash anymore');
	}

	public function testRestoreCreatesTheFoldersThatAreGone(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$id = $this->file('f.txt', $b);
		$this->toTrash(self::$manager->id, $id);
		$this->toTrash(self::$manager->id, $a);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$a], 'onDestroyRemoveChildren' => true]);
		$this->assertContains($a, $set['destroyed'] ?? [], json_encode($set));

		$set = $this->restore(self::$manager->id, [$id]);
		$this->assertSame([$id], $set['restored'], json_encode($set));

		$node = $this->node($id);
		$parent = $this->node($node->parentId);
		$this->assertSame('b', $parent->name);
		$this->assertSame('a', $this->node($parent->parentId)->name);
		$this->assertSame($this->root->id, $this->node($parent->parentId)->parentId);
	}

	public function testRestoreDoesntOverwrite(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->toTrash(self::$manager->id, $id);
		$new = $this->file('a.txt', $this->root->id);

		$set = $this->restore(self::$manager->id, [$id]);
		$this->assertSame('alreadyExists', $set['notRestored'][$id]['type'] ?? null, json_encode($set));
		$this->assertSame($new, $set['notRestored'][$id]['existingId']);
		$this->assertTrue($this->node($id)->isInTrash());
	}

	public function testRestoreCanRename(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->toTrash(self::$manager->id, $id);
		$new = $this->file('a.txt', $this->root->id);
		$params = ['ids' => [$id], 'onExists' => 'rename'];

		$set = $this->call(self::$reader->id, 'FileNode/restore', $params);
		$this->assertSame('forbidden', $set['notRestored'][$id]['type'] ?? null, json_encode($set));
		$response = $this->callRaw(self::$manager->id, 'FileNode/restore', ['onExists' => 'replace'] + $params);
		$this->assertSame('error', $response[0], 'Restoring never replaces: ' . json_encode($response));
		$this->assertTrue($this->node($id)->isInTrash());

		$set = $this->call(self::$manager->id, 'FileNode/restore', $params);
		$this->assertSame([$id], $set['restored'], json_encode($set));
		$this->assertSame('a (1).txt', $this->node($id)->name);
		$this->assertSame($this->root->id, $this->node($id)->parentId);
		$this->assertSame('a.txt', $this->node($new)->name);
	}

	public function testTheClientGetsWhereANodeWasDeletedFrom(): void
	{
		$sub = $this->folder('sub');
		$folder = $this->folder('folder', $sub);
		$inside = $this->file('inside.txt', $folder);
		$get = fn(int $userId, string $id) => $this->call($userId, 'FileNode/get', ['ids' => [$id]])['list'][0];
		$this->assertArrayNotHasKey('trashedFrom', $get(self::$manager->id, $folder));

		$this->toTrash(self::$manager->id, $folder);
		$from = $get(self::$manager->id, $folder)['trashedFrom'];
		$this->assertSame([$this->root->name, 'sub'], array_column($from['path'], 'name'));
		$this->assertSame((string) self::$manager->id, $from['deletedBy']);
		$this->assertEqualsWithDelta(time(), strtotime($from['deletedAt']), 60, 'In UTC');
		$this->assertArrayNotHasKey('trashedFrom', $get(self::$manager->id, $inside));

		// the name of a folder that the user may not read isn't told
		$node = $this->node($sub);
		$node->setAcl([self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		$this->root->setAcl([self::$reader->getPersonalGroup()->id => null]);
		$this->assertTrue($this->root->save(), $this->root->getValidationErrorsAsString());
		$file = $this->file('shared.txt', $sub);
		$this->toTrash(\go\core\model\User::ID_SUPER_ADMIN, $file);
		$this->assertSame(['sub'], array_column($get(self::$reader->id, $file)['trashedFrom']['path'], 'name'));
	}

	public function testTheNameOfAGoneFolderIsOnlyForWhoMayReadTheFolderAboveIt(): void
	{
		$gone = $this->folder('gone');
		$node = $this->node($gone);
		$node->setAcl([self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		$file = $this->file('a.txt', $gone);
		$this->toTrash(self::$manager->id, $file);
		$path = fn(int $userId) => array_column($this->call($userId, 'FileNode/get', ['ids' => [$file]])['list'][0]['trashedFrom']['path'], 'name');
		$this->assertSame(['gone'], $path(self::$stranger->id));

		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$gone]]);
		$this->assertSame([$gone], $set['destroyed'], json_encode($set));
		$this->assertSame([$this->root->name, 'gone'], $path(self::$reader->id));
		$this->assertSame([], $path(self::$stranger->id));
	}
}
