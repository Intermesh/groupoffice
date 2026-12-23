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
	 * A new user gets a home folder that only the user may use, that counts for the user's quota and that users can't
	 * rename, move or destroy
	 */
	public function testANewUserGetsAPrivateHomeFolder(): void
	{
		$home = self::homeNode(self::$owner->id);
		$this->assertNotNull($home, 'made when the user was created');
		$this->assertSame(FileNode::ROLE_HOME, $home->getRole());
		$this->assertTrue($home->isProtected());
		$this->assertSame((int) self::$owner->id, $home->getQuotaUserId());
		$this->assertTrue($home->getHasOwnAcl());
		$this->assertSame((string) self::$owner->id, (string) $home->createdBy, 'the user creates it, not the administrator who created the user');

		self::actAs(self::$owner->id);
		$this->assertSame(Acl::LEVEL_MANAGE, FilesService::get()->folderPermissionLevel((int) $home->id));
		self::actAs(self::$reader->id);
		$this->assertSame(0, FilesService::get()->folderPermissionLevel((int) $home->id), 'other users have no access');

		self::actAs(User::ID_SUPER_ADMIN);
		FilesService::system()->homeFolder(self::$owner->id);
		$this->assertSame($home->findAclId(), FileNode::findById($home->id)->findAclId(), 'a home folder keeps its own ACL, like a migrated one');
	}

	private static function homeNode(int $userId): ?FileNode
	{
		$homeDir = User::findById($userId, ['homeDir'])->homeDir;
		self::actAs(User::ID_SUPER_ADMIN);
		$node = null;
		foreach (explode('/', $homeDir) as $name) {
			$node = FileNode::find()->where('node.name', '=', $name)
				->andWhere('node.parentId', $node === null ? 'IS' : '=', $node?->id)->single();
			if (!$node) {
				return null;
			}
		}
		return $node;
	}

	/**
	 * A folder at the home directory that isn't a home folder yet, like one that a module made, becomes the private home
	 * folder
	 */
	public function testAFolderAtTheHomeDirectoryBecomesTheHomeFolder(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		FileNode::delete(['id' => self::homeNode(self::$reader->id)->id]);
		$homeDir = User::findById(self::$reader->id, ['homeDir'])->homeDir;
		$folder = FilesService::system()->ensureFolder($homeDir);
		$this->assertFalse(FileNode::findById((string) $folder->id)->getHasOwnAcl());

		$this->assertSame($folder->id, FilesService::system()->homeFolder(self::$reader->id)->id);
		$home = FileNode::findById((string) $folder->id);
		$this->assertSame(FileNode::ROLE_HOME, $home->getRole());
		$this->assertTrue($home->getHasOwnAcl());
		$this->assertSame((int) self::$reader->id, $home->getQuotaUserId());
		self::actAs(self::$reader->id);
		$this->assertSame(Acl::LEVEL_MANAGE, FilesService::get()->folderPermissionLevel($folder->id));
		self::actAs(self::$stranger->id);
		$this->assertSame(0, FilesService::get()->folderPermissionLevel($folder->id));
	}

	public function testTheHomeFolderMovesWithTheHomeDirectory(): void
	{
		$id = self::homeNode(self::$stranger->id)->id;
		self::actAs(User::ID_SUPER_ADMIN);
		$user = User::findById(self::$stranger->id);
		$user->homeDir = 'users/' . uniqid('moved');
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());

		$this->assertSame($id, self::homeNode(self::$stranger->id)?->id);
		$this->assertSame(FileNode::ROLE_HOME, FileNode::findById($id)->getRole());
	}

	/**
	 * The home folder goes with the user, also with what's in it and what the user locked, also when a user who may
	 * manage users but isn't an administrator deletes the user
	 */
	public function testDeletingAUserDeletesTheHomeFolder(): void
	{
		$user = self::newUser();
		try {
			$home = self::homeNode($user->id);
			self::actAs(User::ID_SUPER_ADMIN);
			$fileId = FilesService::system()->add((int) $home->id, 'content', 'file.txt')->id;
			self::actAs($user->id);
			FilesService::get()->lock($fileId, 'editor-1');
			self::actAs(self::$reader->id);
			User::delete(['id' => $user->id]);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			if (User::findById($user->id, ['id'])) {
				User::delete(['id' => $user->id]);
			}
		}
		$this->assertNull(FileNode::findById($home->id));
		$this->assertNull(FileNode::findById((string) $fileId));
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
	 * What the system does for a user, like moving the folder of an entity to its path, stays in the name of the user, and
	 * the folders it makes above it are the administrator's
	 */
	public function testTheSystemWorksInTheNameOfTheUser(): void
	{
		$noteBook = $this->noteBook(Acl::LEVEL_WRITE);
		self::actAs(self::$owner->id);
		$folder = FileNode::findById((string) FilesService::system()->entityFolder($noteBook)->id);
		$this->assertSame((string) self::$owner->id, (string) $folder->createdBy);
		$this->assertSame((string) User::ID_SUPER_ADMIN, (string) FileNode::findById($folder->parentId)->createdBy);

		// the folder isn't at the path of the entity, so the system puts it back
		$name = $folder->name;
		self::actAs(User::ID_SUPER_ADMIN);
		$folder->name = uniqid('elsewhere');
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		self::actAs(self::$reader->id);
		FilesService::system()->checkEntityFolder(NoteBook::findById($noteBook->id), true);
		$folder = FileNode::findById($folder->id);
		$this->assertSame($name, $folder->name);
		$this->assertSame((string) self::$reader->id, (string) $folder->modifiedBy);
	}

	/**
	 * A folder that was made at the path of an entity that has a folder elsewhere, like after a restore, joins the folder
	 * of the entity
	 */
	public function testAFolderLeftAtThePathJoinsTheFolderOfTheEntity(): void
	{
		$noteBook = $this->noteBook();
		$folderId = (string) FilesService::system()->entityFolder($noteBook)->id;
		$folder = FileNode::findById($folderId);
		$path = FilesService::system()->folderPath((int) $folderId);
		$folder->name = uniqid('elsewhere');
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		$left = FilesService::system()->ensureFolder($path);
		$file = FilesService::system()->add($left->id, 'x', 'left.txt');

		self::actAs(self::$reader->id);
		FilesService::system()->checkEntityFolder(NoteBook::findById($noteBook->id), true);
		$this->assertSame($path, FilesService::system()->folderPath((int) $folderId));
		$this->assertSame($folderId, FileNode::findById((string) $file->id)->parentId);
		$this->assertNull(FileNode::findById((string) $left->id));
	}

	/**
	 * Only the system deletes what other users locked
	 */
	public function testOnlyTheSystemDeletesWhatOthersLocked(): void
	{
		$folderId = $this->folder();
		self::actAs(self::$owner->id);
		$file = FilesService::get()->add($folderId, 'x', 'locked.txt');
		FilesService::get()->lock($file->id, 'editor-1');

		self::actAs(self::$reader->id);
		try {
			FileNode::deleteInternal(['id' => 'no-such-node']);
			FileNode::delete(['id' => (string) $folderId]);
			$this->fail('Deleted a folder with a file that another user locked');
		} catch (FileLocked) {
		}
		$this->assertNotNull(FileNode::findById((string) $file->id));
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

	/**
	 * A folder in the folder of an item belongs to that item, for who may read the item
	 */
	public function testFolderEntity(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$service = FileNodeFilesService::get();
		$book = new NoteBook();
		$book->name = 'Folder entity ' . uniqid();
		$book->setAcl([self::$owner->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
		$this->assertTrue($book->save());
		try {
			$folder = $service->entityFolder($book);
			$subfolder = new FileNode();
			$subfolder->setValues(['type' => FileNode::TYPE_DIRECTORY, 'parentId' => (string) $folder->id, 'name' => 'Sub']);
			$this->assertTrue($subfolder->save(), $subfolder->getValidationErrorsAsString());

			self::actAs(self::$owner->id);
			foreach ([$folder->id, (int) $subfolder->id] as $id) {
				$entity = $service->folderEntity($id);
				$this->assertInstanceOf(NoteBook::class, $entity);
				$this->assertSame($book->id, $entity->id);
			}
			$this->assertNull($service->folderEntity((int) self::homeNode(self::$owner->id)->id));

			self::actAs(self::$reader->id);
			$this->expectException(Forbidden::class);
			$service->folderEntity((int) $subfolder->id);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			NoteBook::delete(['id' => $book->id]);
		}
	}
}
