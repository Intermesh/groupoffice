<?php

namespace go\modules\community\files\mcp;

use GO\Base\Db\ActiveRecord;
use go\core\exception\Forbidden;
use go\core\orm\Entity;
use go\core\orm\EntityType;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
use go\modules\community\mcp\tool\ToolError;

/**
 * The files folder of an item, like a project or contact
 *
 * Uses the same permission check as FileNode/entityFolder, see {@see FilesService::entityFolder()}: read permission on
 * the item, and write permission to create its folder. A missing folder is only created when files are picked with
 * write access, because that saves the item.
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
		return 'Get the files folder of an item, like a project, contact or support ticket, by its entity name and ID, '
			. 'as used with jmap_read. Then list it with files_list. The folder is created when it doesn\'t exist yet and you may change files.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'entity' => ['type' => 'string', 'description' => 'Entity name as used with jmap_read, like "Project", "Project3" or "Contact"'],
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
		// the classes of a module that isn't available may not load: a business module is encoded
		$cls = $entityType && $entityType->getModule()->isAvailable() ? $entityType->getClassName() : null;
		$isEntity = $cls && is_a($cls, Entity::class, true) && $cls::getMapping()->getColumn('filesFolderId');
		// Items of legacy modules, like projects2, are ActiveRecord models
		$isLegacy = !$isEntity && $cls && is_a($cls, ActiveRecord::class, true) && $cls::model()->hasFiles();
		if (!$isEntity && !$isLegacy) {
			throw new ToolError('"entity" must be the name of an entity that has files, like "Project", "Project3" or "Contact"');
		}

		$id = $arguments['entityId'] ?? null;
		if (!is_scalar($id) || !ctype_digit((string) $id)) {
			throw new ToolError('"entityId" must be the ID of an item');
		}

		$entity = $isLegacy ? $cls::model()->findByPk($id, false, true) : $cls::findById($id);
		if (!$entity) {
			throw new ToolError($name . ' ' . $id . ' wasn\'t found');
		}

		$service = FilesService::get();
		try {
			$folder = $service->entityFolder($entity, false);
		} catch (Forbidden) {
			// only who may read the item learns that it's there
			throw new ToolError($name . ' ' . $id . ' wasn\'t found');
		} catch (\Exception $e) {
			throw new ToolError('Could not get the folder of ' . $name . ' ' . $id . ': ' . $e->getMessage());
		}
		if (!$folder && $this->mayWrite()) {
			try {
				$folder = $service->entityFolder($entity);
			} catch (Forbidden) {
				throw new ToolError('You don\'t have permission to create the folder of ' . $name . ' ' . $id);
			} catch (\Exception $e) {
				throw new ToolError('Could not create the folder of ' . $name . ' ' . $id . ': ' . $e->getMessage());
			}
		}

		if (!$folder) {
			return ['folder' => null, 'message' => $name . ' ' . $id . ' has no folder yet. It can only be created by a key that may change files.'];
		}

		return ['folder' => self::folderToArray(self::folder($folder->id))];
	}
}
