<?php

namespace go\modules\community\files\dav;

use go\core\jmap\Entity;
use go\core\orm\EntityType;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICopyTarget;
use Sabre\DAV\IMoveTarget;
use Sabre\DAV\INode;

/**
 * The folder of an entity, like a project, that doesn't have one yet. It's made when something is added to it, which needs
 * write permission on the entity.
 */
class EntityDirectory extends VirtualDirectory implements IMoveTarget, ICopyTarget
{
	private ?Directory $directory = null;

	/**
	 * @param string $entity The name of the entity type, like "Contact", of an entity that the current user may read
	 */
	public function __construct(private readonly string $name, private readonly string $entity, private readonly string $entityId)
	{
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getChildren(): array
	{
		return $this->directory ? $this->directory->getChildren() : [];
	}

	/**
	 * The folder of the entity, made when it's missing
	 */
	private function directory(): Directory
	{
		return $this->directory ??= Writes::run(function (): Directory {
			$cls = EntityType::findByName($this->entity)->getClassName();
			$entity = is_a($cls, Entity::class, true) ? $cls::findById($this->entityId) : null;
			if (!$entity) {
				throw new NotFound("Not found: " . $this->name);
			}
			$folder = FilesService::get()->entityFolder($entity);
			return new Directory(FileNode::findById((string) $folder->id), $this->name);
		});
	}

	public function createFile($name, $data = null): ?string
	{
		Writes::validName($name);
		return $this->directory()->createFile($name, $data);
	}

	public function createDirectory($name): void
	{
		Writes::validName($name);
		$this->directory()->createDirectory($name);
	}

	public function moveInto($targetName, $sourcePath, INode $sourceNode): bool
	{
		return $this->directory()->moveInto($targetName, $sourcePath, $sourceNode);
	}

	public function copyInto($targetName, $sourcePath, INode $sourceNode, int $depth): bool
	{
		return $this->directory()->copyInto($targetName, $sourcePath, $sourceNode, $depth);
	}
}
