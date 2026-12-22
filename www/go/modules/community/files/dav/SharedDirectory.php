<?php

namespace go\modules\community\files\dav;

use go\modules\community\files\model\FileNode;

/**
 * The folders that others share with the current user, as "Shared with me" in the files module
 */
class SharedDirectory extends VirtualDirectory
{
	const NAME = 'Shared';

	/** @var Directory[]|null */
	private ?array $children = null;

	public function getName(): string
	{
		return self::NAME;
	}

	/**
	 * Folders of different users can have the same name. The first that was made keeps it, the others get their ID in it,
	 * so the names stay the same between requests.
	 *
	 * @return Directory[]
	 */
	public function getChildren(): array
	{
		if ($this->children === null) {
			$query = FileNode::find()
				->filter(['isTopLevel' => true, 'nodeType' => FileNode::TYPE_DIRECTORY, 'hasAnyRole' => false])
				->orderBy(['node.id' => 'ASC']);

			$this->children = $names = [];
			foreach (FileNode::applyAclToQuery($query)->all() as $node) {
				$name = isset($names[$node->name]) ? $node->name . ' (' . $node->id . ')' : $node->name;
				$names[$name] = true;
				$this->children[] = new Directory($node, $name);
			}
		}
		return $this->children;
	}
}
