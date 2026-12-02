<?php

namespace GO\Files\Mcp;

use GO\Files\Model\Folder;
use go\core\exception\Forbidden;
use go\core\orm\Entity;
use go\core\orm\EntityType;
use go\modules\business\mcp\tool\ToolError;

/**
 * The files folder of an item, like a project or contact
 *
 * Uses the same permission check as the web client, see {@see Folder::findForEntityWithPermission()}. A missing folder
 * is only created when files are picked with write access, because that saves the item.
 */
class EntityFolder extends FilesTool
{
	public function getName(): string
	{
		return 'files_entity_folder';
	}

	public function getTitle(): string
	{
		return 'Folder of an item';
	}

	public function getDescription(): string
	{
		return 'Get the files folder of an item, like a project, contact or support ticket, by its entity name and ID. '
			. 'Then list it with files_list. The folder is created when it doesn\'t exist yet and you may change files.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'entity' => ['type' => 'string', 'description' => 'Entity name, like "Project3" or "Contact"'],
				'entityId' => ['type' => 'string', 'description' => 'ID of the item']
			],
			'required' => ['entity', 'entityId'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$this->checkKey();

		$name = $arguments['entity'] ?? null;
		$entityType = is_string($name) && EntityType::existsByName($name) ? EntityType::findByName($name) : null;
		$cls = $entityType?->getClassName();
		if (!$cls || !is_a($cls, Entity::class, true) || !$cls::getMapping()->getColumn('filesFolderId')) {
			throw new ToolError('"entity" must be the name of an entity that has files, like "Project3" or "Contact"');
		}

		$id = $arguments['entityId'] ?? null;
		if (!is_scalar($id) || !ctype_digit((string) $id)) {
			throw new ToolError('"entityId" must be the ID of an item');
		}
		$entity = $cls::findById($id);
		if (!$entity) {
			throw new ToolError($name . ' ' . $id . ' wasn\'t found');
		}

		$item = $this->key->findItem(Folder::entityType()->getId(), FilesToolProvider::ALL);
		try {
			$folder = Folder::model()->findForEntityWithPermission($entity, $item->mayWrite);
		} catch (Forbidden $e) {
			throw new ToolError($entity->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ)
				? 'You don\'t have permission to create the folder of ' . $name . ' ' . $id
				: $name . ' ' . $id . ' wasn\'t found');
		} catch (\Exception $e) {
			throw new ToolError('Could not get the folder of ' . $name . ' ' . $id . ': ' . $e->getMessage());
		}

		if (!$folder) {
			return ['folder' => null, 'message' => $name . ' ' . $id . ' has no folder yet. It can only be created by a key that may change files.'];
		}

		return ['folder' => self::folderToArray($folder)];
	}
}
