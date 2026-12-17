<?php

namespace go\modules\community\email\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\util\ArrayObject;
use go\modules\community\email\model;
use go\modules\community\email\sync\AccountSync;

/**
 * The JMAP methods of mailboxes (RFC 8621), read only for now
 *
 * Reading needs read permission on the e-mail account of the mailbox.
 *
 * @extends EntityController<model\Mailbox>
 */
class Mailbox extends EntityController
{
	protected function entityClass(): string
	{
		return model\Mailbox::class;
	}

	/**
	 * Handles Mailbox/query
	 *
	 * With the filter emailAccountId it syncs the account after the response, so a client that opens the account sees
	 * new mail without waiting for the cron job.
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-2.3
	 */
	public function query(array $params): ArrayObject
	{
		$result = $this->defaultQuery($params);
		if (!empty($params['filter']['emailAccountId'])) {
			$account = model\EmailAccount::findById($params['filter']['emailAccountId']);
			// the query found nothing without read permission, so this doesn't sync what the user can't read
			if ($account && $account->hasPermissionLevel(\go\core\model\Acl::LEVEL_READ)) {
				AccountSync::requestSync($account);
			}
		}
		return $result;
	}

	/**
	 * Handles Mailbox/get
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-2.1
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles Mailbox/changes
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-2.2
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
