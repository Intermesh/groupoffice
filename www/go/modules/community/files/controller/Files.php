<?php

namespace go\modules\community\files\controller;

use go\core\Controller;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\jmap\exception\InvalidArguments;
use go\core\orm\Entity;
use go\core\orm\EntityType;
use go\core\util\ArrayObject;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\OnExists;

/**
 * The files of the files module for the client, through {@see FilesService}, like saving an attachment of an e-mail
 */
class Files extends Controller
{
	/**
	 * Save a blob as a file in a folder
	 *
	 * A file with the same name is kept, and the new one gets a free name, unless replace is true. Replacing keeps the old
	 * content as a version, and needs write permission on the folder.
	 *
	 * @apiPermission Checked in FilesService::add(): create permission on the folder, and read permission on the blob
	 *   (Blob::findReadable()).
	 * @param array{folderId: int, blobId: string, name?: string, replace?: bool} $params The name is the name of the blob
	 *   when not given
	 * @return ArrayObject With fileId, folderId and name, which may differ from the one asked for
	 * @throws InvalidArguments
	 * @throws NotFound When the blob doesn't exist or the user may not read it
	 */
	public function addBlob(array $params): ArrayObject
	{
		if (empty($params['folderId']) || empty($params['blobId']) || !is_string($params['blobId'])) {
			throw new InvalidArguments("folderId and blobId are required");
		}
		$blob = Blob::findReadable($params['blobId']);
		if (!$blob) {
			throw new NotFound("Blob not found");
		}
		$name = isset($params['name']) && is_string($params['name']) && $params['name'] !== '' ? $params['name'] : $blob->name;

		$onExists = !empty($params['replace']) ? OnExists::Replace : OnExists::Rename;
		$file = FilesService::get()->add((int) $params['folderId'], $blob, $name, $onExists);

		return new ArrayObject(['fileId' => $file->id, 'folderId' => $file->folderId, 'name' => $file->name]);
	}

	/**
	 * The folder of an item, like a contact or a project. It's created when it doesn't exist.
	 *
	 * @apiPermission Checked in FilesService::entityFolder(): read permission on the item, and write permission to create
	 *   its folder.
	 * @param array{entity: string, entityId: int|string} $params The name of the entity type, like "Contact"
	 * @return ArrayObject With folderId
	 * @throws InvalidArguments
	 * @throws NotFound When the item doesn't exist
	 */
	public function entityFolder(array $params): ArrayObject
	{
		if (empty($params['entity']) || !is_string($params['entity']) || empty($params['entityId'])) {
			throw new InvalidArguments("entity and entityId are required");
		}
		if (!EntityType::existsByName($params['entity'])) {
			throw new InvalidArguments("Unknown entity " . $params['entity']);
		}

		$cls = EntityType::findByName($params['entity'])->getClassName();
		// FilesService::entityFolder() checks the permission on it
		$entity = is_a($cls, Entity::class, true)
			? $cls::findById($params['entityId'])
			: $cls::model()->findByPk($params['entityId'], false, true);
		if (!$entity) {
			throw new NotFound("Item not found");
		}

		return new ArrayObject(['folderId' => FilesService::get()->entityFolder($entity)->id]);
	}
}
