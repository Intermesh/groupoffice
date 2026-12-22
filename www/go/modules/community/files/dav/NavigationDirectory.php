<?php

namespace go\modules\community\files\dav;

use go\modules\community\files\model\FileNode;
use go\modules\community\files\navigation\Navigation;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;

/**
 * A level in the navigation of a module, like "Projects" with the project books, years and projects
 *
 * The navigation gives only what the current user may see. An item that leads to an entity is the folder of the entity.
 * When the module keeps those folders in folders with the names of the levels, the level also has what else is in its
 * folder, like a file that a user put there.
 */
class NavigationDirectory extends VirtualDirectory
{
	/** @var INode[]|null */
	private ?array $children = null;

	/**
	 * @param string $id The ID of the level, like "projects/5/2026", see {@see Navigation::children()}
	 * @param FileNode|null $folder The folder with the name of the level, which the current user may read
	 */
	public function __construct(private readonly string $id, private readonly string $name, private readonly ?FileNode $folder = null)
	{
	}

	public function getName(): string
	{
		return $this->name;
	}

	/**
	 * @return INode[]
	 * @throws NotFound
	 */
	public function getChildren(): array
	{
		return $this->children ??= $this->loadChildren();
	}

	private function loadChildren(): array
	{
		$items = Navigation::children($this->id);
		if ($items === null) {
			throw new NotFound("Not found: " . $this->name);
		}

		$names = array_map(fn(array $item) => self::nameOf($item), $items);
		$counts = array_count_values($names);
		$folders = self::folders(array_filter(array_column($items, 'folderId')));

		$stored = [];
		foreach ($this->folder ? Directory::readableChildren($this->folder) : [] as $node) {
			$stored[$node->name] = $node;
		}

		$children = [];
		foreach ($items as $i => $item) {
			// every item with a name that others have gets its ID, so the name doesn't depend on the order
			$name = $counts[$names[$i]] > 1 ? $names[$i] . ' (' . self::lastId($item) . ')' : $names[$i];
			$atPath = isset($stored[$name]) && $stored[$name]->isDirectory() ? $stored[$name] : null;
			unset($stored[$name]);
			if ($item['entity'] === null) {
				$children[] = new NavigationDirectory($item['id'], $name, $atPath);
			} else {
				$folder = $folders[$item['folderId'] ?? ''] ?? $atPath;
				$children[] = $folder ? new Directory($folder, $name) : new EntityDirectory($name, $item['entity'], $item['entityId']);
			}
		}
		return [...$children, ...array_map(Directory::wrap(...), array_values($stored))];
	}

	/**
	 * The name of an item, which can have characters that a file or folder can't have, as a name in a path
	 */
	private static function nameOf(array $item): string
	{
		$name = Directory::normalizeName(preg_replace('/[\/\x00-\x1f\x7f]/', '-', $item['name']));
		return FileNode::isValidName($name) ? $name : self::lastId($item);
	}

	private static function lastId(array $item): string
	{
		return basename($item['id']);
	}

	/**
	 * @param string[] $ids Folders that the current user may read
	 * @return array<string, FileNode>
	 */
	private static function folders(array $ids): array
	{
		$folders = [];
		if ($ids) {
			foreach (FileNode::find()->where('node.id', 'IN', array_values($ids))->all() as $folder) {
				$folders[$folder->id] = $folder;
			}
		}
		return $folders;
	}
}
