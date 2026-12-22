<?php

namespace go\modules\community\files\navigation;

use go\core\event\EventEmitterTrait;
use go\core\model\Acl;
use go\core\util\ArrayObject;
use go\modules\community\files\model\FileNode;

/**
 * The navigation that modules add to the files module, see {@see NavigationProvider}
 *
 * An item has an ID with the path from the root, like "projects/5/2026". A leaf leads to the folder of an entity: its
 * folderId is null when the entity has no folder yet.
 */
final class Navigation
{
	use EventEmitterTrait;

	/**
	 * Listeners add the class names of their providers to the ArrayObject they get. Add the name as a string, so the
	 * class of a module that isn't available isn't loaded.
	 */
	const EVENT_PROVIDERS = 'providers';

	/**
	 * The providers that the current user may use, by ID
	 *
	 * @return array<string, NavigationProvider>
	 */
	public static function providers(): array
	{
		$classes = new ArrayObject();
		static::fireEvent(self::EVENT_PROVIDERS, $classes);

		$providers = [];
		foreach ($classes as $class) {
			if (!is_string($class) || !is_a($class, NavigationProvider::class, true)) {
				throw new \LogicException("Not a navigation provider: " . var_export($class, true));
			}
			$provider = new $class();
			if ($provider->isAvailable()) {
				$providers[$provider->id()] = $provider;
			}
		}
		return $providers;
	}

	/**
	 * What's in an item of the navigation, or the roots when $id is null
	 *
	 * @return array<array{id: string, name: string, hasChildren: bool, folderId: ?string, entity: ?string, entityId: ?string}>|null
	 *   Null when the item doesn't exist for the current user
	 */
	public static function children(?string $id): ?array
	{
		$providers = self::providers();
		if ($id === null || $id === '') {
			$items = [];
			foreach ($providers as $provider) {
				$items[] = ['id' => $provider->id(), 'name' => $provider->name(), 'hasChildren' => (bool) $provider->children([]),
					'folderId' => null, 'entity' => null, 'entityId' => null];
			}
			return $items;
		}

		$path = explode('/', $id);
		$provider = $providers[array_shift($path)] ?? null;
		if (!$provider || in_array('', $path, true)) {
			return null;
		}
		$children = $provider->children($path);
		if ($children === null) {
			return null;
		}

		$folderIds = self::folderIds($children);
		$withSubfolders = array_flip(FileNode::findWithSubfolders(array_values($folderIds)));
		return array_map(function (NavigationItem $item) use ($id, $folderIds, $withSubfolders) {
			$key = $item->entity ? self::entityKey($item->entity) : null;
			$folderId = $key !== null ? ($folderIds[$key] ?? null) : null;
			return [
				'id' => $id . '/' . $item->id,
				'name' => $item->name,
				'hasChildren' => $item->entity === null ? $item->hasChildren : $folderId !== null && isset($withSubfolders[$folderId]),
				'folderId' => $folderId,
				'entity' => $item->entity ? $item->entity::entityType()->getName() : null,
				'entityId' => $item->entity ? (string) $item->entity->id() : null,
			];
		}, $children);
	}

	private static function entityKey(\go\core\orm\Entity $entity): string
	{
		return $entity::entityType()->getId() . ':' . $entity->id();
	}

	/**
	 * The folders of the entities of the leaves that the current user may read, by entity type and ID. They are found
	 * by their entity, not by filesFolderId, which is the folder of the old files module until the switch.
	 *
	 * @param NavigationItem[] $items
	 * @return array<string, string>
	 */
	private static function folderIds(array $items): array
	{
		$byType = [];
		foreach ($items as $item) {
			if ($item->entity) {
				$byType[$item->entity::entityType()->getId()][] = (int) $item->entity->id();
			}
		}
		if (!$byType) {
			return [];
		}

		$ids = [];
		foreach ($byType as $entityTypeId => $entityIds) {
			$folders = FileNode::find(['id', 'entityId'])
				->filter(['permissionLevel' => Acl::LEVEL_READ])
				->andWhere('node.type', '=', FileNode::TYPE_DIRECTORY)
				->andWhere('node.entityTypeId', '=', $entityTypeId)
				->andWhere('node.entityId', 'IN', $entityIds)
				->all();
			foreach ($folders as $folder) {
				/** @var FileNode $folder */
				$ids[$entityTypeId . ':' . $folder->getEntityId()] = (string) $folder->id;
			}
		}
		return $ids;
	}
}
