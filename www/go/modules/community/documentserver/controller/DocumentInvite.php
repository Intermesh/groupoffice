<?php

namespace go\modules\community\documentserver\controller;

use go\core\exception\Forbidden;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\util\ArrayObject;
use go\modules\community\documentserver\model;

/**
 * Invites for guests without a GroupOffice account to open a file in the editor
 *
 * @extends EntityController<\go\modules\community\documentserver\model\DocumentInvite>
 */
class DocumentInvite extends EntityController
{
	protected function entityClass(): string
	{
		return model\DocumentInvite::class;
	}

	/**
	 * Handles the DocumentInvite/query command
	 *
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles the DocumentInvite/get command
	 *
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles the DocumentInvite/set command
	 *
	 * @see https://jmap.io/spec-core.html#/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Handles the DocumentInvite/changes command
	 *
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * Send the link of an invite again
	 *
	 * The link gets a new token, so the old link stops working. A guest who has the document open is disconnected.
	 *
	 * @apiPermission Users who may change the file of the invite
	 * @apiParam string id Required. ID of the invite
	 * @param array{id: string} $params
	 * @return array{success: bool, errors?: array}
	 * @throws Forbidden
	 * @throws InvalidArguments
	 */
	public function resend(array $params): array
	{
		if (empty($params['id'])) {
			throw new InvalidArguments("'id' is required");
		}

		$invite = $this->getEntity($params['id']);
		if (!$invite || !$invite->hasPermissionLevel(Acl::LEVEL_MANAGE)) {
			throw new Forbidden();
		}

		if (!$invite->resend()) {
			return ['success' => false, 'errors' => $invite->getValidationErrors()];
		}

		return ['success' => true];
	}
}
