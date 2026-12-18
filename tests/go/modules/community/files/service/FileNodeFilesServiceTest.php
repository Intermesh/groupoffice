<?php

namespace go\modules\community\files\service;

use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\model\FileNode;
use go\modules\community\notes\model\NoteBook;

/**
 * The tests of the files service on the new files module, and what only the new module does
 */
class FileNodeFilesServiceTest extends FilesServiceTest
{
	protected static function implementation(): string
	{
		return FileNodeFilesService::class;
	}

	protected static function deleteFromTrash(array $fileIds): void
	{
		FileNode::delete(['id' => $fileIds]);
	}

	private static function isTopLevelFor(int $userId, string $nodeId): bool
	{
		self::actAs($userId);
		return FileNode::find()->selectSingleValue('node.id')->filter(['isTopLevel' => true])
			->andWhere('node.id', '=', $nodeId)->single() !== null;
	}

	/**
	 * The folder uses the ACL of the entity itself, so a change of the entity's permissions applies at once
	 */
	public function testTheEntityFolderSharesTheAclOfTheEntity(): void
	{
		$folder = FileNode::findById((string) $this->folder());
		$noteBook = NoteBook::findById($folder->getEntityId());

		$this->assertTrue($folder->getHasOwnAcl());
		$this->assertSame($noteBook->findAclId(), $folder->findAclId());
		$this->assertSame(NoteBook::entityType()->getId(), $folder->getEntityTypeId());

		// no check as the stranger before: the levels are cached for the request
		self::actAs(User::ID_SUPER_ADMIN);
		$noteBook->setAcl([self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());

		self::actAs(self::$stranger->id);
		$this->assertSame(Acl::LEVEL_READ, FilesService::get()->folderPermissionLevel((int) $folder->id));
	}

	/**
	 * Users reach the folder of an entity through the entity, not at their top level, also when they can't read the
	 * folders above it
	 */
	public function testAnEntityFolderIsNeverAtTheTopLevel(): void
	{
		$folderId = (string) $this->folder();
		$this->assertFalse(self::isTopLevelFor(self::$reader->id, $folderId));

		// the same folder without entity is shared with the reader, at the top level
		$folder = FileNode::findById($folderId);
		$folder->setEntityInternal(null, null);
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		$this->assertTrue(self::isTopLevelFor(self::$reader->id, $folderId));
	}

	/**
	 * Only for the server: the client changes the permissions of an entity's folder at the entity
	 */
	public function testTheEntityAclCanOnlyBeSetInternally(): void
	{
		$folder = FileNode::findById((string) $this->folder());
		self::actAs(User::ID_SUPER_ADMIN);
		$folder->setAcl([self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertFalse($folder->save());

		$folder = FileNode::findById($folder->id);
		$noteBook = NoteBook::findById($folder->getEntityId());
		$folder->setAclIdInternal($noteBook->findAclId());
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		$folder->setAcl([self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertFalse($folder->save(), 'setting the ACL internally only counts for that save');
	}

	/**
	 * A folder that the system creates at the top level is not of the user who happened to trigger it
	 */
	public function testTheSystemCreatesTopLevelFoldersAsTheAdministrator(): void
	{
		self::actAs(self::$owner->id);
		$folder = FilesService::system()->ensureFolder(uniqid('top') . '/sub');
		$top = FileNode::findById((string) $folder->parentId);
		try {
			$this->assertNull($top->parentId);
			$this->assertSame((string) User::ID_SUPER_ADMIN, (string) $top->createdBy);
			$this->assertSame(0, FilesService::get()->folderPermissionLevel((int) $top->id));
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			FilesService::system()->deleteFolders([(int) $top->id]);
		}
	}

	/**
	 * The system may delete without permission, but the file goes to the trash in the name of the user, and the lock of
	 * another user still holds
	 */
	public function testTheSystemDeletesInTheNameOfTheUser(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'x', 'system.txt');
		$locked = FilesService::get()->add($folderId, 'x', 'locked.txt');
		FilesService::get()->lock($locked->id, 'editor-1');

		self::actAs(self::$reader->id);
		FilesService::system()->delete($file->id);
		$this->trashedFileIds[] = $file->id;
		$this->assertSame((string) self::$reader->id, (string) FileNode::findById((string) $file->id)->findTrashRecord()['deletedBy']);

		try {
			FilesService::system()->delete($locked->id);
			$this->fail('Deleted a file that another user locked');
		} catch (FileLocked) {
		}
		try {
			FileNode::findById((string) $locked->id)->moveToTrashInternal();
			$this->fail('Moved a file that another user locked to the trash');
		} catch (Forbidden) {
		}
		FilesService::system()->delete($locked->id, 'editor-1');
		$this->trashedFileIds[] = $locked->id;
		$this->assertNotNull(FileNode::findById((string) $locked->id)->findTrashRecord());
	}

	/**
	 * Deleting a folder deletes what's in it, also what's locked
	 */
	public function testDeleteFoldersDeletesTheSubtree(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$sub = FilesService::get()->ensureFolder(FilesService::get()->folderPath($folderId) . '/a/b');
		$file = FilesService::get()->add($sub->id, 'x', 'deep.txt');
		FilesService::get()->lock($file->id, 'editor-1');

		self::actAs(self::$reader->id);
		FilesService::system()->deleteFolders([$folderId]);

		foreach ([$folderId, $sub->id, $sub->parentId, $file->id] as $id) {
			$this->assertNull(FileNode::findById((string) $id), 'node ' . $id . ' is gone');
		}
	}

	/**
	 * Listing files takes the same queries for one file as for many: the lock and version are columns of the node
	 */
	public function testListingFilesDoesNotQueryPerFile(): void
	{
		$queries = [];
		foreach ([1, 10] as $count) {
			$folderId = $this->folder();
			self::actAs(self::$owner->id);
			for ($i = 0; $i < $count; $i++) {
				$file = FilesService::get()->add($folderId, 'x' . $i, 'list' . $i . '.txt');
			}
			FilesService::get()->lock($file->id, 'editor-1');
			FilesService::get()->listFiles($folderId);

			$before = self::queryCount();
			$this->assertCount($count, FilesService::get()->listFiles($folderId));
			$queries[$count] = self::queryCount() - $before;
		}
		$this->assertSame($queries[1], $queries[10]);
	}

	/**
	 * The statements of this connection so far, the count itself included
	 */
	private static function queryCount(): int
	{
		return (int) go()->getDbConnection()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_NUM)[1];
	}
}
