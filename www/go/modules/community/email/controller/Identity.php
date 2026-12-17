<?php

namespace go\modules\community\email\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\orm\Entity;
use go\core\util\ArrayObject;
use go\modules\community\email\model;

/**
 * The JMAP methods of identities (RFC 8621)
 *
 * Reading needs read permission on the e-mail account. Creating, changing and destroying needs write permission on
 * the account: read permission or "use account" isn't enough. See {@see model\Identity} for the "Change accounts"
 * right and the default identity.
 *
 * @extends EntityController<\go\modules\community\email\model\Identity>
 */
class Identity extends EntityController
{
	protected function entityClass(): string
	{
		return model\Identity::class;
	}

	protected function canCreate(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(Acl::LEVEL_WRITE);
	}

	/**
	 * @param model\Identity $entity
	 */
	protected function canDestroy(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(Acl::LEVEL_WRITE) && !$entity->getIsDefault() && model\Identity::mayChangeIdentities();
	}

	/**
	 * Handles Identity/query
	 *
	 * @throws InvalidArguments
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles Identity/get
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-6.1
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles Identity/set
	 *
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-6.3
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Handles Identity/changes
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-6.2
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
