<?php

namespace go\modules\community\files\service;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\orm\exception\SaveException;
use GO\Base\Db\ActiveRecord;
use go\core\util\DateTime;
use go\modules\community\files\http\NodeContent;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileShareLink;

/**
 * The files service on the new files module (FileNode)
 *
 * The behaviour of a single node is on FileNode: this class checks the permissions of the service, maps the value
 * objects and does the work that spans several nodes or entities.
 */
class FileNodeFilesService extends FilesService
{
	/**
	 * The level of the current user on a node, every level for system()
	 */
	private function levelOf(FileNode $node): int
	{
		return $this->checkPermissions ? $node->getPermissionLevel() : Acl::LEVEL_MANAGE;
	}

	private function check(FileNode $node, int $level): void
	{
		if ($this->levelOf($node) < $level) {
			throw new Forbidden();
		}
	}

	private function findNode(int $id, string $type, int $level): FileNode
	{
		$node = $id > 0 ? FileNode::findById((string) $id) : null;
		if (!$node || $node->getType() !== $type) {
			throw new NotFound($type === FileNode::TYPE_FILE ? "File not found" : "Folder not found");
		}
		$this->check($node, $level);
		return $node;
	}

	private function findFile(int $fileId, int $level): FileNode
	{
		return $this->findNode($fileId, FileNode::TYPE_FILE, $level);
	}

	private function findFolder(int $folderId, int $level): FileNode
	{
		return $this->findNode($folderId, FileNode::TYPE_DIRECTORY, $level);
	}

	private static function folderInfo(FileNode $folder): FolderInfo
	{
		return new FolderInfo((int) $folder->id, $folder->parentId === null ? null : (int) $folder->parentId, $folder->name,
			(int) $folder->findAclId());
	}

	private static function fileInfo(FileNode $file): FileInfo
	{
		return new FileInfo(
			(int) $file->id,
			(int) $file->parentId,
			$file->name,
			$file->getSize(),
			$file->mediaType ?? 'application/octet-stream',
			$file->modified ?? $file->created ?? new \go\core\util\DateTime(),
			$file->activeLock(),
			$file->contentVersion(),
			$file->createdBy === null ? null : (int) $file->createdBy,
			$file->expiresAt !== null
		);
	}

	/**
	 * The child of a folder with this name, or at the top level when $parentId is null
	 */
	private static function findChild(?string $parentId, string $name, ?string $type = null): ?FileNode
	{
		$query = FileNode::find()->where('node.name', '=', $name)
			->andWhere('node.parentId', $parentId === null ? 'IS' : '=', $parentId);
		if ($type !== null) {
			$query->andWhere('node.type', '=', $type);
		}
		return $query->single() ?: null;
	}

	/**
	 * The names of a path, or null when it isn't a valid path
	 *
	 * @return string[]|null
	 */
	private static function pathParts(string $path): ?array
	{
		$parts = explode('/', trim($path, '/'));
		foreach ($parts as $part) {
			if (!FileNode::isValidName($part) || $part === '.' || $part === '..') {
				return null;
			}
		}
		return $parts;
	}

	private static function findFolderByParts(array $parts): ?FileNode
	{
		$folder = null;
		foreach ($parts as $part) {
			$folder = self::findChild($folder?->id, $part, FileNode::TYPE_DIRECTORY);
			if (!$folder) {
				return null;
			}
		}
		return $folder;
	}

	/**
	 * The folders of a path, created when they're missing, without permission checks. They are the administrator's, so
	 * the user who happens to trigger it doesn't own the ACL of one at the top level.
	 */
	private static function ensureFolderSystem(array $parts): FileNode
	{
		$folder = null;
		foreach ($parts as $part) {
			$child = self::findChild($folder?->id, $part, FileNode::TYPE_DIRECTORY);
			if (!$child) {
				$parentId = $folder?->id;
				$child = self::newFolder($parentId, $part, User::ID_SUPER_ADMIN);
			}
			$folder = $child;
		}
		if (!$folder) {
			throw new \InvalidArgumentException("Invalid path");
		}
		return $folder;
	}

