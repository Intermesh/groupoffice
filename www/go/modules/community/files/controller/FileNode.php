<?php

namespace go\modules\community\files\controller;

use go\core\jmap\Entity;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\EntityController;
use go\core\jmap\SetError;
use go\core\util\ArrayObject;
use go\modules\community\files\jmap\AlreadyExists;
use go\modules\community\files\model;
use go\modules\community\files\navigation\Navigation;
use go\modules\community\files\service\FileExists;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FileNodeFilesService;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\QuotaExceeded;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\orm\EntityType;
use go\core\orm\exception\SaveException;
use GO\Base\Db\ActiveRecord;


/**
 * The JMAP methods of folders and files (JMAP FileNode)
 *
 * Reading needs read permission on the ACL of the node. Creating a node needs write permission on the folder, at the
 * top level admin rights. Renaming needs write permission, moving delete permission on the node and write permission on
 * the new folder, destroying delete permission, changing the ACL manage permission. Folders with a role and folders of
 * entities can't be renamed, moved or destroyed through the API.
 *
 * @extends EntityController<model\FileNode>
 * @link https://datatracker.ietf.org/doc/draft-ietf-jmap-filenode/
 */
class FileNode extends EntityController
{
	/**
	 * The onDestroyRemoveChildren argument of the running FileNode/set
	 */
	private bool $removeChildren = false;

	protected function entityClass(): string
	{
		return model\FileNode::class;
	}

	/**
	 * Handles FileNode/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles FileNode/get. "@type" is always returned.
	 */
	public function get(array $params): ArrayObject
	{
		if (!empty($params['properties'])) {
			$params['properties'] = array_values(array_unique(array_merge(['type'],
				array_map(fn($p) => $p === '@type' ? 'type' : $p, $params['properties']))));
		}
		return $this->defaultGet($params);
	}

	/**
	 * Handles FileNode/set, with the arguments onDestroyRemoveChildren and onExists (null, "replace" or "rename"). Names
	 * are compared octet by octet, so compareCaseInsensitively can't be true.
	 */
	public function set(array $params): ArrayObject
	{
		$onExists = $params['onExists'] ?? null;
		if (!in_array($onExists, [null, model\FileNode::ON_EXISTS_REPLACE, model\FileNode::ON_EXISTS_RENAME], true)) {
			throw new InvalidArguments("onExists must be null, \"replace\" or \"rename\"");
		}
		if (!empty($params['compareCaseInsensitively'])) {
			throw new InvalidArguments("Names are case sensitive on this server");
		}
		$this->removeChildren = !empty($params['onDestroyRemoveChildren']);
		// an update that renames or moves a node keeps it from being replaced, also when the update fails
		$moved = [];
		foreach ($params['update'] ?? [] as $id => $patch) {
			if (is_array($patch) && (array_key_exists('name', $patch) || array_key_exists('parentId', $patch))) {
				$moved[] = (string) $id;
			}
		}
		unset($params['onDestroyRemoveChildren'], $params['onExists'], $params['compareCaseInsensitively']);

		model\FileNode::$requestOnExists = $onExists;
		model\FileNode::$requestRemoveChildren = $this->removeChildren;
		model\FileNode::$movedInRequest = $moved;
		model\FileNode::$destroyedByReplace = [];
		try {
			$result = $this->defaultSet($params);
			$destroyed = model\FileNode::$destroyedByReplace;
		} finally {
			$this->removeChildren = false;
			model\FileNode::$requestOnExists = null;
			model\FileNode::$requestRemoveChildren = false;
			model\FileNode::$movedInRequest = [];
			model\FileNode::$destroyedByReplace = [];
		}
		if ($destroyed) {
			$result['destroyed'] = array_values(array_unique(array_merge($result['destroyed'] ?? [], $destroyed)));
		}

		// a name that a sibling has gets the errors of JMAP FileNode
		foreach (['notCreated', 'notUpdated'] as $key) {
			foreach ($result[$key] ?? [] as $setId => $error) {
				$exists = $error->validationErrors[model\FileNode::EXISTS_ERROR] ?? null;
				if ($exists !== null) {
					$result[$key][$setId] = $exists['setError'] === 'alreadyExists'
						? new AlreadyExists($exists['description'], $exists['existingId'])
						: new SetError($exists['setError'], $exists['description']);
				}
			}
		}

		// content that doesn't fit gets the error of RFC 8620
		foreach (['notCreated', 'notUpdated'] as $key) {
			foreach ($result[$key] ?? [] as $error) {
				if (isset($error->validationErrors[model\FileNode::QUOTA_ERROR])) {
					$error->type = 'overQuota';
					$error->description = $error->validationErrors[model\FileNode::QUOTA_ERROR]['description'] ?? null;
				}
			}
		}
		return $result;
	}

