<?php

namespace go\modules\community\email\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\util\ArrayObject;
use go\modules\community\email\model;

/**
 * The JMAP methods of threads (RFC 8621)
 *
 * Reading needs read permission on the e-mail account of the thread.
 *
 * @extends EntityController<model\Thread>
 */
class Thread extends EntityController
{
	protected function entityClass(): string
	{
		return model\Thread::class;
	}

	/**
	 * Handles Thread/get
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-3.1
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles Thread/changes
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-3.2
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
