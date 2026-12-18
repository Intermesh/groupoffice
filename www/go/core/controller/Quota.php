<?php

namespace go\core\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\CannotCalculateChanges;
use go\core\model;
use go\core\util\ArrayObject;

/**
 * JMAP Quota (RFC 9425): the quotas of the current user, read only
 *
 * Each method lets the modules refresh the quotas of the user first, see {@see model\Quota::refresh()}.
 *
 * @extends EntityController<model\Quota>
 */
class Quota extends EntityController
{
	protected function entityClass(): string
	{
		return model\Quota::class;
	}

	private function refresh(): void
	{
		model\Quota::refresh((int) go()->getUserId());
	}

	/**
	 * Handles Quota/get. "ids" may be null for all quotas of the user.
	 *
	 * @apiPermission Checked in Quota::internalGetPermissionLevel(): only the user's own quotas
	 * @apiReadOnly
	 */
	public function get(array $params): ArrayObject
	{
		$this->refresh();
		return $this->defaultGet($params);
	}

	/**
	 * Handles Quota/query, with the filters name, scope, resourceType and type
	 *
	 * @apiPermission Checked in Quota::applyAclToQuery(): only the user's own quotas
	 * @apiReadOnly
	 */
	public function query(array $params): ArrayObject
	{
		$this->refresh();
		return $this->defaultQuery($params);
	}

	/**
	 * Handles Quota/changes. "updatedProperties" is null: the changes don't tell which properties changed.
	 *
	 * @apiPermission Checked in Quota::getEntityChangesQuery(): only the changes of the user's own quotas
	 * @apiReadOnly
	 */
	public function changes(array $params): ArrayObject
	{
		$this->refresh();
		$result = $this->defaultChanges($params);
		$result['updatedProperties'] = null;
		return $result;
	}

	/**
	 * Handles Quota/queryChanges. The changes of a query aren't kept, so it always answers with
	 * "cannotCalculateChanges", which RFC 8620 allows: the client queries again.
	 *
	 * @apiParam string sinceQueryState Required. The query state the client has
	 * @apiResponse {} Never returned: the error "cannotCalculateChanges" is
	 * @apiPermission Module access: it reads nothing
	 * @apiReadOnly
	 * @throws CannotCalculateChanges
	 */
	public function queryChanges(array $params): ArrayObject
	{
		throw new CannotCalculateChanges();
	}
}