	/**
	 * Move nodes from the trash back to where they came from, as GroupOffice extension of JMAP FileNode
	 *
	 * Takes "ids", the nodes in the trash, and returns "restored" with their IDs and "notRestored" with a SetError by ID:
	 * "notFound", "forbidden", or "alreadyExists" with "existingId" when the folder has a node with the name already. With
	 * "onExists" set to "rename" the restored node gets a number in its name instead.
	 *
	 * @apiParam string[] ids Required. IDs of nodes in the trash
	 * @apiParam string|null onExists "rename" to add a number to a name that's taken. Default null, which gives "alreadyExists".
	 * @apiResponse {restored: string[], notRestored: object|null} The IDs that were restored, and a SetError by ID for the others
	 * @apiPermission Checked in FileNode::restore(): read permission on the node, and permission to add to the folder it goes back to
	 */
	public function restore(array $params): ArrayObject
	{
		$rename = self::isRename($params);
		$result = new ArrayObject(['restored' => [], 'notRestored' => null]);
		foreach ($params['ids'] ?? [] as $id) {
			$id = (string) $id;
			/** @var model\FileNode|null $node */
			$node = $this->getEntity($id);
			if (!$node || !$node->findTrashRecord()) {
				$result['notRestored'][$id] = new SetError('notFound', go()->t("Item not found"));
				continue;
			}
			try {
				$node->restore($rename);
				$result['restored'][] = $id;
			} catch (FileExists $e) {
				// only who may see it learns that it's there
				$sibling = $node->findSibling($node->name);
				$result['notRestored'][$id] = $sibling !== null && model\FileNode::findById($sibling)?->getMyRights()['mayRead']
					? new AlreadyExists($e->getMessage(), $sibling)
					: new SetError('forbidden', go()->t("Permission denied"));
			} catch (\go\core\exception\Forbidden) {
				$result['notRestored'][$id] = new SetError('forbidden', go()->t("Permission denied"));
			} catch (FileLocked $e) {
				$result['notRestored'][$id] = new SetError('forbidden', $e->getMessage());
			}
		}
		return $result;
	}

