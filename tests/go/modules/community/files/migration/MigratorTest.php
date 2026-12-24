<?php

namespace go\modules\community\files\migration;

use go\core\auth\TemporaryState;
use go\core\db\Query;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Module;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\http\PostResponseProcessor;
use GO\Files\Model\Folder;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\LegacyFilesService;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * The migration of the old files module into files_node. The fixtures are made in the old module, the migration runs
 * once for the class, and the tests check the result. The migration covers the whole database, so files_node must be
 * empty first: nodes that other tests left are removed, as a reset of the migration does.
 */
class MigratorTest extends TestCase
{
	private static $authState;
	private static bool $ignoreAcl;

	private static int $rootId;
	private static int $ownId;
	private static int $ownAclId;
	private static int $subId;
	private static int $docId;
	private static string $docContent;
	private static int $lockedId;
	private static int $trashedId;
	private static int $longId;
	private static int $missingId;
	private static int $orphanId;
	private static int $orphanFileId;
	private static NoteBook $noteBook;
	private static int $noteFolderId;
	private static int $sameAclId;
	private static int $moduleId;
	private static int $moduleOwnId;
	private static int $moduleInnerId;
	private static int $moduleAclId;
	private static ?int $trashEveryoneLevel;
	private static ?array $noteParent = null;
	private static int $noteId;

	/** The offset that listeners of Migrator::EVENT_REFERENCES got */
	public static array $referencesEvents = [];

	public static function onReferences(int $offset): void
	{
		self::$referencesEvents[] = $offset;
	}
	private static int $noteBookFolderId;
	private static int $notHomeId;
	private static bool $documentServerInstalled = false;
	/** @var int[] The custom fields of the old module: a text and a multi select for files, a text and a select for folders */
	private static array $fieldIds = [];
	/** @var int[] Of files and of folders */
	private static array $fieldSetIds = [];
	/** A field of notes with the path of a file */
	private static \go\core\model\Field $fileField;
	/** @var int[] The notes with a path to a file, a folder and nothing */
	private static array $fileFieldNoteIds = [];
	private static int $optionId;
	private static int $folderOptionId;
	private static int $wopiServiceId;
	private static int $inviteId;
	private static int $docAuditId;
	private static int $missingAuditId;

	/** @var array<array{string, string, string, string}> Foreign keys to files_node that the fixture pointed to fs_files:
	 *  table, column, name and what happens on delete */
	private static array $nodeKeys = [];

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		FilesService::useImplementation(LegacyFilesService::class);
		try {
			self::resetMigration();
			self::createFixtures();
			// the listeners of the modules, also of one installed now
			go()->getCache()->delete('listeners-2');
			\go\core\event\Listeners::get()->clear();
			// only for this request
			Migrator::on(Migrator::EVENT_REFERENCES, self::class, 'onReferences');
			$migrator = new Migrator();
			self::assertTrue($migrator->run(), implode("\n", $migrator->log));
		} catch (Throwable $e) {
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function resetMigration(): void
	{
		Migrator::reset();
		$trashId = new \ReflectionProperty(FileNode::class, 'trashId');
		$trashId->setValue(null, null);
	}

	private static function cleanUp(): void
	{
		try {
			self::resetMigration();
			\GO::$ignoreAclPermissions = true;
			$db = go()->getDbConnection();
			$db->delete('history_log_entry', ['description' => 'migratortest'])->execute();
			$db->delete('comments_comment', ['text' => 'migratortest'])->execute();
			foreach (self::$fieldSetIds as $fieldSetId) {
				\go\core\model\FieldSet::delete(['id' => $fieldSetId]);
			}
			go()->rebuildCache();
			if (isset(self::$wopiServiceId)) {
				// its tokens and locks go with it
				$db->delete('wopi_service', ['id' => self::$wopiServiceId])->execute();
			}
			if (isset(self::$inviteId)) {
				$db->delete('documentserver_invite', ['id' => self::$inviteId])->execute();
				$db->delete('documentserver_audit', ['id' => [self::$docAuditId, self::$missingAuditId]])->execute();
			}
			if (self::$documentServerInstalled) {
				\go\modules\community\documentserver\Module::get()->uninstall();
				go()->getCache()->delete('listeners-2');
				\go\core\event\Listeners::get()->clear();
			}
			if (isset(self::$noteId)) {
				$noteTypeId = \go\modules\community\notes\model\Note::entityType()->getId();
				$db->delete('core_link', (new Query())->where(['fromEntityTypeId' => $noteTypeId, 'fromId' => self::$noteId])
					->orWhere(['toEntityTypeId' => $noteTypeId, 'toId' => self::$noteId]))->execute();
			}
			if (isset(self::$noteParent)) {
				go()->getDbConnection()->update('fs_folders', ['acl_id' => self::$noteParent['acl_id']], ['id' => self::$noteParent['id']])->execute();
			}
			if (isset(self::$noteBook)) {
				NoteBook::delete(['id' => self::$noteBook->id]);
				PostResponseProcessor::get()->runTasks();
			}
			if (isset(self::$orphanId)) {
				go()->getDbConnection()->delete('fs_files', ['folder_id' => self::$orphanId])->execute();
				go()->getDbConnection()->delete('fs_folders', ['id' => self::$orphanId])->execute();
			}
			if (isset(self::$trashedId)) {
				$entityTypeId = EntityType::findByClassName(\GO\Files\Model\File::class)->getId();
				\GO\Files\Model\TrashedItem::model()->findSingleByAttributes(['entityId' => self::$trashedId, 'entityTypeId' => $entityTypeId])
					?->deletePermanently();
			}
			if (isset(self::$rootId)) {
				Folder::model()->findByPk(self::$rootId, false, true)?->delete(true);
			}
			self::pointForeignKeysToTheNewModule();
		} finally {
			FilesService::useImplementation(null);
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
			go()->setAuthState(self::$authState);
		}
	}

	/**
	 * The tables of other modules reference files_node when they're installed with the new module. On an installation
	 * that is migrated they reference fs_files, as their update entries made them.
	 */
	private static function pointForeignKeysToTheOldModule(): void
	{
		$nodes = \go\core\db\Table::getInstance('files_node');
		$nodes->clearReferencesCache();
		foreach ($nodes->getReferences() as ['table' => $table, 'column' => $column]) {
			if (!str_starts_with($table, 'files_')) {
				$key = Migrator::foreignKey($table, $column);
				self::$nodeKeys[] = [$table, $column, $key['name'], $key['onDelete']];
			}
		}
		foreach (self::$nodeKeys as $key) {
			self::pointForeignKey($key, 'fs_files');
		}
	}

	/**
	 * Point the foreign keys back to files_node, for the other tests, after the reset pointed them to fs_files
	 */
	private static function pointForeignKeysToTheNewModule(): void
	{
		foreach (self::$nodeKeys as $key) {
			if (self::referencedTable($key[0], $key[1]) === 'fs_files') {
				self::pointForeignKey($key, 'files_node');
			}
		}
		self::$nodeKeys = [];
	}

	private static function pointForeignKey(array $key, string $table): void
	{
		[$from, $column, $name, $onDelete] = $key;
		$db = go()->getDbConnection();
		$db->exec("ALTER TABLE `$from` DROP FOREIGN KEY `$name`");
		$db->exec("ALTER TABLE `$from` ADD CONSTRAINT `$name` FOREIGN KEY (`$column`) REFERENCES `$table` (id) ON DELETE $onDelete");
	}

	private static function createFixtures(): void
	{
		$files = FilesService::system();
		\GO::$ignoreAclPermissions = true;
		// not in the root of the file storage, which the test storage refuses to delete from
		$home = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN));
		$root = $home->addFolder(uniqid('migratortest'));
		self::$rootId = (int) $root->id;