	/**
	 * @param int|null $createdBy Who creates it, and owns its ACL when it gets one, or null for the current user
	 */
	private static function newFolder(?string $parentId, string $name, ?int $createdBy = null): FileNode
	{
		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parentId]);
		if ($createdBy !== null) {
			$folder->createdBy = (string) $createdBy;
		}
		self::save($folder);
		return $folder;
	}

	/**
	 * Save a node, with the errors of the model as the exceptions of the service
	 */
	public static function save(FileNode $node): void
	{
		if ($node->save()) {
			return;
		}
		if ($node->getValidationError(FileNode::QUOTA_ERROR)) {
			throw new QuotaExceeded();
		}
		$exists = $node->getValidationError(FileNode::EXISTS_ERROR);
		if ($exists) {
			// a node the user can't see isn't revealed
			throw ($exists['setError'] ?? null) === 'alreadyExists' ? new FileExists($node->name) : new Forbidden();
		}
		if ($node->getValidationError('lockedBy')) {
			throw new FileLocked($node->name);
		}
		throw new SaveException($node);
	}

	/**
	 * A blob with the content, readable for the current user
	 */
	private static function blobOf(Blob|string|File $content, string $name): Blob
	{
		if ($content instanceof Blob) {
			$content->grantCurrentUser();
			return $content;
		}
		$blob = is_string($content) ? Blob::fromString($content) : Blob::fromFile($content);
		$blob->name = $name;
		if (empty($blob->type)) {
			$blob->type = File::contentTypeOfExtension(strtolower(pathinfo($name, PATHINFO_EXTENSION))) ?? 'application/octet-stream';
		}
		if (!$blob->save()) {
			throw new SaveException($blob);
		}
		return $blob;
	}

	private static function mediaTypeOf(string $name, Blob $blob): string
	{
		return File::contentTypeOfExtension(strtolower(pathinfo($name, PATHINFO_EXTENSION)))
			?? FileNode::normalizeMediaType($blob->type) ?? 'application/octet-stream';
	}

	/**
	 * The ID of the folder that an entity or model stores, 0 when it has none
	 */
	private static function storedFolderId(Entity|ActiveRecord $entity): int
	{
		return (int) ($entity instanceof ActiveRecord ? $entity->getAttribute('files_folder_id') : ($entity->filesFolderId ?? 0));
	}

	/**
	 * The stored folder of an entity, null when it has none or it's gone
	 */
	private static function storedFolder(Entity|ActiveRecord $entity): ?FileNode
	{
		$folderId = self::storedFolderId($entity);
		$folder = $folderId > 0 ? FileNode::findById((string) $folderId) : null;
		return $folder && $folder->isDirectory() ? $folder : null;
	}

	/**
	 * The path of the folder of an entity, as names, or null when the entity has no path, like a model of the old framework
	 * without the properties for it
	 *
	 * @return string[]|null
	 */
	private static function entityPath(Entity|ActiveRecord $entity): ?array
	{
		$path = $entity->buildFilesPath();
		if (!is_string($path) || $path === '') {
			return null;
		}
		// the old module drops a trailing dot, which Windows doesn't allow
		$parts = self::pathParts(\go\core\util\StringUtil::normalize(rtrim($path, '.')));
		if ($parts === null || count($parts) < 2) {
			throw new \LogicException("Invalid files path of " . get_class($entity) . ": " . $path);
		}
		return $parts;
	}

	private function checkEntityLevel(Entity|ActiveRecord $entity, int $level): void
	{
		if ($entity instanceof ActiveRecord) {
			$this->checkModelLevel($entity, $level);
		} else if ($this->checkPermissions && !$entity->hasPermissionLevel($level)) {
			throw new Forbidden();
		}
	}

	public function entityFolder(Entity|ActiveRecord $entity, bool $create = true): ?FolderInfo
	{
		if ($entity instanceof ActiveRecord && !$entity->hasFiles()) {
			throw new \InvalidArgumentException(get_class($entity) . " has no files");
		}
		$this->checkEntityLevel($entity, Acl::LEVEL_READ);

		$folder = self::storedFolder($entity);
		if (!$folder) {
			if (!$create) {
				return null;
			}
			$this->checkEntityLevel($entity, Acl::LEVEL_WRITE);
		}

		$parts = self::entityPath($entity);
		if ($parts === null) {
			throw new \LogicException(get_class($entity) . " has no files path");
		}
		$folder = self::placeEntityFolder($entity, $parts, $folder);
		self::storeEntityFolderId($entity, (int) $folder->id, true);

		return self::folderInfo($folder);
	}

	/**
	 * The item that a folder belongs to: a subfolder belongs to the item of the folder above it, like a contact
	 *
	 * @param int $folderId
	 * @return Entity|ActiveRecord|null Null when it's not in the folder of an item, or when the current user may not
	 *   read that item
	 * @throws NotFound
	 * @throws Forbidden When the current user may not read the folder
	 */
	public function folderEntity(int $folderId): Entity|ActiveRecord|null
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);
		$owner = go()->getDbConnection()->select('n.entityTypeId, n.entityId')->from('files_node_tree', 't')
			->join('files_node', 'n', 'n.id = t.ancestorId')
			->where('t.nodeId', '=', $folder->id)->andWhere('n.entityTypeId', 'IS NOT', null)
			->orderBy(['t.depth' => 'ASC'])->single();
		$type = $owner ? EntityType::findById((int) $owner['entityTypeId']) : null;
		// the classes of a module that isn't available may not load
		if (!$type || !$type->getModule()->isAvailable()) {
			return null;
		}
		$cls = $type->getClassName();
		$entity = is_a($cls, ActiveRecord::class, true)
			? $cls::model()->findByPk($owner['entityId'], false, true)
			: $cls::findById($owner['entityId']);
		if (!$entity) {
			return null;
		}
		try {
			$this->checkEntityLevel($entity, Acl::LEVEL_READ);
		} catch (Forbidden) {
			return null;
		}
		return $entity;
	}

	/**
	 * Store the folder ID in the entity. A model of the old framework that is being saved stores it itself.
	 */
	private static function storeEntityFolderId(Entity|ActiveRecord $entity, int $folderId, bool $saveModel): void
	{
		$oldFolderId = self::storedFolderId($entity);
		if ($entity instanceof ActiveRecord) {
			if ($oldFolderId === $folderId) {
				return;
			}
			$entity->setAttribute('files_folder_id', $folderId);
			if ($saveModel && !$entity->getIsNew()) {
				// only the column: saving the model would run its save logic again
				$pk = $entity->primaryKey();
				$condition = is_array($pk) ? $entity->getPk() : [$pk => $entity->getPk()];
				go()->getDbConnection()->update($entity->tableName(), ['files_folder_id' => $folderId], $condition)->execute();
			}
			return;
		}

		$entity->setValues(['filesFolderId' => $folderId], false);
		self::storeFolderId($entity, $oldFolderId ?: null);
	}

	/**
	 * Put the folder of an entity at its path, with the ACL of the entity, and create it when $folder is null. A folder at
	 * that path that belongs to no other entity is taken over.
	 *
	 * @param string[] $parts The path of the folder
	 */
	private static function placeEntityFolder(Entity|ActiveRecord $entity, array $parts, ?FileNode $folder): FileNode
	{
		$name = array_pop($parts);
		$parent = self::ensureFolderSystem($parts);
		$entityTypeId = $entity::entityType()->getId();
		// a new model of the old framework gets its folder while it's saved, before it has an ID
		$entityId = $entity instanceof ActiveRecord
			? ($entity->getIsNew() || !is_scalar($entity->getPk()) ? null : (int) $entity->getPk())
			: (int) $entity->id();
		$aclId = $entity instanceof ActiveRecord ? (int) self::withoutAcl(fn() => $entity->findAclId()) : $entity->filesFolderAclId();
		if (!$aclId) {
			throw new \LogicException(get_class($entity) . " has no ACL for its folder");
		}

		$atPath = self::findChild($parent->id, $name);
		if ($atPath && $atPath->id !== $folder?->id) {
			$taken = !$atPath->isDirectory() || ($atPath->getEntityTypeId() !== null
				&& ($atPath->getEntityTypeId() !== $entityTypeId || ($atPath->getEntityId() !== null && $atPath->getEntityId() !== $entityId)));
			if ($taken) {
				throw new \LogicException("The path of " . get_class($entity) . " " . ($entityId ?? 'new') . " is taken");
			}
			if ($folder) {
				// a folder that was left at the path: its content joins the folder of the entity
				self::moveChildren($atPath, $folder);
				// empty now: a file that another user locked can't be moved
				FileNode::delete(['id' => $atPath->id]);
			} else {
				$folder = $atPath;
			}
		}

		if (!$folder) {
			$folder = new FileNode();
			$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY]);
		}
		$folder->parentId = $parent->id;
		$folder->name = $name;
		$folder->setEntityInternal($entityTypeId, $entityId);
		if (!$folder->getHasOwnAcl() || (int) $folder->findAclId() !== $aclId) {
			$folder->setAclIdInternal($aclId);
		}
		if ($folder->isNew() || $folder->isModified()) {
			self::save($folder);
		}
		return $folder;
	}

	public function checkEntityFolder(Entity|ActiveRecord $entity, bool $repair = false): void
	{
		$folder = self::storedFolder($entity);
		// A model of the old framework with an ACL of its own always has a folder, as in the old module. Its path can't have
		// the ID, because a new model gets the folder before it is inserted. Other entities only get one when it's needed.
		$always = $entity instanceof ActiveRecord && $entity->alwaysCreateFilesFolder();
		if (!$folder && !$always && !$repair) {
			// the path isn't built: it may need what a new entity doesn't have yet
			return;
		}

		$parts = self::entityPath($entity);
		if ($parts === null) {
			return;
		}
		// pick up a folder at the path of the entity, like after a restore of the database without the folder IDs
		if (!$folder && !$always && !self::findFolderByParts($parts)) {
			return;
		}

		$folder = self::placeEntityFolder($entity, $parts, $folder);
		// a model of the old framework is saved with the ID, also in the database check
		self::storeEntityFolderId($entity, (int) $folder->id, !($entity instanceof ActiveRecord));
	}

	public function deleteFolders(array $folderIds): void
	{
		// An ID of 0 or null must never get here: a root folder with ID 0 once wiped all data
		$folderIds = array_values(array_filter($folderIds, fn($id) => !empty($id)));
		if (empty($folderIds)) {
			return;
		}

		$ids = FileNode::find()->selectSingleValue('node.id')->where('node.id', 'IN', $folderIds)
			->andWhere('node.type', '=', FileNode::TYPE_DIRECTORY)->all();
		if ($ids) {
			// what's in them first, deepest first
			$rows = go()->getDbConnection()->select('t.nodeId, MAX(t.depth) AS deepest')->from('files_node_tree', 't')
				->where('t.ancestorId', 'IN', $ids)->groupBy(['t.nodeId'])->orderBy(['deepest' => 'DESC'])->all();
			$subtree = array_column($rows, 'nodeId');
			if (!FileNode::deleteInternal(['id' => $subtree])) {
				throw new \Exception("Could not delete folders " . implode(', ', $ids));
			}
		}
	}

	public function getFile(int $fileId): FileInfo
	{
		return self::fileInfo($this->findFile($fileId, Acl::LEVEL_READ));
	}

	public function getFolder(int $folderId): FolderInfo
	{
		return self::folderInfo($this->findFolder($folderId, Acl::LEVEL_READ));
	}

	/**
	 * The path of a node by its names from the top. It doesn't check permissions.
	 */
	public static function pathOf(FileNode $node): string
	{
		$names = go()->getDbConnection()->selectSingleValue('n.name')->from('files_node_tree', 't')
			->join('files_node', 'n', 'n.id = t.ancestorId')
			->where('t.nodeId', '=', $node->id)->orderBy(['t.depth' => 'DESC'])->all();
		return implode('/', $names);
	}

	public function findFileByPath(string $path): FileInfo
	{
		$parts = $path === '' ? null : self::pathParts($path);
		$name = $parts === null ? null : array_pop($parts);
		$folder = $parts ? self::findFolderByParts($parts) : null;
		$file = $folder && $name !== null ? self::findChild($folder->id, $name, FileNode::TYPE_FILE) : null;
		if (!$file) {
			throw new NotFound("File not found");
		}
		$this->check($file, Acl::LEVEL_READ);

		return self::fileInfo($file);
	}

	public function path(int $fileId): string
	{
		return self::pathOf($this->findFile($fileId, Acl::LEVEL_READ));
	}

	public function findFolderByPath(string $path): FolderInfo
	{
		$parts = $path === '' ? null : self::pathParts($path);
		$folder = $parts === null ? null : self::findFolderByParts($parts);
		if (!$folder) {
			throw new NotFound("Folder not found");
		}
		$this->check($folder, Acl::LEVEL_READ);

		return self::folderInfo($folder);
	}

	public function folderPath(int $folderId): string
	{
		return self::pathOf($this->findFolder($folderId, Acl::LEVEL_READ));
	}

	public function ensureFolder(string $path, ?int $aclId = null): FolderInfo
	{
		$parts = self::pathParts($path);
		if ($parts === null) {
			throw new \InvalidArgumentException("Invalid path");
		}
		if ($aclId !== null && $this->checkPermissions) {
			throw new \LogicException("Only the system may give a folder an ACL");
		}

		$folder = self::findFolderByParts($parts);
		if ($folder) {
			$this->check($folder, Acl::LEVEL_READ);
		} else if (!$this->checkPermissions) {
			$folder = self::ensureFolderSystem($parts);
		} else {
			// as the user: create permission on the deepest folder that exists
			$parent = null;
			$missing = $parts;
			while ($missing && ($child = self::findChild($parent?->id, $missing[0], FileNode::TYPE_DIRECTORY))) {
				$parent = $child;
				array_shift($missing);
			}
			if (!$parent) {
				throw new Forbidden();
			}
			$this->check($parent, Acl::LEVEL_CREATE);
			$folder = $parent;
			foreach ($missing as $name) {
				$folder = self::newFolder($folder->id, $name);
			}
		}

		if ($aclId !== null && (int) $folder->findAclId() !== $aclId) {
			$folder->setAclIdInternal($aclId);
			self::save($folder);
		}

		return self::folderInfo($folder);
	}

	public function isEmpty(int $folderId): bool
	{
		return !$this->findFolder($folderId, Acl::LEVEL_READ)->hasChildren();
	}

	public function syncFolder(int $folderId): void
	{
		// nothing on disk to pick up
		$this->findFolder($folderId, Acl::LEVEL_READ);
	}

	public function contents(int $fileId): string
	{
		return $this->blobOfNode($this->findFile($fileId, Acl::LEVEL_READ))->getFile()->getContents();
	}

	private function blobOfNode(FileNode $file): Blob
	{
		$blob = $file->blobId === null ? null : Blob::findById($file->blobId);
		if (!$blob) {
			throw new NotFound("The content of file " . $file->id . " is missing");
		}
		return $blob;
	}

	public function listFiles(int $folderId): array
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);
		$files = FileNode::find()->where('node.parentId', '=', $folder->id)->andWhere('node.type', '=', FileNode::TYPE_FILE)
			->orderBy(['node.name' => 'ASC'])->all();
		return array_map(fn(FileNode $f) => self::fileInfo($f), $files);
	}

	public function blob(int $fileId): Blob
	{
		$blob = $this->blobOfNode($this->findFile($fileId, Acl::LEVEL_READ));
		if ($this->checkPermissions) {
			$blob->grantCurrentUser();
		}
		return $blob;
	}

	public function shareUrl(int $fileId, DateTime $expiresAt): string
	{
		$link = new FileShareLink();
		$link->nodeId = (string) $this->findFile($fileId, Acl::LEVEL_WRITE)->id;
		$link->expiresAt = $expiresAt;
		if (!$link->save()) {
			throw new SaveException($link);
		}
		return $link->getUrl();
	}

	public function add(int $folderId, Blob|string|File $content, string $name, OnExists $onExists = OnExists::Rename): FileInfo
	{
		if (!FileNode::isValidName($name)) {
			throw new \InvalidArgumentException("Invalid file name");
		}
		$folder = $this->findFolder($folderId, Acl::LEVEL_CREATE);

		$existing = $onExists === OnExists::Rename ? null : self::findChild($folder->id, $name);
		if ($existing && ($onExists === OnExists::Fail || $existing->isDirectory())) {
			if ($this->checkPermissions && !$existing->getMyRights()['mayRead']) {
				throw new Forbidden();
			}
			throw new FileExists($name);
		}
		if ($existing) {
			$this->check($folder, Acl::LEVEL_WRITE);
			return $this->replaceNode($existing, $content, null);
		}

		$blob = self::blobOf($content, $name);
		if ($this->checkPermissions && !$this->checkQuota((int) $blob->size)) {
			throw new QuotaExceeded();
		}
		$file = new FileNode();
		$file->setValues([
			'@type' => FileNode::TYPE_FILE,
			'parentId' => $folder->id,
			'name' => $name,
			'blobId' => $blob->id,
			'mediaType' => self::mediaTypeOf($name, $blob),
		]);
		$file->setOnExists(FileNode::ON_EXISTS_RENAME);
		self::save($file);

		return self::fileInfo(FileNode::findById($file->id));
	}

	private function replaceNode(FileNode $file, Blob|string|File $content, ?string $lockId): FileInfo
	{
		if ($file->isLockedFor($lockId)) {
			throw new FileLocked($file->name);
		}
		$blob = self::blobOf($content, $file->name);
		if (!$file->replaceContent($blob->id, null, null, $lockId)) {
			throw new \Exception("Could not replace file " . $file->id);
		}
		return self::fileInfo(FileNode::findById($file->id));
	}

	public function replace(int $fileId, Blob|string|File $content, ?string $lockId = null): FileInfo
	{
		return $this->replaceNode($this->findFile($fileId, Acl::LEVEL_WRITE), $content, $lockId);
	}

	public function permissionLevel(int $fileId): int
	{
		return $this->levelOf($this->findFile($fileId, 0));
	}

	public function folderPermissionLevel(int $folderId): int
	{
		return $this->levelOf($this->findFolder($folderId, 0));
	}

	public function findFileInFolder(int $folderId, string $name): ?FileInfo
	{
		$folder = $this->findFolder($folderId, Acl::LEVEL_READ);
		$file = $name === '' ? null : self::findChild($folder->id, $name, FileNode::TYPE_FILE);

		return $file ? self::fileInfo($file) : null;
	}

	public function output(int $fileId): void
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$blob = $this->blobOfNode($file);
		// the download event and history, as for a download over HTTP
		if (!NodeContent::beforeDownload($file, 'GET', null)) {
			throw new Forbidden();
		}
		$handle = fopen($blob->getFile()->getPath(), 'rb');
		if ($handle === false) {
			throw new \Exception("Could not read file " . $file->id);
		}
		try {
			fpassthru($handle);
		} finally {
			fclose($handle);
		}
	}

	public function lock(int $fileId, string $lockId, ?string $oldLockId = null, ?int $userId = null): FileInfo
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$file->lock($lockId, $oldLockId, $userId);

		return self::fileInfo($file);
	}

	public function unlock(int $fileId, string $lockId): FileInfo
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		$file->unlock($lockId);

		return self::fileInfo($file);
	}

	public function rename(int $fileId, string $name, ?string $lockId = null): FileInfo
	{
		if (!FileNode::isValidName($name)) {
			throw new \InvalidArgumentException("Invalid file name");
		}
		$file = $this->findFile($fileId, Acl::LEVEL_WRITE);
		if ($file->isLockedFor($lockId)) {
			throw new FileLocked($file->name);
		}
		if ($file->name !== $name) {
			$file->name = $name;
			$file->useLock($lockId);
			self::save($file);
		}

		return self::fileInfo(FileNode::findById($file->id));
	}

	public function delete(int $fileId, ?string $lockId = null): void
	{
		$file = $this->findFile($fileId, Acl::LEVEL_READ);
		if ($file->isLockedFor($lockId)) {
			throw new FileLocked($file->name);
		}
		if ($this->checkPermissions) {
			// in the folder of a contact, project and such, write permission is enough to delete, as in the old module
			$file->moveToTrash($lockId);
		} else {
			$file->moveToTrashInternal($lockId);
		}
	}

	/**
	 * Move what's in one folder into another, with a number for names that are there already
	 */
	private static function moveChildren(FileNode $from, FileNode $to): void
	{
		foreach (FileNode::find()->where('node.parentId', '=', $from->id)->orderBy(['node.name' => 'ASC'])->all() as $child) {
			/** @var FileNode $child */
			$child->parentId = $to->id;
			$child->setOnExists(FileNode::ON_EXISTS_RENAME);
			self::save($child);
		}
	}

	public function moveContents(int $fromFolderId, int $toFolderId): void
	{
		$from = $this->findFolder($fromFolderId, Acl::LEVEL_READ);
		if ($this->checkPermissions && !$from->getMyRights()['mayDelete']) {
			throw new Forbidden();
		}
		$to = $this->findFolder($toFolderId, Acl::LEVEL_CREATE);

		go()->getDbConnection()->beginTransaction();
		try {
			self::moveChildren($from, $to);
			go()->getDbConnection()->commit();
		} catch (\Throwable $e) {
			go()->getDbConnection()->rollBack();
			throw $e;
		}
	}

	public function copyContents(int $fromFolderId, int $toFolderId): void
	{
		$from = $this->findFolder($fromFolderId, Acl::LEVEL_READ);
		$to = $this->findFolder($toFolderId, Acl::LEVEL_CREATE);
		if ($to->id === $from->id || $from->isAncestorOf($to->id)) {
			throw new \InvalidArgumentException("A folder can't be copied into itself");
		}

		go()->getDbConnection()->beginTransaction();
		try {
			self::copyChildren($from, $to);
			go()->getDbConnection()->commit();
		} catch (\Throwable $e) {
			go()->getDbConnection()->rollBack();
			throw $e;
		}
	}

	/**
	 * Copy what's in one folder into another. Folders with a name that's there merge, files get a number. A copy has the
	 * same content, which is stored once.
	 */
	private static function copyChildren(FileNode $from, FileNode $to): void
	{
		foreach (FileNode::find()->where('node.parentId', '=', $from->id)->orderBy(['node.name' => 'ASC'])->all() as $child) {
			/** @var FileNode $child */
			if ($child->isDirectory()) {
				$existing = self::findChild($to->id, $child->name, FileNode::TYPE_DIRECTORY);
				self::copyChildren($child, $existing ?? self::newFolderLike($child, $to));
				continue;
			}
			$copy = new FileNode();
			$copy->setValues([
				'@type' => FileNode::TYPE_FILE,
				'parentId' => $to->id,
				'name' => $child->name,
				'blobId' => $child->blobId,
				'mediaType' => $child->mediaType,
				'comment' => $child->comment,
			]);
			$copy->setOnExists(FileNode::ON_EXISTS_RENAME);
			self::save($copy);
		}
	}

	private static function newFolderLike(FileNode $folder, FileNode $parent): FileNode
	{
		$copy = new FileNode();
		$copy->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $folder->name, 'parentId' => $parent->id, 'comment' => $folder->comment]);
		$copy->setOnExists(FileNode::ON_EXISTS_RENAME);
		self::save($copy);
		return $copy;
	}

	public function usage(int $userId): int
	{
		return FileNode::usage($userId);
	}

	public function checkQuota(int $bytes): bool
	{
		$userId = go()->getUserId();
		return FileNode::hasRoomFor($userId ? (int) $userId : null, $bytes);
	}

	public function moveHomeFolder(string $oldHomeDir, string $newHomeDir): void
	{
		$oldParts = self::pathParts($oldHomeDir);
		$folder = $oldParts === null ? null : self::findFolderByParts($oldParts);
		if (!$folder) {
			return;
		}
		$newParts = self::pathParts($newHomeDir);
		if ($newParts === null || count($newParts) < 2) {
			throw new \InvalidArgumentException("Invalid home directory. It must be in a parent directory like users/username");
		}
		$name = array_pop($newParts);
		$parent = self::ensureFolderSystem($newParts);

		$folder->parentId = $parent->id;
		$folder->name = $name;
		self::save($folder);
	}

	/**
	 * The home directory of a user as names, null when the user doesn't exist
	 *
	 * @return string[]|null
	 */
	private static function homeParts(int $userId): ?array
	{
		$homeDir = go()->getDbConnection()->selectSingleValue('homeDir')->from('core_user')->where('id', '=', $userId)->single();
		if ($homeDir === null || $homeDir === false) {
			return null;
		}
		$parts = self::pathParts((string) $homeDir);
		if ($parts === null || count($parts) < 2) {
			throw new \InvalidArgumentException("Invalid home directory " . $homeDir . ". It must be in a parent directory like users/username");
		}
		return $parts;
	}

	/**
	 * The home folder of a user is private: it has its own ACL, owned by the user, and counts for the user's quota. A
	 * folder that's already there, like one that was migrated, keeps its own ACL.
	 */
	public function homeFolder(int $userId): FolderInfo
	{
		$this->checkHomeFolderAccess($userId);
		$parts = self::homeParts($userId);
		if ($parts === null) {
			throw new NotFound("User " . $userId . " not found");
		}
		$name = array_pop($parts);
		$parent = self::ensureFolderSystem($parts);
		$folder = self::findChild($parent->id, $name, FileNode::TYPE_DIRECTORY);

		if (!$folder) {
			$folder = new FileNode();
			$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parent->id]);
			$folder->createdBy = (string) $userId;
		}
		if (!$folder->getHasOwnAcl()) {
			// not a copy of the parent's, as FileNode makes one: only the user, who owns it and so may manage it
			$acl = new Acl();
			$acl->usedIn = 'files_node.aclId';
			$acl->entityTypeId = FileNode::entityType()->getId();
			$acl->ownedBy = $userId;
			if (!$acl->save()) {
				throw new SaveException($acl);
			}
			$folder->setAclIdInternal($acl->id);
		}
		$folder->setRoleInternal(FileNode::ROLE_HOME);
		$folder->setQuotaUserIdInternal($userId);
		if ($folder->isNew() || $folder->isModified()) {
			self::save($folder);
		}
		return self::folderInfo($folder);
	}

	public function userCreated(int $userId): void
	{
		$this->homeFolder($userId);
	}

	public function userDeleted(int $userId): void
	{
		$parts = self::homeParts($userId);
		$folder = $parts === null ? null : self::findFolderByParts($parts);
		if (!$folder) {
			return;
		}
		// for good, also what other users locked in it
		FileNode::deleteInternal(['id' => $folder->id]);
	}
}