	/**
	 * Copy files and folders, as GroupOffice extension of JMAP FileNode
	 *
	 * GroupOffice has one account, so this copies within it. "create" has for each creation ID the "id" of the node to
	 * copy, the "parentId" of the folder it goes to, null for the top level, and optionally a new "name". A folder is
	 * copied with what's in it that the user may read. The copies get the permissions of the folder they go to.
	 *
	 * Returns "created" with the "id" and "name" of each copy, and "notCreated" with a SetError: "notFound", "forbidden",
	 * "overQuota", "invalidProperties", or "alreadyExists" with "existingId" when the folder has a node with the name
	 * already. With "onExists" set to "rename" the copy gets a number in its name instead.
	 *
	 * @apiParam object create Required. {id: string, parentId: string|null, name: string|null} by creation ID
	 * @apiParam string|null onExists "rename" to add a number to a name that's taken. Default null, which gives "alreadyExists".
	 * @apiResponse {created: object|null, notCreated: object|null} {id: string, name: string} of each copy and a SetError for the others, by creation ID
	 * @apiPermission Checked in FileNode::mayAddChildrenTo(): read permission on the node, and permission to add to the folder it goes to
	 */
	public function copy(array $params): ArrayObject
	{
		$rename = self::isRename($params);
		if (!is_array($params['create'] ?? null)) {
			throw new InvalidArguments("create is required");
		}
		$result = new ArrayObject(['created' => null, 'notCreated' => null]);
		foreach ($params['create'] as $creationId => $args) {
			$error = null;
			if (!is_array($args) || empty($args['id']) || !array_key_exists('parentId', $args)) {
				throw new InvalidArguments("id and parentId are required");
			}
			$parentId = $args['parentId'] === null ? null : (string) $args['parentId'];
			$name = isset($args['name']) ? (string) $args['name'] : null;
			/** @var model\FileNode|null $node */
			$node = $this->getEntity((string) $args['id']);
			if (!$node) {
				$error = new SetError('notFound', go()->t("Item not found"));
			} else if ($node->getRole() === model\FileNode::ROLE_TRASH || !model\FileNode::mayAddChildrenTo($parentId)) {
				$error = new SetError('forbidden', go()->t("Permission denied"));
			} else if ($name !== null && !model\FileNode::isValidName($name)) {
				$error = new SetError('invalidProperties', go()->t("This name can't be used for a file or folder", "community", "files"), ['name']);
			} else {
				try {
					$copy = $node->copyTo($parentId, $name, $rename);
					$result['created'][$creationId] = ['id' => $copy->id, 'name' => $copy->name];
				} catch (FileExists $e) {
					$error = $this->existsError($e, $parentId, $name ?? $node->name);
				} catch (QuotaExceeded $e) {
					$error = new SetError('overQuota', $e->getMessage());
				} catch (\InvalidArgumentException $e) {
					$error = new SetError('invalidProperties', $e->getMessage(), ['parentId']);
				} catch (SaveException $e) {
					$error = new SetError('invalidProperties', $e->getMessage());
				}
			}
			if ($error !== null) {
				$result['notCreated'][$creationId] = $error;
			}
		}
		return $result;
	}

	/**
	 * Whether the onExists argument is "rename", the only value that a restore and a copy know
	 */
	private static function isRename(array $params): bool
	{
		$onExists = $params['onExists'] ?? null;
		if ($onExists !== null && $onExists !== model\FileNode::ON_EXISTS_RENAME) {
			throw new InvalidArguments('onExists must be null or "rename"');
		}
		return $onExists !== null;
	}

	/**
	 * The error of a name that's taken in a folder. Only who may see the node that has it learns that it's there.
	 */
	private function existsError(FileExists $e, ?string $parentId, string $name): SetError
	{
		$sibling = model\FileNode::findIdByName($parentId, $name);
		return $sibling !== null && model\FileNode::findById($sibling)?->getMyRights()['mayRead']
			? new AlreadyExists($e->getMessage(), $sibling)
			: new SetError('forbidden', go()->t("Permission denied"));
	}

	/**
	 * The navigation that modules add, like projects by book and year, as GroupOffice extension of JMAP FileNode
	 *
	 * Takes "id", the item to open, or null for the roots. Returns "list" with the items in it: "id", "name",
	 * "hasChildren", and for a leaf the "entity" and "entityId" it stands for and its "folderId", which is null while the
	 * entity has no folder. An item the user may not see gives a "notFound" error.
	 *
	 * @apiParam string|null id The item to open, null for the roots
	 * @apiResponse {list: {id: string, name: string, hasChildren: bool, folderId: string|null, entity: string|null, entityId: string|null}[]} What's in the item
	 * @apiPermission Checked in NavigationProvider::children(): only entities the user may read, and folders they may read
	 * @apiReadOnly
	 */
	public function navigation(array $params): ArrayObject
	{
		$id = isset($params['id']) ? (string) $params['id'] : null;
		$list = Navigation::children($id);
		if ($list === null) {
			throw new \go\core\exception\NotFound();
		}
		return new ArrayObject(['list' => $list]);
	}

