<?php

namespace GO\Files\Mcp;

use GO\Base\Db\ActiveRecord;
use GO\Base\Model\Acl;
use GO\Files\Controller\FolderController;
use GO\Files\Model\Folder;
use go\core\exception\Forbidden;
use go\core\orm\Entity;
use go\core\orm\EntityType;
use go\modules\community\mcp\tool\ToolError;

/**
 * The files folder of an item, like a project or contact
 *
 * Uses the same permission check as the web client, see {@see Folder::findForEntityWithPermission()} and, for items of
 * legacy modules like projects2, {@see FolderController::actionCheckModelFolder()}. A missing folder is only created
 * when files are picked with write access, because that saves the item.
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
		$cls = $entityType?->getClassName();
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

		$item = $this->key->findItem(Folder::entityType()->getId(), FilesToolProvider::ALL);
		$folder = $isLegacy
			? $this->legacyFolder($cls, $name, (string) $id, $item->mayWrite)
			: $this->entityFolder($cls, $name, (string) $id, $item->mayWrite);

		if (!$folder) {
			return ['folder' => null, 'message' => $name . ' ' . $id . ' has no folder yet. It can only be created by a key that may change files.'];
		}

		return ['folder' => self::folderToArray($folder)];
	}

	/**
	 * The folder of a go\core entity
	 *
	 * @param class-string<Entity> $cls
	 * @throws ToolError
	 */
	private function entityFolder(string $cls, string $name, string $id, bool $mayCreate): ?Folder
	{
		$entity = $cls::findById($id);
		if (!$entity) {
			throw new ToolError($name . ' ' . $id . ' wasn\'t found');
		}

		try {
			return Folder::model()->findForEntityWithPermission($entity, $mayCreate);
		} catch (Forbidden $e) {
			throw new ToolError($entity->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ)
				? 'You don\'t have permission to create the folder of ' . $name . ' ' . $id
				: $name . ' ' . $id . ' wasn\'t found');
		} catch (\Exception $e) {
			throw new ToolError('Could not get the folder of ' . $name . ' ' . $id . ': ' . $e->getMessage());
		}
	}

	/**
	 * The folder of a model of a legacy module, like a project of projects2
	 *
	 * An existing folder is returned as it is. The web client may also rename it after the model was renamed, but that
	 * saves the model, which a key that may only read must not do.
	 *
	 * @param class-string<ActiveRecord> $cls
	 * @throws ToolError
	 */
	private function legacyFolder(string $cls, string $name, string $id, bool $mayCreate): ?Folder
	{
		$model = $cls::model()->findByPk($id, false, true);
		if (!$model || !$model->checkPermissionLevel(Acl::READ_PERMISSION)) {
			throw new ToolError($name . ' ' . $id . ' wasn\'t found');
		}

		$folderId = (int) $model->getAttribute('files_folder_id');
		if ($folderId > 0 && Folder::model()->findByPk($folderId, false, true)) {
			return self::folder($folderId);
		}

		if (!$mayCreate) {
			return null;
		}
		if (!$model->checkPermissionLevel(Acl::WRITE_PERMISSION)) {
			throw new ToolError('You don\'t have permission to create the folder of ' . $name . ' ' . $id);
		}

		try {
			$folderId = (new FolderController())->checkModelFolder($model, true, true);
		} catch (\Exception $e) {
			throw new ToolError('Could not get the folder of ' . $name . ' ' . $id . ': ' . $e->getMessage());
		}
		return self::folder($folderId);
	}
}
