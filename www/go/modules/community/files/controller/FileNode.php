<?php

namespace go\modules\community\files\controller;

use go\core\jmap\Entity;
use go\core\jmap\EntityController;
use go\core\jmap\SetError;
use go\core\util\ArrayObject;
use go\modules\community\files\jmap\AlreadyExists;
use go\modules\community\files\model;
use go\modules\community\files\service\FileExists;
use go\modules\community\files\service\FileLocked;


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
	 * Handles FileNode/set, with the argument onDestroyRemoveChildren
	 */
	public function set(array $params): ArrayObject
	{
		$this->removeChildren = !empty($params['onDestroyRemoveChildren']);
		unset($params['onDestroyRemoveChildren']);
		try {
			$result = $this->defaultSet($params);
		} finally {
			$this->removeChildren = false;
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
	 * "notFound", "forbidden", or "alreadyExists" with "existingId" when the folder has a node with the name already.
	 *
	 * @apiParam string[] ids Required. IDs of nodes in the trash
	 * @apiResponse {restored: string[], notRestored: object|null} The IDs that were restored, and a SetError by ID for the others
	 * @apiPermission Checked in FileNode::restore(): read permission on the node, and permission to add to the folder it goes back to
	 */
	public function restore(array $params): ArrayObject
	{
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
				$node->restore();
				$result['restored'][] = $id;
			} catch (FileExists $e) {
				$result['notRestored'][$id] = new AlreadyExists($e->getMessage(), $node->findSibling($node->name));
			} catch (\go\core\exception\Forbidden) {
				$result['notRestored'][$id] = new SetError('forbidden', go()->t("Permission denied"));
			} catch (FileLocked $e) {
				$result['notRestored'][$id] = new SetError('forbidden', $e->getMessage());
			}
		}
		return $result;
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