		// a folder with an ACL of its own, and a folder in it that inherits it
		$own = $root->addFolder('own');
		$acl = $own->setNewAcl(User::ID_SUPER_ADMIN);
		$own->save(true);
		self::$ownId = (int) $own->id;
		self::$ownAclId = (int) $acl->id;
		$coreAcl = Acl::findById(self::$ownAclId);
		$coreAcl->addGroup(Group::ID_INTERNAL, Acl::LEVEL_WRITE);
		self::assertTrue($coreAcl->save());
		self::$subId = (int) $own->addFolder('sub')->id;
		// a folder that names the ACL of its parent, which is inheriting
		$same = $own->addFolder('same');
		$same->acl_id = self::$ownAclId;
		$same->save(true);
		self::$sameAclId = (int) $same->id;

		// folders with the ACL of a module: in one with an ACL of its own, one with the module's ACL again
		self::$moduleAclId = (int) Module::findByName(null, 'files', null)->getShadowAclId();
		$module = $root->addFolder('module');
		$module->acl_id = self::$moduleAclId;
		$module->save(true);
		self::$moduleId = (int) $module->id;
		$moduleOwn = $module->addFolder('own');
		$moduleOwn->setNewAcl(User::ID_SUPER_ADMIN);
		$moduleOwn->save(true);
		self::$moduleOwnId = (int) $moduleOwn->id;
		$moduleInner = $moduleOwn->addFolder('inner');
		$moduleInner->acl_id = self::$moduleAclId;
		$moduleInner->save(true);
		self::$moduleInnerId = (int) $moduleInner->id;

		// a file with versions, and a locked file
		self::$docContent = uniqid('third ', true);
		$doc = $files->add(self::$subId, 'first', 'doc.txt');
		// the old module names a version by the modification time of the file, in seconds
		sleep(1);
		$files->replace($doc->id, 'second');
		$files->replace($doc->id, self::$docContent);
		// files from before the old module counted versions start at 1
		go()->getDbConnection()->update('fs_files', ['version' => 1], ['id' => $doc->id])->execute();
		self::$docId = $doc->id;
		self::$lockedId = $files->add(self::$subId, 'locked', 'locked.txt')->id;
		$files->lock(self::$lockedId, 'editor-lock', null, User::ID_SUPER_ADMIN);

		// a file in the trash
		self::$trashedId = $files->add(self::$rootId, 'trashed', 'trashed.txt')->id;
		$files->delete(self::$trashedId);
		$trashAclId = (new Query())->selectSingleValue('acl_id')->from('fs_folders')
			->where(['parent_id' => 0, 'name' => 'trash'])->single();
		self::$trashEveryoneLevel = Acl::findById($trashAclId)->findGroup(Group::ID_EVERYONE)->level ?? null;

		// a name longer than the new module takes; a folder on disk can't have it, but a row can
		go()->getDbConnection()->insert('fs_folders', ['parent_id' => self::$rootId, 'name' => str_repeat('a', 258),
			'ctime' => time(), 'mtime' => time()])->execute();
		self::$longId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		// a file that is missing on disk
		self::$missingId = $files->add(self::$rootId, 'missing', 'missing.txt')->id;
		unlink(go()->getDataFolder()->getPath() . '/' . $files->path(self::$missingId));

