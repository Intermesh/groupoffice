<?php

namespace go\modules\community\notes\controller;

use go\core\jmap\EntityController;
use go\core\util\ArrayObject;
use go\modules\community\notes\model;

/**
 * The permissions are in {@see model\Category}
 *
 * @extends EntityController<\go\modules\community\notes\model\Category>
 */
class Category extends EntityController
{
	protected function entityClass(): string
	{
		return model\Category::class;
	}

	/**
	 * Handles the NoteCategory/query command
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles the NoteCategory/get command
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles the NoteCategory/set command
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Handles the NoteCategory/changes command
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
