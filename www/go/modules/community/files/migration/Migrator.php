<?php

namespace go\modules\community\files\migration;

use Exception;
use go\core\db\Query;
use go\core\event\EventEmitterTrait;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Module;
use go\core\orm\EntityType;
use GO\Base\Db\ActiveRecord;
use GO\Files\Fs\Prehasher;
use go\modules\community\files\model\FileNode;

/**
 * Moves the folders and files of the old files module into files_node
 *
 * The old tables and the files on disk aren't changed, so a failed upgrade can go back to them: empty files_node and
 * its tables and start again. The work is done in SQL, in batches, without saving entities: that would log changes,
 * index search words and check quota for every node. A run that stops, because the time is up or it failed, goes on
 * where it was when it runs again.
 *
 * - Folders keep their IDs, so the folder IDs that other modules store stay valid. A file gets the ID it had plus
 *   {@see offset()}, because folders and files share one table.
 * - A node has the ACL that applied to it. A folder with an ACL of its own different from its parent's has its own
 *   ACL. An ACL of a module, like on the folders at the top level, is copied, so changing the folder doesn't change
 *   the module. The folder of an entity has the ACL of the entity.
 * - The content of a file is the blob that pre-hashing made, when the file didn't change since. Otherwise the file is
 *   hashed now. A file that is missing on disk isn't migrated: see {@see missingFiles()}.
 * - The top-level folder "tmp" isn't migrated: temporary files are blobs now.
 * - Only what's in a home folder counts for a quota, of the owner of the home folder, also in the trash. The old
 *   module counted everything else for the owner of the folder at the top level, mostly the administrator.
 */
final class Migrator
{
	use EventEmitterTrait;

	/**
	 * Fired once, when the references to files and folders in tables with an entityTypeId and entityId column are
	 * rewritten. A module with other columns that reference them rewrites those then, for example with
	 * {@see rewriteReferences()}. It may be fired again after a failed run, so listeners must be able to run twice.
	 *
	 * @param int $offset What a new file ID is more than the old one
	 */
	const EVENT_REFERENCES = 'references';

	/**
	 * Fired when the migration is undone, before the nodes are deleted. A module that moved references with
	 * {@see moveFileReferences()} moves them back with {@see restoreFileReferences()}.
	 */
	const EVENT_RESET = 'reset';

	/** Tables with an entityTypeId and entityId that aren't references to rewrite */
	const NOT_REFERENCES = ['core_acl', 'core_acl_modseq', 'core_change', 'core_change_user', 'core_change_user_modseq', 'core_principal'];

	/** Rows per query */
	const BATCH_SIZE = 5000;

	/** Folders at the top level that aren't migrated */
	const SKIPPED_TOP_LEVEL = ['tmp'];

	/** The steps, in the order they run */
	const STEPS = ['blobs', 'folders', 'entityFolders', 'files', 'versions', 'tree', 'acls', 'trash', 'quota', 'subscriptions', 'customFields', 'fileFields', 'references'];

	private ?float $until = null;

	/** What the last run did, for the CLI */
	public array $log = [];

	/**
	 * Whether the migration started: then files_node has what it migrated so far
	 */
	public static function isStarted(): bool
	{
		return self::state('offset') !== null;
	}

	/**
	 * Whether every step is done
	 */
	public static function isDone(): bool
	{
		return self::state('done') !== null;
	}

	/**
	 * What a new file ID is more than the old one: the highest folder ID when the migration started
	 */
	public static function offset(): int
	{
		$offset = self::state('offset');
		if ($offset === null) {
			throw new \LogicException("The migration didn't start");
		}
		return (int) $offset;
	}

	/**
	 * Run the steps that aren't done
	 *
	 * @param int|null $seconds Stop after this many seconds. Null to run until it's done.
	 * @return bool True when the migration is done, false when the time was up first
	 * @throws Exception
	 */
	public function run(?int $seconds = null): bool
	{
		$this->until = $seconds === null ? null : microtime(true) + $seconds;
		$this->start();

		foreach (self::STEPS as $step) {
			if (self::state('step.' . $step) !== null) {
				continue;
			}
			if (!$this->{$step}()) {
				return false;
			}
			self::setState('step.' . $step, gmdate('Y-m-d H:i:s'));
			$this->log[] = "Done: " . $step;
		}
		self::setState('done', gmdate('Y-m-d H:i:s'));
		return true;
	}

	/**
	 * Mark the migration done when there's nothing to migrate, like on a new installation, where the old module is
	 * installed after this module. An installation with folders of the old module is left to the upgrade.
	 *
	 * @return bool Whether it was marked done
	 */
	public static function skipWhenEmpty(): bool
	{
		if (self::isStarted()) {
			return false;
		}
		$db = go()->getDbConnection();
		if (go()->getDatabase()->hasTable('fs_folders') && $db->selectSingleValue('id')->from('fs_folders')->single()) {
			return false;
		}
		if (CustomFieldsMigrator::hasFieldSets() || FileFieldsMigrator::hasFields()) {
			return false;
		}
		self::setState('offset', '0');
		foreach (self::STEPS as $step) {
			self::setState('step.' . $step, gmdate('Y-m-d H:i:s'));
		}
		self::setState('done', gmdate('Y-m-d H:i:s'));
		return true;
	}

	/**
	 * Check that files_node is empty and remember the offset of the file IDs
	 *
	 * @throws Exception
	 */
	private function start(): void
	{
		if (self::isStarted()) {
			return;
		}
		$db = go()->getDbConnection();
		if ($db->selectSingleValue('id')->from('files_node')->single()) {
			throw new \LogicException("files_node already has nodes that the migration didn't make. It must be empty before the migration starts.");
		}
		$offset = (int) $db->selectSingleValue('MAX(id)')->from('fs_folders')->single();
		self::setState('offset', (string) $offset);
		$this->log[] = "Started. File IDs go up by " . $offset;
	}

	private function isTimeUp(): bool
	{
		return $this->until !== null && microtime(true) >= $this->until;
	}

