<?php

namespace go\modules\community\files\controller;

use go\core\jmap\EntityController;
use go\core\util\ArrayObject;
use go\modules\community\files\model;

/**
 * Earlier versions of the content of files. They're read only: replacing the content of a file adds one.
 *
 * Reading needs read permission on the file.
 *
 * @extends EntityController<model\FileVersion>
 */
class FileVersion extends EntityController
{
	protected function entityClass(): string
	{
		return model\FileVersion::class;
	}

	/**
	 * Handles FileVersion/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles FileVersion/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles FileVersion/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
