<?php

namespace go\modules\community\files\dav;

use Sabre\DAV\Collection;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;

/**
 * A folder that only exists in WebDAV, like the root. Users can't change it or what's directly in it.
 */
abstract class VirtualDirectory extends Collection
{
	public function getChild($name): INode
	{
		$name = Directory::normalizeName($name);
		foreach ($this->getChildren() as $child) {
			if ($child->getName() === $name) {
				return $child;
			}
		}
		throw new NotFound("Not found: " . $name);
	}

	public function childExists($name): bool
	{
		try {
			$this->getChild($name);
			return true;
		} catch (NotFound) {
			return false;
		}
	}

	public function createFile($name, $data = null): ?string
	{
		throw new Forbidden("Files can't be added to this folder");
	}

	public function createDirectory($name): void
	{
		throw new Forbidden("Folders can't be added to this folder");
	}

	public function setName($name): void
	{
		throw new Forbidden("This folder can't be renamed");
	}

	public function delete(): void
	{
		throw new Forbidden("This folder can't be deleted");
	}

	public function getLastModified(): ?int
	{
		return null;
	}
}