	/**
	 * @internal For the classes of the migration
	 */
	public static function state(string $name): ?string
	{
		$value = go()->getDbConnection()->selectSingleValue('value')->from('files_migration')
			->where('name', '=', $name)->single();
		return $value === false || $value === null ? null : (string) $value;
	}

	/**
	 * @internal For the classes of the migration
	 */
	public static function setState(string $name, string $value): void
	{
		go()->getDbConnection()->replace('files_migration', ['name' => $name, 'value' => $value])->execute();
	}

	/**
	 * The ID of the entity type File or Folder of the old module. They're registered when they're first used, which an
	 * installation that has no links to files may never have done.
	 */
	private static function legacyTypeId(string $name): int
	{
		return EntityType::findByClassName($name === 'File' ? \GO\Files\Model\File::class : \GO\Files\Model\Folder::class)->getId();
	}

	/**
	 * Check that pre-hashed files didn't change, and hash what isn't hashed yet
	 *
	 * @throws Exception
	 */
	private function blobs(): bool
	{
		$seconds = $this->until === null ? null : max(1, (int) ceil($this->until - microtime(true)));
		$prehasher = new Prehasher();
		if (self::state('blobs.verified') === null) {
			if (!$prehasher->verify($seconds)) {
				return false;
			}
			self::setState('blobs.verified', gmdate('Y-m-d H:i:s'));
			$this->log[] = "Changed since pre-hashing: " . $prehasher->changed;
		}
		$seconds = $this->until === null ? null : max(1, (int) ceil($this->until - microtime(true)));
		$done = $prehasher->run($seconds);
		$this->log[] = "Hashed: " . $prehasher->hashed . ", missing on disk: " . $prehasher->missing;
		return $done;
	}

	/**
	 * A name that fits in files_node, which takes 255 characters where the old module took 260
	 */
	private static function nameSql(string $name, string $id, string $extension = "''"): string
	{
		return "IF(CHAR_LENGTH($name) > 255, CONCAT(LEFT($name, 230), ' (', $id, ')', IF($extension = '', '', CONCAT('.', $extension))), $name)";
	}

