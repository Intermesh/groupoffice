<?php

namespace go\modules\community\files\navigation;

use go\core\orm\Entity;

/**
 * A level in the navigation of a module, or an entity whose folder it leads to
 */
final class NavigationItem
{
	/**
	 * @param string $id The ID within its level, without "/"
	 * @param string $name The name to show
	 * @param Entity|null $entity The entity of a leaf, whose folder the item leads to. Null for a level.
	 * @param bool $hasChildren Whether something is in a level, for the arrow in the tree
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $name,
		public readonly ?Entity $entity = null,
		public readonly bool $hasChildren = true
	) {
		if ($id === '' || str_contains($id, '/')) {
			throw new \InvalidArgumentException("Invalid navigation ID: " . $id);
		}
	}
}
