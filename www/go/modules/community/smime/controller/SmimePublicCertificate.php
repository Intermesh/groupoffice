<?php

namespace go\modules\community\smime\controller;

use go\core\jmap\EntityController;
use go\core\util\ArrayObject;
use go\modules\community\smime\model;

/**
 * The public certificates of the people the user writes to. Each user finds only their own.
 *
 * @extends EntityController<\go\modules\community\smime\model\SmimePublicCertificate>
 */
class SmimePublicCertificate extends EntityController
{
	protected function entityClass(): string
	{
		return model\SmimePublicCertificate::class;
	}

	/**
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * @see https://jmap.io/spec-core.html#/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