	/**
	 * Insert the folders, each after its parent. A folder whose parent doesn't exist isn't migrated.
	 *
	 * @throws Exception
	 */
	private function folders(): bool
	{
		$db = go()->getDbConnection();
		$folderTypeId = self::legacyTypeId('Folder');
		// a folder at the top level without a valid ACL gets a copy of the module's, like every module ACL
		$fallbackAclId = (int) Module::findByName('community', 'files')->getShadowAclId();
		$skipped = implode(',', array_map(fn($name) => $db->getPdo()->quote($name), self::SKIPPED_TOP_LEVEL));

		// the ACL of the folder itself, when it's valid
		$own = "(f.acl_id > 0 AND a.id IS NOT NULL)";
		do {
			if ($this->isTimeUp()) {
				return false;
			}
			$select = (new Query())
				->select("f.id, NULLIF(f.parent_id, 0), 'Directory', " . self::nameSql('f.name', 'f.id') . ",
					CASE WHEN $own THEN f.acl_id WHEN ta.id IS NOT NULL AND p.role <=> 'trash' THEN t.aclId WHEN p.id IS NOT NULL THEN p.aclId ELSE $fallbackAclId END,
					IF(p.id IS NULL OR ($own AND (p.role <=> 'trash' OR f.acl_id != p.aclId)), 1, 0),
					IF(f.parent_id = 0 AND f.name = 'trash', 'trash', NULL),
					NULL,
					NULLIF(f.comment, ''),
					FROM_UNIXTIME(f.ctime), FROM_UNIXTIME(f.mtime), FROM_UNIXTIME(f.mtime), FROM_UNIXTIME(f.mtime),
					IF(cu.id IS NULL, NULL, f.user_id), IF(mu.id IS NULL, NULL, f.muser_id)", true)
				->from('fs_folders', 'f')
				->join('files_node', 'e', 'e.id = f.id', 'LEFT')
				->join('files_node', 'p', 'p.id = f.parent_id', 'LEFT')
				->join('core_acl', 'a', 'a.id = f.acl_id', 'LEFT')
				->join('fs_trash', 't', 't.entityTypeId = ' . $folderTypeId . ' AND t.entityId = f.id', 'LEFT')
				->join('core_acl', 'ta', 'ta.id = t.aclId', 'LEFT')
				->join('core_user', 'cu', 'cu.id = f.user_id', 'LEFT')
				->join('core_user', 'mu', 'mu.id = f.muser_id', 'LEFT')
				->where('e.id IS NULL')
				->andWhere("(p.id IS NOT NULL OR (f.parent_id = 0 AND f.name NOT IN ($skipped)))")
				->orderBy(['f.id' => 'ASC'])
				->limit(self::BATCH_SIZE);

			$stmt = $db->insert('files_node', $select, ['id', 'parentId', 'type', 'name', 'aclId', 'hasOwnAcl', 'role',
				'quotaUserId', 'comment', 'created', 'modified', 'accessed', 'changed', 'createdBy', 'modifiedBy']);
			$stmt->execute();
			$count = $stmt->rowCount();
		} while ($count > 0);

		// ACLs that a module owns are replaced in acls(), after the tree is there
		return true;
	}

	/**
	 * The tables of entities with a folder: [entity type ID, table, column with the folder ID, primary key]
	 *
	 * @return array<array{int, string, string, string}>
	 */
	public static function entityFolderTables(): array
	{
		$tables = [];
		foreach (EntityType::findAll() as $type) {
			$module = $type->getModule();
			if (!$module || !$module->isAvailable()) {
				continue;
			}
			$cls = $type->getClassName();
			if (is_a($cls, FileNode::class, true)) {
				continue;
			}
			if (is_a($cls, \go\core\jmap\Entity::class, true)) {
				$column = $cls::getMapping()->getColumn('filesFolderId');
				if ($column) {
					$tables[] = [$type->getId(), $column->getTable()->getName(), 'filesFolderId', 'id'];
				}
			} else if (is_a($cls, ActiveRecord::class, true)) {
				$model = $cls::model();
				$pk = $model->primaryKey();
				if ($model->hasFiles() && is_string($pk)) {
					$tables[] = [$type->getId(), $model->tableName(), 'files_folder_id', $pk];
				}
			}
		}
		return $tables;
	}

	/**
	 * Mark the folders of entities. They have the ACL of the entity, which they don't own.
	 *
	 * @throws Exception
	 */
	private function entityFolders(): bool
	{
		$db = go()->getDbConnection();
		foreach (self::entityFolderTables() as [$typeId, $table, $column, $pk]) {
			$db->exec("UPDATE `files_node` n JOIN `$table` t ON t.`$column` = n.id
				SET n.entityTypeId = $typeId, n.entityId = t.`$pk`, n.hasOwnAcl = 1
				WHERE n.type = 'Directory' AND n.entityTypeId IS NULL");
		}
		return true;
	}

	/**
	 * Insert the files that have a blob, in folders that were migrated
	 *
	 * @throws Exception
	 */
	private function files(): bool
	{
		$db = go()->getDbConnection();
		$offset = self::offset();
		$fileTypeId = self::legacyTypeId('File');
		$newId = "(f.id + $offset)";
		// a file and a folder can't have the same name in a folder on disk, so only the length can be a problem
		$name = self::nameSql('f.name', $newId, 'f.extension');
		$lastId = (int) self::state('files.lastId');
		do {
			if ($this->isTimeUp()) {
				self::setState('files.lastId', (string) $lastId);
				return false;
			}
			$batchEnd = (int) $db->selectSingleValue('MAX(id)')->from(
				(new Query())->select('id')->from('fs_files')->where('id', '>', $lastId)->orderBy(['id' => 'ASC'])->limit(self::BATCH_SIZE), 'b')->single();
			if (!$batchEnd) {
				break;
			}

			$select = (new Query())
				->select("$newId, f.folder_id, 'File', $name, fb.blobId, b.size, b.type,
					IF(ta.id IS NOT NULL AND p.role <=> 'trash', t.aclId, p.aclId), 0, NULL, NULLIF(f.comment, ''),
					IF(f.content_expire_date > 0, FROM_UNIXTIME(f.content_expire_date), NULL),
					FROM_UNIXTIME(f.ctime), FROM_UNIXTIME(f.mtime), FROM_UNIXTIME(f.mtime), FROM_UNIXTIME(f.mtime),
					IF(cu.id IS NULL, NULL, f.user_id), IF(mu.id IS NULL, NULL, f.muser_id),
					IF(lu.id IS NULL, NULL, f.lock_id), IF(lu.id IS NULL, NULL, f.locked_user_id),
					IF(lu.id IS NULL OR f.lock_expires_at IS NULL, NULL, FROM_UNIXTIME(f.lock_expires_at)),
					GREATEST(f.version, COALESCE((SELECT MAX(v.version) + 1 FROM fs_versions v WHERE v.file_id = f.id), 1))", true)
				->from('fs_files', 'f')
				->join('files_node', 'p', "p.id = f.folder_id AND p.type = 'Directory'")
				->join('fs_file_blob', 'fb', 'fb.fileId = f.id AND fb.blobId IS NOT NULL AND fb.mtime = f.mtime AND fb.size = f.size')
				->join('core_blob', 'b', 'b.id = fb.blobId')
				->join('files_node', 'e', "e.id = $newId", 'LEFT')
				->join('fs_trash', 't', 't.entityTypeId = ' . $fileTypeId . ' AND t.entityId = f.id', 'LEFT')
				->join('core_acl', 'ta', 'ta.id = t.aclId', 'LEFT')
				->join('core_user', 'cu', 'cu.id = f.user_id', 'LEFT')
				->join('core_user', 'mu', 'mu.id = f.muser_id', 'LEFT')
				->join('core_user', 'lu', 'lu.id = f.locked_user_id', 'LEFT')
				->where('f.id', '>', $lastId)
				->andWhere('f.id', '<=', $batchEnd)
				->andWhere('e.id IS NULL');

			$db->insert('files_node', $select, ['id', 'parentId', 'type', 'name', 'blobId', 'size', 'mediaType', 'aclId',
				'hasOwnAcl', 'quotaUserId', 'comment', 'expiresAt', 'created', 'modified', 'accessed', 'changed', 'createdBy',
				'modifiedBy', 'lockId', 'lockedBy', 'lockExpiresAt', 'version'])->execute();
			$lastId = $batchEnd;
		} while (true);

		self::setState('files.lastId', (string) $lastId);
		return true;
	}

	/**
	 * Insert the versions that have a blob, of files that were migrated. A second version with the same number, which
	 * the old module could have, is left out.
	 *
	 * @throws Exception
	 */
	private function versions(): bool
	{
		$db = go()->getDbConnection();
		$offset = self::offset();
		$lastId = (int) self::state('versions.lastId');
		do {
			if ($this->isTimeUp()) {
				self::setState('versions.lastId', (string) $lastId);
				return false;
			}
			$batchEnd = (int) $db->selectSingleValue('MAX(id)')->from(
				(new Query())->select('id')->from('fs_versions')->where('id', '>', $lastId)->orderBy(['id' => 'ASC'])->limit(self::BATCH_SIZE), 'b')->single();
			if (!$batchEnd) {
				break;
			}
			$select = (new Query())
				->select("n.id, v.version, vb.blobId, b.size, b.type, FROM_UNIXTIME(v.mtime), IF(u.id IS NULL, NULL, v.user_id)")
				->from('fs_versions', 'v')
				->join('files_node', 'n', "n.id = v.file_id + $offset AND n.type = 'File'")
				->join('fs_version_blob', 'vb', 'vb.versionId = v.id AND vb.blobId IS NOT NULL')
				->join('core_blob', 'b', 'b.id = vb.blobId')
				->join('core_user', 'u', 'u.id = v.user_id', 'LEFT')
				->where('v.id', '>', $lastId)
				->andWhere('v.id', '<=', $batchEnd);
			$db->insertIgnore('files_version', $select, ['nodeId', 'version', 'blobId', 'size', 'mediaType', 'createdAt', 'createdBy'])->execute();
			$lastId = $batchEnd;
		} while (true);

		self::setState('versions.lastId', (string) $lastId);
		return true;
	}

	/**
	 * Fill the closure table: a row for each node with itself, then with its ancestors, one level further each time
	 *
	 * @throws Exception
	 */
	private function tree(): bool
	{
		$db = go()->getDbConnection();
		$depth = (int) (self::state('tree.depth') ?? 0);
		while (true) {
			if ($this->isTimeUp()) {
				self::setState('tree.depth', (string) $depth);
				return false;
			}
			if ($depth === 0) {
				$stmt = $db->insertIgnore('files_node_tree', (new Query())->select('id, id, 0')->from('files_node'),
					['ancestorId', 'nodeId', 'depth']);
			} else {
				$stmt = $db->insertIgnore('files_node_tree', (new Query())->select("t.ancestorId, n.id, $depth")
					->from('files_node', 'n')
					->join('files_node_tree', 't', 't.nodeId = n.parentId AND t.depth = ' . ($depth - 1)),
					['ancestorId', 'nodeId', 'depth']);
			}
			$stmt->execute();
			// depth 0 always has rows; a level without rows means there are no deeper ones
			if ($depth > 0 && $stmt->rowCount() === 0 && !$db->selectSingleValue('nodeId')->from('files_node_tree')->where('depth', '=', $depth)->single()) {
				break;
			}
			$depth++;
			self::setState('tree.depth', (string) $depth);
		}
		return true;
	}

	/**
	 * Make the ACLs right for the new module
	 *
	 * - An ACL that a folder owned is owned by the node now. The new module treats an ACL of another type as the ACL of
	 *   an entity, which can only be changed at that entity.
	 * - An ACL of a module on a folder, like on the folders at the top level, is copied for the folder, so changing the
	 *   folder doesn't change the module, and removing the old module doesn't remove the ACL. The deepest folders go
	 *   first, so a folder below another with the same ACL gets its own copy.
	 * - Everyone may read the trash, as in the new module: a node in it keeps the ACL of where it was deleted.
	 *
	 * @throws Exception
	 */
	private function acls(): bool
	{
		$db = go()->getDbConnection();
		$nodeTypeId = FileNode::entityType()->getId();
		// only the ACLs of folders: the entity type Folder has a default ACL too
		$db->exec("UPDATE core_acl SET entityTypeId = $nodeTypeId, usedIn = 'files_node.aclId'
			WHERE entityTypeId = " . self::legacyTypeId('Folder') . " AND usedIn = 'fs_folders.acl_id'");

		$moduleAcls = (new Query())
			->select('n.id, n.aclId, MAX(x.depth) AS nodeDepth')
			->from('files_node', 'n')
			->join('core_acl', 'a', 'a.id = n.aclId')
			->join('files_node_tree', 'x', 'x.nodeId = n.id')
			->where('n.hasOwnAcl = 1 AND n.entityTypeId IS NULL')
			->andWhere('a.entityTypeId', '=', Module::entityType()->getId())
			->groupBy(['n.id', 'n.aclId'])
			->orderBy(['nodeDepth' => 'DESC', 'n.id' => 'ASC'])
			->fetchMode(\PDO::FETCH_ASSOC)
			->all();
		foreach ($moduleAcls as $row) {
			if ($this->isTimeUp()) {
				return false;
			}
			$acl = Acl::findById($row['aclId'])->copy();
			$acl->usedIn = 'files_node.aclId';
			$acl->entityTypeId = $nodeTypeId;
			$acl->entityId = (int) $row['id'];
			$acl->ownedBy = 1;
			if (!$acl->save()) {
				throw new Exception("Could not copy ACL " . $row['aclId'] . " for folder " . $row['id']);
			}
			$db->exec("UPDATE files_node x JOIN files_node_tree t ON t.nodeId = x.id AND t.ancestorId = " . (int) $row['id'] . "
				SET x.aclId = " . (int) $acl->id . " WHERE x.aclId = " . (int) $row['aclId']);
		}

		$trashAclId = $db->selectSingleValue('aclId')->from('files_node')
			->where('role', '=', FileNode::ROLE_TRASH)->andWhere('parentId', 'IS', null)->single();
		if ($trashAclId) {
			$acl = Acl::findById($trashAclId);
			$everyone = $acl->findGroup(Group::ID_EVERYONE);
			if (!$everyone || $everyone->level < Acl::LEVEL_READ) {
				// what it was, for reset()
				self::setState('trash.everyone', $everyone ? (string) $everyone->level : '0');
				$acl->addGroup(Group::ID_EVERYONE, Acl::LEVEL_READ);
				if (!$acl->save()) {
					throw new Exception("Could not share the trash with everyone");
				}
			}
		}
		return true;
	}

	/**
	 * Record where the nodes in the trash were deleted from, as {@see FileNode::restore()} needs it
	 *
	 * @throws Exception
	 */
	private function trash(): bool
	{
		$db = go()->getDbConnection();
		$offset = self::offset();
		$fileTypeId = self::legacyTypeId('File');
		$rows = (new Query())
			->select("IF(t.entityTypeId = $fileTypeId, t.entityId + $offset, t.entityId) AS nodeId, t.parentId, t.name, t.fullPath,
				IF(u.id IS NULL, NULL, t.deletedBy) AS deletedBy, t.deletedAt")
			->from('fs_trash', 't')
			->join('files_node', 'n', "n.id = IF(t.entityTypeId = $fileTypeId, t.entityId + $offset, t.entityId)")
			->join('files_node', 'trash', "trash.id = n.parentId AND trash.role = 'trash'")
			->join('files_trash', 'e', 'e.nodeId = n.id', 'LEFT')
			->join('core_user', 'u', 'u.id = t.deletedBy', 'LEFT')
			->where('e.nodeId IS NULL')
			->andWhere('t.entityTypeId', 'IN', [$fileTypeId, self::legacyTypeId('Folder')])
			->fetchMode(\PDO::FETCH_ASSOC)
			->all();

		foreach ($rows as $row) {
			if ($this->isTimeUp()) {
				return false;
			}
			$db->insert('files_trash', [
				'nodeId' => $row['nodeId'],
				'originalParentId' => $row['parentId'],
				'originalName' => mb_substr($row['name'], 0, 255),
				'originalPath' => json_encode(self::originalPath((int) $row['parentId'], (string) $row['fullPath'])),
				'deletedBy' => $row['deletedBy'],
				'deletedAt' => $row['deletedAt'] ?? gmdate('Y-m-d H:i:s'),
			])->execute();
		}
		return true;
	}

	/**
	 * The folders a node was deleted from, from the top: the folders that are still there with their ID, the others
	 * with ID "0", which restore creates again.
	 *
	 * @return array<array{id: string, name: string}>
	 */
	private static function originalPath(int $parentId, string $fullPath): array
	{
		$db = go()->getDbConnection();
		$path = $db->select('n.id, n.name')->from('files_node_tree', 't')
			->join('files_node', 'n', 'n.id = t.ancestorId')
			->where('t.nodeId', '=', $parentId)->orderBy(['t.depth' => 'DESC'])
			->fetchMode(\PDO::FETCH_ASSOC)->all();
		if (!empty($path) && $path[0]['name'] !== 'trash') {
			return array_map(fn($f) => ['id' => (string) $f['id'], 'name' => $f['name']], $path);
		}

		// the folder is gone: follow the path by name as far as it's there
		$result = [];
		$parentId = null;
		foreach (explode('/', trim($fullPath, '/')) as $name) {
			if ($name === '') {
				continue;
			}
			$id = $parentId === false ? null : $db->selectSingleValue('id')->from('files_node')
				->where('name', '=', $name)->andWhere('type', '=', FileNode::TYPE_DIRECTORY)
				->andWhere('parentId', $parentId === null ? 'IS' : '=', $parentId)->single();
			$parentId = $id ?: false;
			$result[] = ['id' => $id ? (string) $id : '0', 'name' => $name];
		}
		return $result;
	}

	/**
	 * The user whose quota a node counts for, as in the new module: the user whose home folder (users/{name}) it is in.
	 * In the trash, the user whose home folder it was deleted from. The home folders get their role.
	 *
	 * @throws Exception
	 */
	private function quota(): bool
	{
		$db = go()->getDbConnection();
		$db->exec("UPDATE files_node n
			JOIN files_node_tree t ON t.nodeId = n.id
			JOIN files_node h ON h.id = t.ancestorId AND h.type = 'Directory'
			JOIN files_node r ON r.id = h.parentId AND r.parentId IS NULL AND r.name = 'users'
			JOIN core_user u ON u.homeDir = CONCAT('users/', h.name)
			SET n.quotaUserId = u.id");
		// users can't rename, move or delete their home folder, as in the old module
		$db->exec("UPDATE files_node h
			JOIN files_node r ON r.id = h.parentId AND r.parentId IS NULL AND r.name = 'users'
			JOIN core_user u ON u.homeDir = CONCAT('users/', h.name)
			SET h.role = '" . FileNode::ROLE_HOME . "'
			WHERE h.type = 'Directory'");

		// originalPath starts at the top level. The old module doesn't delete home folders themselves: they're read-only.
		$db->exec("UPDATE files_node n
			JOIN files_node_tree t ON t.nodeId = n.id
			JOIN files_trash x ON x.nodeId = t.ancestorId
			JOIN core_user u ON u.homeDir = CONCAT('users/', JSON_UNQUOTE(JSON_EXTRACT(x.originalPath, '$[1].name')))
			SET n.quotaUserId = u.id
			WHERE JSON_UNQUOTE(JSON_EXTRACT(x.originalPath, '$[0].name')) = 'users'");
		return true;
	}

	/**
	 * The users with a disk quota that the files in the new module don't fit in. The old module checked the usage that
	 * it counted along, which may be less than what the files and their versions add up to.
	 *
	 * @return array<array{id: int, username: string, quota: int, usage: int, oldUsage: int}> Quota and usage in bytes
	 */
	public static function overQuota(): array
	{
		$usage = (new Query())->select('quotaUserId AS userId, size')->from('files_node')
			->where("type = 'File' AND quotaUserId IS NOT NULL")
			->union((new Query())->select('n.quotaUserId, v.size')->from('files_version', 'v')
				->join('files_node', 'n', 'n.id = v.nodeId')->where('n.quotaUserId IS NOT NULL'), true);
		$rows = (new Query())
			->select('u.id, u.username, u.disk_quota * 1048576 AS quota, SUM(q.size) AS `usage`, u.disk_usage AS oldUsage')
			->from('core_user', 'u')
			->join($usage, 'q', 'q.userId = u.id')
			->where('u.disk_quota > 0')
			->groupBy(['u.id'])
			->having('`usage` > quota')
			->orderBy(['u.id' => 'ASC'])
			->fetchMode(\PDO::FETCH_ASSOC)
			->all();
		return array_map(fn($row) => ['id' => (int) $row['id'], 'username' => $row['username'], 'quota' => (int) $row['quota'],
			'usage' => (int) $row['usage'], 'oldUsage' => (int) $row['oldUsage']], $rows);
	}

	/**
	 * Users who are notified of changes in a folder, and the favourite folders of users (bookmarks in the old module)
	 *
	 * @throws Exception
	 */
	private function subscriptions(): bool
	{
		go()->getDbConnection()->exec("INSERT INTO files_node_user (nodeId, userId, notify)
			SELECT n.id, s.user_id, 1 FROM fs_notifications s
			JOIN files_node n ON n.id = s.folder_id AND n.type = 'Directory'
			JOIN core_user u ON u.id = s.user_id
			ON DUPLICATE KEY UPDATE notify = 1");
		go()->getDbConnection()->exec("INSERT INTO files_node_user (nodeId, userId, isFavorite)
			SELECT n.id, b.user_id, 1 FROM fs_bookmarks b
			JOIN files_node n ON n.id = b.folder_id AND n.type = 'Directory'
			JOIN core_user u ON u.id = b.user_id
			ON DUPLICATE KEY UPDATE isFavorite = 1");
		return true;
	}

	/**
	 * The columns that reference files and folders by entity type and ID: the links, and every table with an
	 * entityTypeId and entityId column, like search, history, comments and alerts, also of other modules
	 *
	 * @return array<array{string, string, string}> [table, entity type column, ID column]
	 */
	public static function referenceColumns(): array
	{
		$db = go()->getDbConnection();
		$excluded = implode(',', array_map(fn($t) => $db->getPDO()->quote($t), self::NOT_REFERENCES));
		// the tables of the old module stay as they are, and the new module's are migrated already
		$tables = $db->query("SELECT c.TABLE_NAME FROM information_schema.COLUMNS c
			JOIN information_schema.COLUMNS i ON i.TABLE_SCHEMA = c.TABLE_SCHEMA AND i.TABLE_NAME = c.TABLE_NAME AND i.COLUMN_NAME = 'entityId'
			JOIN information_schema.TABLES t ON t.TABLE_SCHEMA = c.TABLE_SCHEMA AND t.TABLE_NAME = c.TABLE_NAME AND t.TABLE_TYPE = 'BASE TABLE'
			WHERE c.TABLE_SCHEMA = DATABASE() AND i.TABLE_SCHEMA = DATABASE() AND t.TABLE_SCHEMA = DATABASE()
			AND c.COLUMN_NAME = 'entityTypeId' AND c.TABLE_NAME NOT IN ($excluded)
			AND c.TABLE_NAME NOT LIKE 'fs\\_%' AND c.TABLE_NAME NOT LIKE 'files\\_%'
			ORDER BY c.TABLE_NAME")->fetchAll(\PDO::FETCH_COLUMN);

		$columns = [['core_link', 'fromEntityTypeId', 'fromId'], ['core_link', 'toEntityTypeId', 'toId']];
		foreach ($tables as $table) {
			$columns[] = [$table, 'entityTypeId', 'entityId'];
		}
		return $columns;
	}

	/**
	 * Make references to files and folders of the old module reference their nodes. A reference to a file that wasn't
	 * migrated stays as it is. It can run again: what is rewritten has another entity type.
	 *
	 * @param string $table
	 * @param string $typeColumn The column with the entity type
	 * @param string $idColumn The column with the ID, a number or a string
	 * @param float|null $until Stop at this time, from microtime(true)
	 * @return bool True when everything is rewritten, false when the time was up first
	 * @throws Exception
	 */
	public static function rewriteReferences(string $table, string $typeColumn, string $idColumn, ?float $until = null): bool
	{
		$db = go()->getDbConnection();
		$offset = self::offset();
		$nodeTypeId = FileNode::entityType()->getId();
		// search words are made again for the node, with the description and words of the new module
		$extra = $table === 'core_search' ? ', `rebuild` = 1' : '';
		$types = [
			// [old entity type, the new ID, the node type]
			[self::legacyTypeId('Folder'), "`$idColumn`", FileNode::TYPE_DIRECTORY],
			[self::legacyTypeId('File'), "`$idColumn` + $offset", FileNode::TYPE_FILE],
		];
		foreach ($types as [$typeId, $newId, $nodeType]) {
			do {
				if ($until !== null && microtime(true) >= $until) {
					return false;
				}
				$count = $db->exec("UPDATE `$table` SET `$typeColumn` = $nodeTypeId, `$idColumn` = $newId $extra
					WHERE `$typeColumn` = $typeId AND $newId IN (SELECT id FROM files_node WHERE type = '$nodeType')
					LIMIT " . self::BATCH_SIZE);
			} while ($count > 0);
		}
		return true;
	}

	/**
	 * @throws Exception
	 */
	private function customFields(): bool
	{
		array_push($this->log, ...CustomFieldsMigrator::run());
		return true;
	}

	/**
	 * After the custom fields of files and folders, as those can be of the type "File" too
	 *
	 * @throws Exception
	 */
	private function fileFields(): bool
	{
		array_push($this->log, ...FileFieldsMigrator::run());
		return true;
	}

	/**
	 * Rewrite the references to files and folders. Links to and search words of files that weren't migrated are
	 * deleted; other references to them, like history, stay as they were.
	 *
	 * @throws Exception
	 */
	private function references(): bool
	{
		$db = go()->getDbConnection();
		foreach (self::referenceColumns() as [$table, $typeColumn, $idColumn]) {
			if (!self::rewriteReferences($table, $typeColumn, $idColumn, $this->until)) {
				return false;
			}
		}

		// an item that isn't a folder, like "All files" of the MCP files tools, belongs to the new module too
		$nodeTypeId = FileNode::entityType()->getId();
		$folderTypeId = self::legacyTypeId('Folder');
		foreach (self::referenceColumns() as [$table, $typeColumn, $idColumn]) {
			if ($table !== 'core_link') {
				$db->exec("UPDATE `$table` SET `$typeColumn` = $nodeTypeId WHERE `$typeColumn` = $folderTypeId AND `$idColumn` NOT REGEXP '^[0-9]+$'");
			}
		}

		$legacyTypeIds = [self::legacyTypeId('File'), self::legacyTypeId('Folder')];
		$db->delete('core_link', (new Query())->where('fromEntityTypeId', 'IN', $legacyTypeIds)->orWhere('toEntityTypeId', 'IN', $legacyTypeIds))->execute();
		$db->delete('core_search', ['entityTypeId' => $legacyTypeIds])->execute();

		static::fireEvent(self::EVENT_REFERENCES, self::offset());
		return true;
	}

	/**
	 * The foreign key of a column, optionally only when it's to a certain table
	 *
	 * It reads the definition of the table. The same in information_schema opens the tables of every database of the
	 * server, which takes minutes and a lot of memory when there are many.
	 *
	 * @internal For the classes of the migration
	 * @return array{name: string, table: string, column: string, onDelete: string}|null
	 */
	public static function foreignKey(string $table, string $column, ?string $referencedTable = null): ?array
	{
		$sql = go()->getDbConnection()->query("SHOW CREATE TABLE `$table`")->fetch(\PDO::FETCH_NUM)[1];
		preg_match_all('/CONSTRAINT `([^`]+)` FOREIGN KEY \(`([^`]+)`\) REFERENCES `([^`]+)` \(`([^`]+)`\)(?: ON DELETE (CASCADE|SET NULL|NO ACTION|RESTRICT))?/', $sql, $keys, PREG_SET_ORDER);
		foreach ($keys as $key) {
			if (strcasecmp($key[2], $column) === 0 && ($referencedTable === null || strcasecmp($key[3], $referencedTable) === 0)) {
				return ['name' => $key[1], 'table' => $key[3], 'column' => $key[4], 'onDelete' => $key[5] ?? 'RESTRICT'];
			}
		}
		return null;
	}

	private static function isNullable(string $table, string $column): bool
	{
		$db = go()->getDbConnection();
		return $db->query("SELECT IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
			AND TABLE_NAME = " . $db->getPDO()->quote($table) . " AND COLUMN_NAME = " . $db->getPDO()->quote($column))
			->fetchColumn() === 'YES';
	}

	/**
	 * Point a column with the IDs of files of the old module to the nodes, for a module that listens to
	 * {@see EVENT_REFERENCES}. A foreign key to fs_files becomes one to files_node. A reference to a file that wasn't
	 * migrated is emptied, or its row deleted when the column can't be empty. It can run again after a failure.
	 *
	 * @param string $table The table, which the module owns
	 * @param string $column A column with file IDs
	 * @throws Exception
	 */
	public static function moveFileReferences(string $table, string $column): void
	{
		self::moveReferences($table, $column, 'fs_files', 'files_node', self::offset());
	}

	/**
	 * Point a column with IDs of a table of the old module to a table of this one
	 *
	 * @internal For the classes of the migration
	 * @param int $offset What a new ID is more than the old one
	 * @throws Exception
	 */
	public static function moveReferences(string $table, string $column, string $oldTable, string $newTable, int $offset): void
	{
		$db = go()->getDbConnection();
		$key = 'fileReferences.' . $table . '.' . $column;
		$state = json_decode(self::state($key) ?? 'null', true);
		if ($state === null) {
			$state = ['foreignKey' => self::foreignKey($table, $column, $oldTable), 'moved' => false];
			self::setState($key, json_encode($state));
		}
		$foreignKey = $state['foreignKey'];
		if ($foreignKey && self::foreignKey($table, $column, $oldTable)) {
			$db->exec("ALTER TABLE `$table` DROP FOREIGN KEY `{$foreignKey['name']}`");
		}
		if (!$state['moved']) {
			$db->beginTransaction();
			try {
				$missing = "`$table` t LEFT JOIN `$newTable` n ON n.id = t.`$column` + $offset";
				if (self::isNullable($table, $column)) {
					$db->exec("UPDATE $missing SET t.`$column` = NULL WHERE t.`$column` IS NOT NULL AND n.id IS NULL");
				} else {
					$db->exec("DELETE t FROM $missing WHERE n.id IS NULL");
				}
				// the highest first, so a new ID never meets an old one in a unique key
				$db->exec("UPDATE `$table` SET `$column` = `$column` + $offset WHERE `$column` IS NOT NULL ORDER BY `$column` DESC");
				$state['moved'] = true;
				self::setState($key, json_encode($state));
				$db->commit();
			} catch (\Throwable $e) {
				$db->rollBack();
				throw $e;
			}
		}
		if ($foreignKey && !self::foreignKey($table, $column, $newTable)) {
			$db->exec("ALTER TABLE `$table` ADD CONSTRAINT `{$foreignKey['name']}` FOREIGN KEY (`$column`)
				REFERENCES `$newTable` (id) ON DELETE {$foreignKey['onDelete']}");
		}
	}

	/**
	 * Point a column that {@see moveFileReferences()} moved to the files of the old module again, for a module that
	 * listens to {@see EVENT_RESET}. What was emptied or deleted stays so.
	 *
	 * @throws Exception
	 */
	public static function restoreFileReferences(string $table, string $column): void
	{
		self::restoreReferences($table, $column, 'fs_files', 'files_node', self::offset());
	}

	/**
	 * Undo {@see moveReferences()}
	 *
	 * @internal For the classes of the migration
	 * @throws Exception
	 */
	public static function restoreReferences(string $table, string $column, string $oldTable, string $newTable, int $offset): void
	{
		$db = go()->getDbConnection();
		$key = 'fileReferences.' . $table . '.' . $column;
		$state = json_decode(self::state($key) ?? 'null', true);
		if ($state === null) {
			return;
		}
		$foreignKey = $state['foreignKey'];
		$nodeKey = self::foreignKey($table, $column, $newTable);
		if ($nodeKey) {
			$db->exec("ALTER TABLE `$table` DROP FOREIGN KEY `{$nodeKey['name']}`");
		}
		if ($state['moved']) {
			$db->beginTransaction();
			try {
				// the lowest first, so an old ID never meets a new one in a unique key
				$db->exec("UPDATE `$table` SET `$column` = `$column` - $offset WHERE `$column` > $offset ORDER BY `$column` ASC");
				// what was made for a node after the migration has no file in the old module
				$missing = "`$table` t LEFT JOIN `$oldTable` f ON f.id = t.`$column`";
				if (self::isNullable($table, $column)) {
					$db->exec("UPDATE $missing SET t.`$column` = NULL WHERE t.`$column` IS NOT NULL AND f.id IS NULL");
				} else {
					$db->exec("DELETE t FROM $missing WHERE f.id IS NULL");
				}
				$state['moved'] = false;
				self::setState($key, json_encode($state));
				$db->commit();
			} catch (\Throwable $e) {
				$db->rollBack();
				throw $e;
			}
		}
		if ($foreignKey && !self::foreignKey($table, $column, $oldTable)) {
			$db->exec("ALTER TABLE `$table` ADD CONSTRAINT `{$foreignKey['name']}` FOREIGN KEY (`$column`)
				REFERENCES `$oldTable` (id) ON DELETE {$foreignKey['onDelete']}");
		}
	}

	/**
	 * Undo the migration, to start again or to go back to the old module. Only before anyone used the new module: it
	 * deletes every node.
	 *
	 * @throws Exception
	 */
	public static function reset(): void
	{
		$db = go()->getDbConnection();
		$nodeTypeId = FileNode::entityType()->getId();
		$trashAclId = $db->selectSingleValue('aclId')->from('files_node')
			->where('role', '=', FileNode::ROLE_TRASH)->andWhere('parentId', 'IS', null)->single();
		$everyoneLevel = self::state('trash.everyone');
		$offset = self::isStarted() ? self::offset() : null;
		if ($offset !== null) {
			// before the nodes go, as the foreign keys to them would delete the rows; and outside the transaction, as
			// changing a foreign key ends one
			static::fireEvent(self::EVENT_RESET);
			FileFieldsMigrator::reset();
			CustomFieldsMigrator::reset();
		}

		$db->beginTransaction();
		try {
			// not by cascading from the top: InnoDB stops cascading after 15 levels
			foreach (['files_node_tree', 'files_version', 'files_trash', 'files_share_link', 'files_node_user', 'files_notification'] as $table) {
				$db->exec("DELETE FROM `$table`");
			}
			$db->exec("UPDATE files_node SET parentId = NULL");
			$db->exec("DELETE FROM files_node");
			// the ACLs of folders belong to the folders of the old module again; the copies are deleted
			$db->exec("UPDATE core_acl SET entityTypeId = " . self::legacyTypeId('Folder') . ", usedIn = 'fs_folders.acl_id'
				WHERE entityTypeId = $nodeTypeId AND usedIn = 'files_node.aclId' AND id IN (SELECT acl_id FROM fs_folders)");
			$db->delete('core_acl', ['entityTypeId' => $nodeTypeId, 'usedIn' => 'files_node.aclId'])->execute();
			$acl = $trashAclId && $everyoneLevel !== null ? Acl::findById($trashAclId) : null;
			if ($acl) {
				$acl->addGroup(Group::ID_EVERYONE, (int) $everyoneLevel ?: null);
				if (!$acl->save()) {
					throw new Exception("Could not restore the ACL of the trash");
				}
			}
			if ($offset !== null) {
				// references point to the files and folders of the old module again; deleted links of missing files stay
				// deleted, and search words are made again by the search rebuild
				$fileTypeId = self::legacyTypeId('File');
				$folderTypeId = self::legacyTypeId('Folder');
				foreach (self::referenceColumns() as [$table, $typeColumn, $idColumn]) {
					// an item that isn't a node, like "All files" of the MCP files tools, belongs to the old module's folders
					$db->exec("UPDATE `$table` SET `$typeColumn` = $folderTypeId
						WHERE `$typeColumn` = $nodeTypeId AND `$idColumn` NOT REGEXP '^[0-9]+$'");
					$db->exec("UPDATE `$table` SET `$typeColumn` = IF(`$idColumn` > $offset, $fileTypeId, $folderTypeId),
						`$idColumn` = IF(`$idColumn` > $offset, `$idColumn` - $offset, `$idColumn`)
						WHERE `$typeColumn` = $nodeTypeId");
				}
			}
			$db->exec("DELETE FROM files_migration");
			$db->commit();
		} catch (\Throwable $e) {
			$db->rollBack();
			throw $e;
		}
	}

	/**
	 * Files that weren't migrated because they're missing on disk or their folder wasn't migrated
	 *
	 * @return array<array{id: int, folderId: int, name: string, path: ?string}> The path is null when the folder wasn't
	 *  migrated
	 */
	public static function missingFiles(int $limit = 100): array
	{
		$offset = self::offset();
		$rows = (new Query())
			->select('f.id, f.folder_id AS folderId, f.name')
			->from('fs_files', 'f')
			->join('files_node', 'n', "n.id = f.id + $offset", 'LEFT')
			->where('n.id IS NULL')
			->orderBy(['f.id' => 'ASC'])
			->limit($limit)
			->fetchMode(\PDO::FETCH_ASSOC)
			->all();
		foreach ($rows as &$row) {
			$names = (new Query())->selectSingleValue('n.name')->from('files_node_tree', 't')
				->join('files_node', 'n', 'n.id = t.ancestorId')
				->where('t.nodeId', '=', $row['folderId'])->orderBy(['t.depth' => 'DESC'])->all();
			$row['path'] = empty($names) ? null : implode('/', $names) . '/' . $row['name'];
		}
		return $rows;
	}

	/**
	 * Counts of the old and the migrated folders, files and versions, and which steps are done
	 *
	 * @return array<string, int|string|null>
	 */
	public static function status(): array
	{
		$db = go()->getDbConnection();
		$count = fn(string $table, string $where = '1') => (int) $db->selectSingleValue('COUNT(*)')->from($table)->where($where)->single();
		$status = [
			'folders' => $count('fs_folders'),
			'files' => $count('fs_files'),
			'versions' => $count('fs_versions'),
			'migratedFolders' => $count('files_node', "type = 'Directory'"),
			'migratedFiles' => $count('files_node', "type = 'File'"),
			'migratedVersions' => $count('files_version'),
		];
		if (self::isStarted()) {
			$offset = self::offset();
			// the content is the blob of the file, checked by its hash: the sizes must be the same as in the old module
			$status['differentSize'] = (int) $db->selectSingleValue('COUNT(*)')->from('files_node', 'n')
				->join('fs_files', 'f', "f.id = n.id - $offset")
				->where("n.type = 'File' AND n.size != f.size")->single();
			$status['renamed'] = (int) $db->selectSingleValue('COUNT(*)')->from('files_node', 'n')
				->join('fs_files', 'f', "f.id = n.id - $offset")
				->where("n.type = 'File' AND n.name != f.name")->single()
				+ (int) $db->selectSingleValue('COUNT(*)')->from('files_node', 'n')
				->join('fs_folders', 'f', "f.id = n.id")
				->where("n.type = 'Directory' AND n.name != f.name")->single();
		}
		if (self::state('step.quota') !== null) {
			$status['overQuota'] = count(self::overQuota());
		}
		foreach (self::STEPS as $step) {
			$status['step.' . $step] = self::state('step.' . $step);
		}
		$status['done'] = self::state('done');
		return $status;
	}
}