		// the folder of an entity, and a subscription to changes
		self::$noteBook = new NoteBook();
		self::$noteBook->name = uniqid('migratortest');
		self::assertTrue(self::$noteBook->save());
		self::$noteBookFolderId = $files->entityFolder(self::$noteBook)->id;
		// a folder named like the one with the home folders, not at the top level
		self::$notHomeId = (int) Folder::model()->findByPk(self::$noteBookFolderId)->addFolder('users')->addFolder('admin')->id;
		$note = new \go\modules\community\notes\model\Note();
		$note->setValues(['noteBookId' => self::$noteBook->id, 'name' => 'note', 'content' => 'note']);
		self::assertTrue($note->save(), $note->getValidationErrorsAsString());
		self::$noteFolderId = $files->entityFolder($note)->id;
		self::$noteId = (int) $note->id;
		// the folder the note folder is in gets the same ACL, as the folder of an address book has for its contacts
		self::$noteParent = (new Query())->select('p.id, p.acl_id')->from('fs_folders', 'f')
			->join('fs_folders', 'p', 'p.id = f.parent_id')->where('f.id', '=', self::$noteFolderId)
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		go()->getDbConnection()->update('fs_folders', ['acl_id' => self::$noteBook->findAclId()], ['id' => self::$noteParent['id']])->execute();
		// references to files and folders: links, history and a comment
		$noteTypeId = \go\modules\community\notes\model\Note::entityType()->getId();
		$fileTypeId = EntityType::findByClassName(\GO\Files\Model\File::class)->getId();
		$folderTypeId = EntityType::findByClassName(Folder::class)->getId();
		$db = go()->getDbConnection();
		foreach ([[$fileTypeId, self::$docId], [$folderTypeId, self::$ownId], [$fileTypeId, self::$missingId]] as [$typeId, $id]) {
			$db->insert('core_link', ['fromEntityTypeId' => $noteTypeId, 'fromId' => self::$noteId, 'toEntityTypeId' => $typeId,
				'toId' => $id, 'createdAt' => gmdate('Y-m-d H:i:s')])->execute();
			$db->insert('core_link', ['fromEntityTypeId' => $typeId, 'fromId' => $id, 'toEntityTypeId' => $noteTypeId,
				'toId' => self::$noteId, 'createdAt' => gmdate('Y-m-d H:i:s')])->execute();
		}
		$db->insert('history_log_entry', ['action' => 1, 'description' => 'migratortest', 'createdAt' => gmdate('Y-m-d H:i:s'),
			'entityTypeId' => $fileTypeId, 'entityId' => (string) self::$docId])->execute();
		// an item that isn't a folder, like "All files" of the MCP files tools in mcp_key_entity
		$db->insert('history_log_entry', ['action' => 1, 'description' => 'migratortest', 'createdAt' => gmdate('Y-m-d H:i:s'),
			'entityTypeId' => $folderTypeId, 'entityId' => 'all'])->execute();
		$db->insert('comments_comment', ['createdAt' => gmdate('Y-m-d H:i:s'), 'date' => gmdate('Y-m-d H:i:s'),
			'entityTypeId' => $folderTypeId, 'entityId' => self::$ownId, 'text' => 'migratortest'])->execute();
		if (!$db->selectSingleValue('id')->from('core_search')->where(['entityTypeId' => $fileTypeId, 'entityId' => self::$docId])->single()) {
			throw new \LogicException("The old module didn't index the file; the test needs a search entry");
		}

		// the IDs of files in the tables of the document server and WOPI
		if (!go()->getModule('community', 'documentserver')) {
			self::assertNotFalse(\go\modules\community\documentserver\Module::get()->install(), 'Could not install the documentserver module');
			self::$documentServerInstalled = true;
		}
		self::pointForeignKeysToTheOldModule();
		$now = gmdate('Y-m-d H:i:s');
		$db->insert('documentserver_invite', ['fileId' => self::$docId, 'email' => 'guest@example.com', 'permission' => 'view',
			'tokenHash' => hash('sha256', uniqid()), 'createdBy' => User::ID_SUPER_ADMIN, 'createdAt' => $now, 'modifiedAt' => $now])->execute();
		self::$inviteId = (int) $db->getPDO()->lastInsertId();
		$db->insert('documentserver_audit', ['createdAt' => $now, 'action' => 'migratortest', 'fileId' => self::$docId])->execute();
		self::$docAuditId = (int) $db->getPDO()->lastInsertId();
		$db->insert('documentserver_audit', ['createdAt' => $now, 'action' => 'migratortest', 'fileId' => self::$missingId])->execute();
		self::$missingAuditId = (int) $db->getPDO()->lastInsertId();
		$db->insert('wopi_service', ['name' => 'migratortest', 'url' => 'https://wopi.example.com', 'aclId' => self::$moduleAclId,
			'type' => uniqid('migratortest')])->execute();
		self::$wopiServiceId = (int) $db->getPDO()->lastInsertId();
		foreach ([self::$docId, self::$missingId] as $fileId) {
			$db->insert('wopi_token', ['serviceId' => self::$wopiServiceId, 'userId' => User::ID_SUPER_ADMIN, 'fileId' => $fileId,
				'token' => uniqid('migratortest'), 'expiresAt' => $now])->execute();
		}
		// a token for a blob has no file
		$db->insert('wopi_token', ['serviceId' => self::$wopiServiceId, 'userId' => User::ID_SUPER_ADMIN, 'fileId' => null,
			'blobId' => sha1('migratortest'), 'blobName' => 'blob.docx', 'token' => uniqid('migratortest'), 'expiresAt' => $now])->execute();

		go()->getDbConnection()->insert('fs_notifications', ['folder_id' => self::$ownId, 'user_id' => User::ID_SUPER_ADMIN])->execute();
		go()->getDbConnection()->insert('fs_bookmarks', ['folder_id' => self::$subId, 'user_id' => User::ID_SUPER_ADMIN])->execute();

