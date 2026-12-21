<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;
use go\modules\community\notes\model\NoteBook;

/**
 * The own ACL of a folder that inherits again, or that is destroyed, is removed by the garbage collection of the core
 * (Acl::findStale()), once no node uses it any more, also not in the trash, and the change log and history are done
 * with it
 */
class FileAclCleanupTest extends FileNodeTestCase
{
	/**
	 * Whether the ACL is stale once the change log and history no longer have entries for it, as they keep an ACL for
	 * who may read those
	 */
	private function isStale(int $aclId): bool
	{
		go()->getDbConnection()->delete('core_change', ['aclId' => $aclId])->execute();
		go()->getDbConnection()->delete('history_log_entry', ['aclId' => $aclId])->execute();
		return Acl::findStale()->andWhere('core_acl.id', '=', $aclId)->single() !== null;
	}

	private function collect(int $aclId): void
	{
		$this->assertTrue(Acl::delete(Acl::findStale()->andWhere('core_acl.id', '=', $aclId)));
	}

	private function ownAclFolder(): string
	{
		return $this->folder('a', null, ['acl' => [self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]]);
	}

	public function testTheAclOfAFolderThatInheritsAgainIsCollected(): void
	{
		$a = $this->ownAclFolder();
		$own = $this->aclIdOf($a);
		$this->assertFalse($this->isStale($own));

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['hasOwnAcl' => false]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertSame($this->aclIdOf($this->root->id), $this->aclIdOf($a));

		$this->assertTrue($this->isStale($own));
		$this->collect($own);
		$this->assertNull(Acl::findById($own));
		$this->assertFalse($this->isStale($this->aclIdOf($this->root->id)));
	}

	public function testTheTrashKeepsItInUse(): void
	{
		$a = $this->ownAclFolder();
		$own = $this->aclIdOf($a);
		$file = $this->file('f.txt', $a);
		FileNode::findById($file)->moveToTrash();
		$this->assertSame($own, $this->aclIdOf($file), 'A node in the trash keeps its ACL');

		$this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['hasOwnAcl' => false]]]);
		$this->assertFalse($this->isStale($own), 'The file in the trash still uses it');

		$this->assertTrue(FileNode::delete(['id' => $file]));
		$this->assertTrue($this->isStale($own));
		$this->collect($own);
	}

	public function testTheAclOfADestroyedFolderIsCollected(): void
	{
		$a = $this->ownAclFolder();
		$own = $this->aclIdOf($a);
		$this->assertTrue(FileNode::delete(['id' => $a]));
		$this->assertTrue($this->isStale($own));
		$this->collect($own);
	}

	/**
	 * The folder of an entity has the ACL of the entity. Destroying the folder doesn't make that ACL stale: the entity
	 * still uses it. An own ACL in the folder is collected.
	 */
	public function testTheAclOfAnEntityStaysWhenItsFolderIsDestroyed(): void
	{
		$noteBook = new NoteBook();
		$noteBook->name = uniqid('aclcleanup');
		$this->assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());
		try {
			$entityAclId = (int) $noteBook->findAclId();
			$folder = new FileNode();
			$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => 'notebook', 'parentId' => $this->root->id]);
			$folder->setEntityInternal(NoteBook::entityType()->getId(), (int) $noteBook->id);
			$folder->setAclIdInternal($entityAclId);
			$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
			$this->assertSame($entityAclId, $this->aclIdOf($folder->id));
			$this->file('f.txt', $folder->id);
			$own = $this->aclIdOf($this->folder('own', $folder->id, ['acl' => [self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]]));
			$this->assertNotSame($entityAclId, $own);

			$this->assertTrue(FileNode::delete(['id' => $folder->id]));
			$this->assertFalse($this->isStale($entityAclId), 'The note book still uses it');
			$this->assertTrue($this->isStale($own));

			$this->assertTrue(Acl::delete(Acl::findStale()->andWhere('core_acl.id', 'IN', [$entityAclId, $own])));
			$this->assertNull(Acl::findById($own));
			$this->assertNotNull(Acl::findById($entityAclId), 'The garbage collection leaves the ACL of the note book');
			$this->assertSame($entityAclId, (int) NoteBook::findById($noteBook->id)->findAclId());
		} finally {
			NoteBook::delete(['id' => $noteBook->id]);
		}
	}
}
