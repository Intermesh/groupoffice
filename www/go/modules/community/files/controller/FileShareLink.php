<?php

namespace go\modules\community\files\controller;

use go\core\jmap\Entity;
use go\core\jmap\EntityController;
use go\core\model\Acl;
use go\core\util\ArrayObject;
use go\modules\community\files\model;

/**
 * Links that give anyone who has them a file or folder. See {@see model\FileShareLink}.
 *
 * Everything needs write permission on the node.
 *
 * @extends EntityController<model\FileShareLink>
 */
class FileShareLink extends EntityController
{
	protected function entityClass(): string
	{
		return model\FileShareLink::class;
	}

	protected function canCreate(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(Acl::LEVEL_WRITE);
	}

	/**
	 * Whoever may make a link may remove it
	 */
	protected function canDestroy(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(Acl::LEVEL_WRITE);
	}

	/**
	 * Handles FileShareLink/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles FileShareLink/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles FileShareLink/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Handles FileShareLink/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