	/**
	 * Which folders have folders in them, for the arrows in a tree, as GroupOffice extension of JMAP FileNode
	 *
	 * It's no property of a folder: a client would keep the old value when someone adds or shares a folder in it.
	 *
	 * @apiParam string[] ids Required. The IDs of folders
	 * @apiResponse {ids: string[]} Those with a folder in them that the user may read
	 * @apiPermission Checked in FileNode::findWithSubfolders(): only counts folders that the user may read, in folders that they may read
	 * @apiReadOnly
	 */
	public function withSubfolders(array $params): ArrayObject
	{
		$ids = $params['ids'] ?? null;
		if (!is_array($ids) || array_filter($ids, fn($id) => !is_scalar($id) || !ctype_digit((string) $id))) {
			throw new InvalidArguments("ids must be a list of IDs");
		}
		return new ArrayObject(['ids' => model\FileNode::findWithSubfolders($ids)]);
	}

	/**
	 * The folder of an entity, like a project or a contact, as GroupOffice extension of JMAP FileNode
	 *
	 * Takes "entity", the name of the entity type as in FileNode/navigation, "entityId" and "create", default true.
	 * Returns "folderId", null when the entity has no folder and "create" is false. An entity that the user may not read
	 * gives "notFound"; creating the folder needs write permission on the entity, otherwise it gives "forbidden".
	 *
	 * @apiParam string entity Required. The name of the entity type, like "Project3"
	 * @apiParam string entityId Required. The ID of the entity
	 * @apiParam bool create Make the folder when the entity has none. Default true.
	 * @apiResponse {folderId: string|null} The ID of the folder
	 * @apiPermission Checked in FileNodeFilesService::entityFolder(): read permission on the entity, and write permission to create the folder
	 */
	public function entityFolder(array $params): ArrayObject
	{
		$service = FilesService::get();
		if (!$service instanceof FileNodeFilesService) {
			throw new \LogicException("The new files module isn't in use yet");
		}
		if (empty($params['entity']) || !isset($params['entityId'])) {
			throw new InvalidArguments("entity and entityId are required");
		}
		// the classes of a module that isn't available may not load
		$type = EntityType::existsByName((string) $params['entity']) ? EntityType::findByName((string) $params['entity']) : null;
		$cls = $type && $type->getModule()->isAvailable() ? $type->getClassName() : null;
		if ($cls !== null && is_a($cls, Entity::class, true) && $cls::getMapping()->getColumn('filesFolderId')) {
			$entity = $cls::findById($params['entityId']);
		} else if ($cls !== null && is_a($cls, ActiveRecord::class, true) && $cls::model()->hasFiles()) {
			$entity = $cls::model()->findByPk($params['entityId'], false, true);
		} else {
			throw new InvalidArguments("The entity " . $params['entity'] . " has no folders");
		}
		if (!$entity) {
			throw new NotFound();
		}

		try {
			$folder = $service->entityFolder($entity, false);
		} catch (Forbidden) {
			// only who may read the entity learns that it's there
			throw new NotFound();
		}
		if (!$folder && ($params['create'] ?? true)) {
			$folder = $service->entityFolder($entity);
		}
		return new ArrayObject(['folderId' => $folder ? (string) $folder->id : null]);
	}

	/**
	 * The full path of a file or folder, like "users/john/report.pdf", as GroupOffice extension of JMAP FileNode
	 *
	 * Takes "id". The path also has the names of the folders above it that the user may not read. A node that the user
	 * may not read gives "notFound".
	 *
	 * @apiParam string id Required. The ID of the file or folder
	 * @apiResponse {path: string} The names from the top level, separated by "/"
	 * @apiPermission Read permission on the file or folder
	 * @apiReadOnly
	 */
	public function path(array $params): ArrayObject
	{
		if (!isset($params['id']) || !is_scalar($params['id'])) {
			throw new InvalidArguments("id is required");
		}
		$node = $this->getEntity((string) $params['id']);
		if (!$node) {
			throw new NotFound();
		}
		return new ArrayObject(['path' => FileNodeFilesService::pathOf($node)]);
	}

