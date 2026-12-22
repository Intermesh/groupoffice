<?php

namespace go\modules\community\files\dav;

/**
 * The folder of an entity, like a project, that doesn't have one yet
 */
class EmptyDirectory extends VirtualDirectory
{
	public function __construct(private readonly string $name)
	{
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getChildren(): array
	{
		return [];
	}
}