		// a folder whose parent doesn't exist, with a file
		self::$orphanId = (int) go()->getDbConnection()->selectSingleValue('MAX(id) + 1000')->from('fs_folders')->single();
		go()->getDbConnection()->insert('fs_folders', ['id' => self::$orphanId, 'parent_id' => self::$orphanId + 1000000,
			'name' => 'orphan', 'ctime' => time(), 'mtime' => time()])->execute();
		self::$orphanFileId = (int) go()->getDbConnection()->selectSingleValue('MAX(id) + 1000')->from('fs_files')->single();
		go()->getDbConnection()->insert('fs_files', ['id' => self::$orphanFileId, 'folder_id' => self::$orphanId,
			'name' => 'orphan.txt', 'size' => 1, 'user_id' => 1, 'extension' => 'txt'])->execute();
		self::createCustomFields();
		self::createFileField();
	}

	/**
	 * Custom fields of files and of folders, which both have a field "client"
	 */
	private static function createCustomFields(): void
	{
		foreach (['File', 'Folder'] as $entity) {
			$fieldSet = new \go\core\model\FieldSet();
			$fieldSet->name = 'fields of the old module';
			$fieldSet->setEntity($entity);
			self::assertTrue($fieldSet->save(), $fieldSet->getValidationErrorsAsString());
			self::$fieldSetIds[$entity] = (int) $fieldSet->id;
		}
		foreach ([['File', 'client', 'Text'], ['File', 'number', 'Text'], ['File', 'tags', 'MultiSelect'], ['Folder', 'client', 'Text'], ['Folder', 'status', 'Select']] as [$entity, $name, $type]) {
			$field = new \go\core\model\Field();
			$field->fieldSetId = (string) self::$fieldSetIds[$entity];
			$field->name = $field->databaseName = $name;
			$field->type = $type;
			if ($type !== 'Text') {
				$field->setDataType(['options' => [['text' => 'one'], ['text' => 'two']]]);
			}
			$field->setUnique($name === 'number');
			if ($name === 'status') {
				$field->relatedFieldCondition = 'client = Acme';
			}
			self::assertTrue($field->save(), $field->getValidationErrorsAsString());
			self::$fieldIds[$entity . '.' . $name] = (int) $field->id;
		}
		$option = fn(string $field) => (int) (new Query())->selectSingleValue('id')->from('core_customfields_select_option')
			->where(['fieldId' => self::$fieldIds[$field], 'text' => 'two'])->single();
		self::$optionId = $option('File.tags');
		self::$folderOptionId = $option('Folder.status');

		$db = go()->getDbConnection();
		go()->getDatabase()->clearCache();
		foreach ([self::$docId, self::$missingId] as $id) {
			$db->replace('fs_files_custom_fields', ['id' => $id, 'client' => 'file client'])->execute();
			$db->replace('core_customfields_multiselect_' . self::$fieldIds['File.tags'], ['id' => $id, 'optionId' => self::$optionId])->execute();
		}
		$db->replace('fs_folders_custom_fields', ['id' => self::$ownId, 'client' => 'folder client', 'status' => self::$folderOptionId])->execute();
		$db->replace('fs_folders_custom_fields', ['id' => self::$noteFolderId, 'client' => 'other client'])->execute();
		// installations have unique fields that aren't nullable
		$db->exec("UPDATE fs_files_custom_fields SET number = IF(id = " . self::$docId . ", 'A1', '')");
		$db->exec("ALTER TABLE fs_files_custom_fields MODIFY number varchar(190) NOT NULL DEFAULT ''");
	}

	/**
	 * A custom field of the type "File" of notes, as the old module had it: with the path of the file
	 */
	private static function createFileField(): void
	{
		$fieldSet = new \go\core\model\FieldSet();
		$fieldSet->name = 'file field of the old module';
		$fieldSet->setEntity('Note');
		self::assertTrue($fieldSet->save(), $fieldSet->getValidationErrorsAsString());
		self::$fieldSetIds['Note'] = (int) $fieldSet->id;
		$field = new \go\core\model\Field();
		$field->fieldSetId = $fieldSet->id;
		$field->name = $field->databaseName = 'attachedfile';
		$field->type = 'File';
		self::assertTrue($field->save(), $field->getValidationErrorsAsString());
		self::$fileField = $field;

		$db = go()->getDbConnection();
		$field->getDataType()->dropConstraint();
		$db->exec("ALTER TABLE notes_note_custom_fields MODIFY attachedfile varchar(512) DEFAULT NULL");
		$root = \GO\Files\Model\Folder::model()->findByPk(self::$rootId, false, true)->path;
		$doc = \GO\Files\Model\File::model()->findByPk(self::$docId, false, true);
		foreach (['file' => $doc->path, 'folder' => $root, 'missing' => $root . '/typed by hand.txt'] as $name => $path) {
			$note = new \go\modules\community\notes\model\Note();
			$note->setValues(['noteBookId' => self::$noteBook->id, 'name' => $name, 'content' => $name]);
			self::assertTrue($note->save(), $note->getValidationErrorsAsString());
			self::$fileFieldNoteIds[$name] = (int) $note->id;
			$db->replace('notes_note_custom_fields', ['id' => $note->id, 'attachedfile' => $path])->execute();
		}
		go()->getDatabase()->clearCache();
	}

	private static function fileFieldValues(): array
	{
		$rows = go()->getDbConnection()->query("SELECT id, attachedfile FROM notes_note_custom_fields")->fetchAll(\PDO::FETCH_KEY_PAIR);
		return array_map(fn($id) => $rows[$id] ?? null, self::$fileFieldNoteIds);
	}

	private function assertFileFieldHasNodes(): void
	{
		$this->assertEquals(['file' => self::$docId + Migrator::offset(), 'folder' => self::$rootId, 'missing' => null], self::fileFieldValues());
		$this->assertSame('files_node', self::referencedTable('notes_note_custom_fields', 'attachedfile'));
	}

	public function testAFileFieldHasTheNodeOfItsPath(): void
	{
		$this->assertFileFieldHasNodes();
	}

	private static function node(int $id): ?array
	{
		return (new Query())->select('*')->from('files_node')->where('id', '=', $id)
			->fetchMode(\PDO::FETCH_ASSOC)->single() ?: null;
	}

	private static function fileNode(int $legacyId): ?array
	{
		return self::node($legacyId + Migrator::offset());
	}

	public function testFoldersKeepTheirIds(): void
	{
		$own = self::node(self::$ownId);
		$this->assertNotNull($own);
		$this->assertSame(FileNode::TYPE_DIRECTORY, $own['type']);
		$this->assertSame('own', $own['name']);
		$this->assertSame(self::$rootId, (int) $own['parentId']);
		$this->assertSame(self::$ownId, (int) self::node(self::$subId)['parentId']);
	}

	public function testAFolderWithAnAclOfItsOwnKeepsIt(): void
	{
		$own = self::node(self::$ownId);
		$this->assertSame(1, (int) $own['hasOwnAcl']);
		$this->assertSame(self::$ownAclId, (int) $own['aclId']);
		$this->assertSame(FileNode::entityType()->getId(), (int) Acl::findById(self::$ownAclId)->entityTypeId,
			'the ACL belongs to the node, otherwise it counts as the ACL of an entity');
		$this->assertSame(Acl::LEVEL_WRITE, Acl::findById(self::$ownAclId)->findGroup(Group::ID_INTERNAL)->level);

		$sub = self::node(self::$subId);
		$this->assertSame(0, (int) $sub['hasOwnAcl'], 'the folder in it inherits');
		$this->assertSame(self::$ownAclId, (int) $sub['aclId']);
	}

	public function testAFolderThatNamesTheAclOfItsParentInherits(): void
	{
		$same = self::node(self::$sameAclId);
		$this->assertSame(0, (int) $same['hasOwnAcl'], 'two folders owning one ACL would change each other');
		$this->assertSame(self::$ownAclId, (int) $same['aclId']);
	}

	public function testFoldersWithTheAclOfAModuleGetACopyEach(): void
	{
		$module = self::node(self::$moduleId);
		$moduleOwn = self::node(self::$moduleOwnId);
		$inner = self::node(self::$moduleInnerId);
		$this->assertSame(1, (int) $module['hasOwnAcl']);
		$this->assertSame(1, (int) $inner['hasOwnAcl']);
		$this->assertNotEquals(self::$moduleAclId, (int) $module['aclId']);
		$this->assertNotEquals(self::$moduleAclId, (int) $inner['aclId']);
		$this->assertNotEquals((int) $module['aclId'], (int) $inner['aclId'], 'each has its own copy');
		$this->assertSame((int) $inner['id'], (int) Acl::findById($inner['aclId'])->entityId);
		$this->assertSame(FileNode::entityType()->getId(), (int) Acl::findById($moduleOwn['aclId'])->entityTypeId);
		$this->assertNotEquals((int) $module['aclId'], (int) $moduleOwn['aclId'], 'a folder in it with its own ACL keeps it');
	}

	public function testATopLevelFolderGetsACopyOfTheAclOfTheModule(): void
	{
		$legacy = (new Query())->select('id, acl_id')->from('fs_folders')
			->where('parent_id', '=', 0)->andWhere('name', '=', 'users')->fetchMode(\PDO::FETCH_ASSOC)->single();
		$users = self::node((int) $legacy['id']);
		$this->assertSame(1, (int) $users['hasOwnAcl']);
		$this->assertNotEquals((int) $legacy['acl_id'], (int) $users['aclId']);
		$acl = Acl::findById($users['aclId']);
		$this->assertSame(FileNode::entityType()->getId(), (int) $acl->entityTypeId);
		$this->assertSame((int) $users['id'], (int) $acl->entityId);

		$groups = fn(int $aclId) => (new Query())->select('groupId, level')->from('core_acl_group')
			->where('aclId', '=', $aclId)->orderBy(['groupId' => 'ASC'])->fetchMode(\PDO::FETCH_ASSOC)->all();
		$this->assertEquals($groups((int) $legacy['acl_id']), $groups((int) $acl->id), 'nobody gains or loses access');
	}

	public function testFilesGetNewIdsAndTheirContent(): void
	{
		$doc = self::fileNode(self::$docId);
		$this->assertNotNull($doc);
		$this->assertSame(FileNode::TYPE_FILE, $doc['type']);
		$this->assertSame('doc.txt', $doc['name']);
		$this->assertSame(self::$subId, (int) $doc['parentId']);
		$this->assertSame(sha1(self::$docContent), $doc['blobId']);
		$this->assertSame(strlen(self::$docContent), (int) $doc['size']);
		$this->assertSame('text/plain', $doc['mediaType']);
		$this->assertSame(self::$ownAclId, (int) $doc['aclId'], 'a file has the ACL of its folder');
		$this->assertSame(self::$docContent, file_get_contents(Blob::buildPath($doc['blobId'])));
	}

	public function testVersionsAreKept(): void
	{
		$doc = self::fileNode(self::$docId);
		$versions = (new Query())->select('version, blobId')->from('files_version')->where('nodeId', '=', $doc['id'])
			->orderBy(['version' => 'ASC'])->fetchMode(\PDO::FETCH_ASSOC)->all();
		$this->assertSame([sha1('first'), sha1('second')], array_column($versions, 'blobId'));
		$this->assertGreaterThan(max(array_column($versions, 'version')), (int) $doc['version'], 'the content is newer than its versions');
	}

	public function testLocksAreKept(): void
	{
		$locked = self::fileNode(self::$lockedId);
		$this->assertSame('editor-lock', $locked['lockId']);
		$this->assertSame(User::ID_SUPER_ADMIN, (int) $locked['lockedBy']);
		$this->assertNotNull($locked['lockExpiresAt']);
	}

	public function testTheTrashKeepsWhereANodeCameFrom(): void
	{
		$trashed = self::fileNode(self::$trashedId);
		$trash = self::node((int) $trashed['parentId']);
		$this->assertSame(FileNode::ROLE_TRASH, $trash['role']);
		$this->assertSame((int) self::node(self::$rootId)['aclId'], (int) $trashed['aclId'], 'it keeps the ACL of where it was deleted');
		$this->assertSame(Acl::LEVEL_READ, Acl::findById($trash['aclId'])->findGroup(Group::ID_EVERYONE)->level);

		$record = (new Query())->select('*')->from('files_trash')->where('nodeId', '=', $trashed['id'])
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		$this->assertSame(self::$rootId, (int) $record['originalParentId']);
		$this->assertSame('trashed.txt', $record['originalName']);
		$path = json_decode($record['originalPath'], true);
		$this->assertSame(['id' => (string) self::$rootId, 'name' => self::node(self::$rootId)['name']], end($path));
	}

	public function testOnlyWhatIsInAHomeFolderCountsForTheQuotaOfItsOwner(): void
	{
		$this->assertSame(User::ID_SUPER_ADMIN, (int) self::node(self::$rootId)['quotaUserId']);
		$this->assertSame(User::ID_SUPER_ADMIN, (int) self::node(self::$subId)['quotaUserId'], 'also deeper in it');
		$this->assertSame(User::ID_SUPER_ADMIN, (int) self::fileNode(self::$docId)['quotaUserId']);
		$home = self::node((int) self::node(self::$rootId)['parentId']);
		$this->assertSame(User::ID_SUPER_ADMIN, (int) $home['quotaUserId'], 'the home folder itself');
		$this->assertSame(FileNode::ROLE_HOME, $home['role']);
		$this->assertNull(self::node(self::$rootId)['role']);
		// the old module counted these for the owner of the folder at the top level
		$this->assertNull(self::node((int) $home['parentId'])['quotaUserId'], 'the folder with the home folders');
		$this->assertNull(self::node(self::$noteFolderId)['quotaUserId'], 'the folder of an entity');
		$this->assertNull(self::node(self::$notHomeId)['quotaUserId'], 'only the folder users at the top level has home folders');
	}

	public function testANodeInTheTrashCountsForTheUserItWasDeletedFrom(): void
	{
		$trashed = self::fileNode(self::$trashedId);
		$this->assertSame(User::ID_SUPER_ADMIN, (int) $trashed['quotaUserId']);
		$this->assertNull(self::node((int) $trashed['parentId'])['quotaUserId'], 'the trash itself counts for nobody');
	}

	public function testUsersWhoseFilesDontFitInTheirQuotaAreReported(): void
	{
		$db = go()->getDbConnection();
		$user = $db->select('disk_quota, disk_usage')->from('core_user')->where('id', '=', User::ID_SUPER_ADMIN)
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		$doc = self::fileNode(self::$docId);
		try {
			// the file is 2 MB now
			$db->update('files_node', ['size' => 2 * 1048576], ['id' => $doc['id']])->execute();
			$db->update('core_user', ['disk_quota' => 1000000], ['id' => User::ID_SUPER_ADMIN])->execute();
			$this->assertArrayNotHasKey(User::ID_SUPER_ADMIN, array_column(Migrator::overQuota(), null, 'id'), 'it fits');
			$db->update('core_user', ['disk_quota' => 0], ['id' => User::ID_SUPER_ADMIN])->execute();
			$this->assertArrayNotHasKey(User::ID_SUPER_ADMIN, array_column(Migrator::overQuota(), null, 'id'), 'no quota');

			$db->update('core_user', ['disk_quota' => 1, 'disk_usage' => 1234], ['id' => User::ID_SUPER_ADMIN])->execute();
			$over = array_column(Migrator::overQuota(), null, 'id');
			$this->assertArrayHasKey(User::ID_SUPER_ADMIN, $over);
			$this->assertSame(1048576, $over[User::ID_SUPER_ADMIN]['quota']);
			$this->assertSame(FileNode::usage(User::ID_SUPER_ADMIN), $over[User::ID_SUPER_ADMIN]['usage'], 'files and versions, as the new module counts');
			$this->assertSame(1234, $over[User::ID_SUPER_ADMIN]['oldUsage']);
			$this->assertGreaterThanOrEqual(1, Migrator::status()['overQuota']);
		} finally {
			$db->update('files_node', ['size' => $doc['size']], ['id' => $doc['id']])->execute();
			$db->update('core_user', $user, ['id' => User::ID_SUPER_ADMIN])->execute();
		}
	}

	private static function wopiTokenFileIds(): array
	{
		return array_map('intval', (new Query())->selectSingleValue('fileId')->from('wopi_token')
			->where('serviceId', '=', self::$wopiServiceId)->andWhere('blobId', 'IS', null)->orderBy(['fileId' => 'ASC'])->all());
	}

	private static function wopiBlobTokens(): int
	{
		return (int) (new Query())->selectSingleValue('COUNT(*)')->from('wopi_token')
			->where('serviceId', '=', self::$wopiServiceId)->andWhere('blobId', 'IS NOT', null)->single();
	}

	private static function referencedTable(string $table, string $column): ?string
	{
		$db = go()->getDbConnection();
		return $db->query("SELECT REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = " . $db->getPDO()->quote($table) . " AND COLUMN_NAME = " . $db->getPDO()->quote($column) . "
			AND REFERENCED_TABLE_NAME IS NOT NULL")->fetchColumn() ?: null;
	}

	public function testTheFilesOfTheDocumentServerAndWopiAreTheNodes(): void
	{
		$offset = Migrator::offset();
		$this->assertSame([self::$docId + $offset], self::wopiTokenFileIds(), 'the token of the missing file is gone');
		$this->assertSame(1, self::wopiBlobTokens(), 'the token of a blob stays');
		$this->assertSame('files_node', self::referencedTable('wopi_token', 'fileId'));
		$this->assertSame('files_node', self::referencedTable('wopi_lock', 'fileId'));

		$db = go()->getDbConnection();
		$this->assertSame(self::$docId + $offset, (int) $db->selectSingleValue('fileId')->from('documentserver_invite')
			->where('id', '=', self::$inviteId)->single());
		$this->assertSame('files_node', self::referencedTable('documentserver_invite', 'fileId'));
		$this->assertSame(self::$docId + $offset, (int) $db->selectSingleValue('fileId')->from('documentserver_audit')
			->where('id', '=', self::$docAuditId)->single());
		$this->assertNull($db->selectSingleValue('fileId')->from('documentserver_audit')->where('id', '=', self::$missingAuditId)->single(),
			'the audit keeps the entry of the missing file, without the file');
		$this->assertNull(self::referencedTable('documentserver_audit', 'fileId'), 'a column without a foreign key gets none');
	}

	public function testANameThatIsTooLongIsShortened(): void
	{
		$this->assertSame(str_repeat('a', 230) . ' (' . self::$longId . ')', self::node(self::$longId)['name']);
		$this->assertGreaterThanOrEqual(1, Migrator::status()['renamed']);
	}

	public function testAMissingFileIsReported(): void
	{
		$this->assertNull(self::fileNode(self::$missingId));
		$missing = array_column(Migrator::missingFiles(1000), null, 'id');
		$this->assertArrayHasKey(self::$missingId, $missing);
		$this->assertStringEndsWith(self::node(self::$rootId)['name'] . '/missing.txt', $missing[self::$missingId]['path']);
	}

	public function testAFolderWithoutParentIsNotMigrated(): void
	{
		$this->assertNull(self::node(self::$orphanId));
		$missing = array_column(Migrator::missingFiles(1000), null, 'id');
		$this->assertNull($missing[self::$orphanFileId]['path']);
	}

	public function testTheFolderOfAnEntityKnowsItsEntity(): void
	{
		$folder = self::node(self::$noteBookFolderId);
		$this->assertSame(NoteBook::entityType()->getId(), (int) $folder['entityTypeId']);
		$this->assertSame((int) self::$noteBook->id, (int) $folder['entityId']);
		$this->assertSame(1, (int) $folder['hasOwnAcl']);
		$this->assertSame(self::$noteBook->findAclId(), (int) $folder['aclId']);
		$this->assertSame(NoteBook::entityType()->getId(), (int) Acl::findById($folder['aclId'])->entityTypeId,
			'the ACL still belongs to the entity');
	}

	public function testTheFolderOfAnEntityHasTheAclOfTheEntityAlsoWhenItsParentHasIt(): void
	{
		$folder = self::node(self::$noteFolderId);
		$this->assertSame(\go\modules\community\notes\model\Note::entityType()->getId(), (int) $folder['entityTypeId']);
		$this->assertSame(self::$noteBook->findAclId(), (int) $folder['aclId']);
		$this->assertSame(1, (int) $folder['hasOwnAcl'], 'it follows the entity, not its parent');
	}

	private static function links(): array
	{
		$noteTypeId = \go\modules\community\notes\model\Note::entityType()->getId();
		return (new Query())->select('toEntityTypeId, toId')->from('core_link')
			->where(['fromEntityTypeId' => $noteTypeId, 'fromId' => self::$noteId])
			->orderBy(['toId' => 'ASC'])->fetchMode(\PDO::FETCH_NUM)->all();
	}

	public function testLinksPointToTheNodes(): void
	{
		$nodeTypeId = FileNode::entityType()->getId();
		$docNodeId = self::$docId + Migrator::offset();
		$this->assertEqualsCanonicalizing([[$nodeTypeId, self::$ownId], [$nodeTypeId, $docNodeId]], self::links(),
			'the link to the missing file is gone');
		$noteTypeId = \go\modules\community\notes\model\Note::entityType()->getId();
		$from = (new Query())->selectSingleValue('fromId')->from('core_link')
			->where(['fromEntityTypeId' => $nodeTypeId, 'toEntityTypeId' => $noteTypeId, 'toId' => self::$noteId])
			->orderBy(['fromId' => 'ASC'])->all();
		$this->assertEqualsCanonicalizing([self::$ownId, $docNodeId], array_map('intval', $from));
	}

	public function testHistoryCommentsAndSearchPointToTheNodes(): void
	{
		$nodeTypeId = FileNode::entityType()->getId();
		$docNodeId = self::$docId + Migrator::offset();
		$this->assertSame([$nodeTypeId, (string) $docNodeId], array_values(array_map(fn($v) => is_numeric($v) && !is_string($v) ? (int) $v : $v,
			(new Query())->select('entityTypeId, entityId')->from('history_log_entry')->where('description', '=', 'migratortest')
				->andWhere('entityId', '!=', 'all')->fetchMode(\PDO::FETCH_ASSOC)->single())));
		$this->assertEquals(['entityTypeId' => $nodeTypeId, 'entityId' => self::$ownId], (new Query())->select('entityTypeId, entityId')
			->from('comments_comment')->where('text', '=', 'migratortest')->fetchMode(\PDO::FETCH_ASSOC)->single());

		$search = (new Query())->select('rebuild')->from('core_search')
			->where(['entityTypeId' => $nodeTypeId, 'entityId' => $docNodeId])->fetchMode(\PDO::FETCH_ASSOC)->single();
		$this->assertNotFalse($search);
		$this->assertSame(1, (int) $search['rebuild'], 'the words are made again by the search rebuild');
		$fileTypeId = EntityType::findByClassName(\GO\Files\Model\File::class)->getId();
		$this->assertEmpty((new Query())->selectSingleValue('id')->from('core_search')
			->where(['entityTypeId' => $fileTypeId, 'entityId' => self::$missingId])->single(), 'a missing file isn\'t found');
	}

	public function testAnItemThatIsNotAFolderBelongsToTheNewModule(): void
	{
		$this->assertSame(FileNode::entityType()->getId(), self::allItemTypeId());
	}

	/**
	 * The entity type of the history entry of the item "all"
	 */
	private static function allItemTypeId(): int
	{
		return (int) (new Query())->selectSingleValue('entityTypeId')->from('history_log_entry')
			->where(['description' => 'migratortest', 'entityId' => 'all'])->single();
	}

	public function testModulesAreToldToRewriteTheirReferences(): void
	{
		$this->assertContains(Migrator::offset(), self::$referencesEvents);
	}

	public function testTheTreeHasEveryAncestor(): void
	{
		$doc = self::fileNode(self::$docId);
		$ancestors = (new Query())->selectSingleValue('ancestorId')->from('files_node_tree')
			->where('nodeId', '=', $doc['id'])->orderBy(['depth' => 'ASC'])->all();
		$this->assertSame([(int) $doc['id'], self::$subId, self::$ownId, self::$rootId], array_map('intval', array_slice($ancestors, 0, 4)));
		$this->assertNull(self::node((int) end($ancestors))['parentId'], 'up to the top level');
	}

	public function testSubscriptionsAreKept(): void
	{
		$this->assertSame(1, (int) (new Query())->selectSingleValue('notify')->from('files_node_user')
			->where(['nodeId' => self::$ownId, 'userId' => User::ID_SUPER_ADMIN])->single());
	}

	private static function fieldSet(string $entity): array
	{
		return (new Query())->select('entityId, filter')->from('core_customfields_field_set')
			->where('id', '=', self::$fieldSetIds[$entity])->fetchMode(\PDO::FETCH_ASSOC)->single();
	}

	private function assertCustomFieldsAreMigrated(): void
	{
		$file = FileNode::findById((string) (self::$docId + Migrator::offset()));
		$this->assertSame('file client', $file->getCustomFields()->client);
		$this->assertSame('A1', $file->getCustomFields()->number);
		$this->assertSame('other client', FileNode::findById((string) self::$noteFolderId)->getCustomFields()->client_1);
		$this->assertEquals([self::$optionId], $file->getCustomFields()->tags);
		$folder = FileNode::findById((string) self::$ownId);
		$this->assertSame('folder client', $folder->getCustomFields()->client_1, 'files have a field with the name "client" too');
		$this->assertEquals(self::$folderOptionId, $folder->getCustomFields()->status);
		$this->assertEmpty($folder->getCustomFields()->client);
	}

	public function testCustomFieldsOfFilesAndFoldersAreOfTheNodes(): void
	{
		$this->assertCustomFieldsAreMigrated();
		foreach (['File' => FileNode::TYPE_FILE, 'Folder' => FileNode::TYPE_DIRECTORY] as $entity => $type) {
			$fieldSet = self::fieldSet($entity);
			$this->assertSame(FileNode::entityType()->getId(), (int) $fieldSet['entityId']);
			$this->assertSame(['@type' => $type], json_decode($fieldSet['filter'], true));
		}
		$this->assertSame('client_1 = Acme', \go\core\model\Field::findById(self::$fieldIds['Folder.status'])->relatedFieldCondition);
	}

	public function testAMigratedCustomFieldCanBeSavedAndDeleted(): void
	{
		$file = FileNode::findById((string) (self::$docId + Migrator::offset()));
		$options = (new Query())->selectSingleValue('id')->from('core_customfields_select_option')
			->where(['fieldId' => self::$fieldIds['File.tags']])->all();
		$file->setCustomFields(['tags' => $options]);
		$this->assertTrue($file->save(), $file->getValidationErrorsAsString());
		$this->assertCount(2, FileNode::findById($file->id)->getCustomFields()->tags);
		$file->setCustomFields(['tags' => [self::$optionId]]);
		$this->assertTrue($file->save(), $file->getValidationErrorsAsString());

		// the option of a select field that is deleted is emptied by the foreign key
		$this->assertSame('core_customfields_select_option', self::referencedTable('files_node_custom_fields', 'status'));
	}

	public function testBookmarksBecomeFavorites(): void
	{
		$this->assertSame(1, (int) (new Query())->selectSingleValue('isFavorite')->from('files_node_user')
			->where(['nodeId' => self::$subId, 'userId' => User::ID_SUPER_ADMIN])->single());
		$this->assertSame(0, (int) (new Query())->selectSingleValue('isFavorite')->from('files_node_user')
			->where(['nodeId' => self::$ownId, 'userId' => User::ID_SUPER_ADMIN])->single(), 'Not the subscription');
	}

	public function testTheTemporaryFolderIsNotMigrated(): void
	{
		$tmp = (new Query())->selectSingleValue('id')->from('fs_folders')
			->where('parent_id', '=', 0)->andWhere('name', '=', 'tmp')->single();
		if (!$tmp) {
			$this->markTestSkipped('There is no tmp folder');
		}
		$this->assertNull(self::node((int) $tmp));
	}

	public function testTheMigrationRefusesToStartWhenThereAreNodes(): void
	{
		$state = go()->getDbConnection()->select('*')->from('files_migration')->fetchMode(\PDO::FETCH_ASSOC)->all();
		go()->getDbConnection()->exec("DELETE FROM files_migration");
		try {
			(new Migrator())->run();
			$this->fail('The migration started');
		} catch (\LogicException $e) {
			$this->assertStringContainsString('must be empty', $e->getMessage());
		} finally {
			foreach ($state as $row) {
				go()->getDbConnection()->insert('files_migration', $row)->execute();
			}
		}
	}

	public function testResetUndoesTheMigrationAndItRunsAgain(): void
	{
		$nodeTypeId = FileNode::entityType()->getId();
		$folderTypeId = EntityType::findByClassName(Folder::class)->getId();
		$trashAclId = (int) self::node((int) self::fileNode(self::$trashedId)['parentId'])['aclId'];
		$copyId = (int) self::node(self::$moduleId)['aclId'];

		self::resetMigration();
		$this->assertFalse(Migrator::isStarted());
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('files_node')->single());
		$this->assertSame($folderTypeId, (int) Acl::findById(self::$ownAclId)->entityTypeId, 'the ACL belongs to the old folder again');
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('core_acl')
			->where(['entityTypeId' => $nodeTypeId, 'usedIn' => 'files_node.aclId'])->single());
		$this->assertNull(Acl::findById($copyId), 'the copies of ACLs are deleted');
		$fileTypeId = EntityType::findByClassName(\GO\Files\Model\File::class)->getId();
		$this->assertEqualsCanonicalizing([[$folderTypeId, self::$ownId], [$fileTypeId, self::$docId]], self::links(),
			'links point to the old module again');
		$this->assertSame($folderTypeId, self::allItemTypeId(), 'the item "all" belongs to the old module again');
		$everyone = Acl::findById($trashAclId)->findGroup(Group::ID_EVERYONE);
		$this->assertSame(self::$trashEveryoneLevel, $everyone->level ?? null, 'the old trash is shared as it was');
		$this->assertSame([self::$docId], self::wopiTokenFileIds(), 'the tokens are of the old files again');
		$this->assertSame(1, self::wopiBlobTokens(), 'the token of a blob stays');
		$this->assertSame('fs_files', self::referencedTable('wopi_token', 'fileId'));
		$this->assertSame('fs_files', self::referencedTable('documentserver_invite', 'fileId'));
		$this->assertSame(self::$docId, (int) go()->getDbConnection()->selectSingleValue('fileId')->from('documentserver_invite')
			->where('id', '=', self::$inviteId)->single());

		foreach (['File' => \GO\Files\Model\File::class, 'Folder' => Folder::class] as $entity => $class) {
			$this->assertSame(['entityId' => EntityType::findByClassName($class)->getId(), 'filter' => null], self::fieldSet($entity));
		}
		$this->assertSame('client', \go\core\model\Field::findById(self::$fieldIds['Folder.client'])->databaseName);
		$this->assertSame(self::$docId, (int) go()->getDbConnection()->selectSingleValue('id')
			->from('core_customfields_multiselect_' . self::$fieldIds['File.tags'])->single(), 'the options are of the old file again');
		$this->assertSame(['id'], go()->getDbConnection()->query('SHOW COLUMNS FROM files_node_custom_fields')->fetchAll(\PDO::FETCH_COLUMN));

		$paths = self::fileFieldValues();
		$this->assertSame(\GO\Files\Model\File::model()->findByPk(self::$docId, false, true)->path, $paths['file'], 'the path again');
		$this->assertStringEndsWith('typed by hand.txt', $paths['missing']);

		// a run that stops goes on where it was
		$migrator = new Migrator();
		$this->assertFalse($migrator->run(0));
		$this->assertTrue($migrator->run());
		$this->assertTrue(Migrator::isDone());
		$this->assertCustomFieldsAreMigrated();
		$this->assertFileFieldHasNodes();
		$this->assertNotNull(self::fileNode(self::$docId));
		$this->assertSame($nodeTypeId, (int) Acl::findById(self::$ownAclId)->entityTypeId);
		$this->assertSame(1, (int) (new Query())->selectSingleValue('COUNT(*)')->from('files_trash')
			->where('nodeId', '=', self::$trashedId + Migrator::offset())->single(), 'nothing is migrated twice');
		$this->assertSame([self::$docId + Migrator::offset()], self::wopiTokenFileIds());
		$this->assertSame('files_node', self::referencedTable('wopi_token', 'fileId'));
	}
}