	/**
	 * The home folder of a user, as GroupOffice extension of JMAP FileNode
	 *
	 * Takes "userId", default the current user. Returns "folderId" of the home folder, which is made when it's missing.
	 * Only administrators may ask for the home folder of another user; others get "forbidden".
	 *
	 * @apiParam string|null userId The user, the current user by default
	 * @apiResponse {folderId: string} The ID of the home folder
	 * @apiPermission Checked in FilesService::checkHomeFolderAccess(): the user themselves or an administrator
	 */
	public function homeFolder(array $params): ArrayObject
	{
		$service = FilesService::get();
		if (!$service instanceof FileNodeFilesService) {
			throw new \LogicException("The new files module isn't in use yet");
		}
		$userId = isset($params['userId']) ? (int) $params['userId'] : (int) go()->getUserId();
		return new ArrayObject(['folderId' => (string) $service->homeFolder($userId)->id]);
	}

	/**
	 * The trash folder, as GroupOffice extension of JMAP FileNode
	 *
	 * Returns "folderId" of the trash, which is made when it's missing. A client deletes a node by setting its "parentId" to
	 * this folder with FileNode/set; "destroy" deletes it for good.
	 *
	 * @apiResponse {folderId: string} The ID of the trash folder
	 * @apiPermission Module access: everyone may read the trash folder, but only sees the nodes in it that they had access to. Moving a node there is checked in FileNode/set
	 */
	public function trashFolder(array $params): ArrayObject
	{
		return new ArrayObject(['folderId' => (string) model\FileNode::trash()->id]);
	}

	/**
	 * Handles FileNode/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * A new node needs write permission on its folder
	 */
	protected function canCreate(Entity $entity): bool
	{
		/** @var model\FileNode $entity */
		return model\FileNode::mayAddChildrenTo($entity->parentId);
	}

	protected function canUpdate(Entity $entity): bool
	{
		/** @var model\FileNode $entity */
		if ($entity->isProtected() && $entity->isModified(['name', 'parentId'])) {
			return false;
		}

		if (!parent::canUpdate($entity)) {
			return false;
		}

		if ($entity->isModified(['parentId']) && $entity->parentId !== null && (string) $entity->parentId === model\FileNode::findTrashId()) {
			// moving to the trash is deleting: nobody adds to the trash folder itself
			return $entity->mayMoveToTrash();
		}

		if ($entity->isModified(['parentId'])) {
			// moving takes the node out of its folder, so it needs delete permission
			return $entity->getMyRights()['mayDelete'] && model\FileNode::mayAddChildrenTo($entity->parentId);
		}

		return true;
	}

	protected function canDestroy(Entity $entity): bool
	{
		/** @var model\FileNode $entity */
		return !$entity->isProtected() && $entity->getMyRights()['mayDelete'];
	}

	/**
	 * Destroying a folder with nodes in it needs onDestroyRemoveChildren, unless they're destroyed in the same call. The
	 * subtree may not hold a protected folder, and the user needs delete permission on all of it.
	 */
	protected function destroyEntities(array $destroy, ArrayObject $result)
	{
		$allowed = [];
		foreach ($destroy as $id) {
			/** @var model\FileNode|null $node */
			$node = $this->getEntity($id);
			if (!$node) {
				continue;
			}

			if ($node->hasChildren() && !$this->removeChildren && $this->hasChildrenOutside($node, $destroy)) {
				$result['notDestroyed'][$id] = new SetError('nodeHasChildren', go()->t("The folder isn't empty", "community", "files"));
				continue;
			}

			if ($node->hasChildren() && !$node->subtreeMayBeDeleted()) {
				$result['notDestroyed'][$id] = new SetError('forbidden', go()->t("Permission denied"));
				continue;
			}

			// an admin may delete what another user locked, as in the old module
			$locked = go()->getAuthState()->isAdmin() ? null : model\FileNode::findLockedIn([(int) $id]);
			if ($locked !== null) {
				$result['notDestroyed'][$id] = new SetError('forbidden', (new FileLocked($locked))->getMessage());
				continue;
			}

			$allowed[] = $id;
		}

		$notFound = array_diff($destroy, $allowed, array_keys($result['notDestroyed'] ?? []));
		parent::destroyEntities(array_merge($allowed, array_values($notFound)), $result);
	}

	private function hasChildrenOutside(model\FileNode $node, array $destroy): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('files_node')
			->where('parentId', '=', $node->id)
			->andWhere('id', 'NOT IN', array_map('intval', $destroy))
			->single();
	}
}
