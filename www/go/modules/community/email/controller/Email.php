<?php

namespace go\modules\community\email\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\orm\Query;
use go\core\util\ArrayObject;
use go\modules\community\email\model;
use go\modules\community\email\sync\AccountSync;

/**
 * The JMAP methods of messages (RFC 8621), read only for now
 *
 * Reading needs read permission on the e-mail account of the message. Only the properties of the index are there
 * yet: not the bodies and attachments.
 *
 * @extends EntityController<model\Email>
 */
class Email extends EntityController
{
	protected function entityClass(): string
	{
		return model\Email::class;
	}

	/**
	 * Takes collapseThreads into account: only the newest message of each thread, in the mailbox of the filter
	 * inMailbox when there is one. That is the first of the thread when the list is sorted by receivedAt descending.
	 */
	protected function getQueryQuery(ArrayObject $params): Query
	{
		$query = parent::getQueryQuery($params);

		if (!empty($params['collapseThreads'])) {
			$newer = (new Query())
				->select('1')
				->from('email_email', 'newer')
				->where('newer.threadId = email_email.threadId')
				->andWhere('(newer.receivedAt > email_email.receivedAt OR (newer.receivedAt = email_email.receivedAt AND newer.id > email_email.id))');
			$mailboxId = $params['filter']['inMailbox'] ?? null;
			if (isset($mailboxId)) {
				$newer->join('email_map', 'newerMap', 'newerMap.emailId = newer.id')
					->andWhere('newerMap.mailboxId', '=', $mailboxId);
			}
			$query->andWhereExists($newer, true);
		}

		return $query;
	}

	/**
	 * Handles Email/query
	 *
	 * With the filter inMailbox it syncs the account after the response, so a client that opens a mailbox sees new
	 * mail without waiting for the cron job.
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.4
	 */
	public function query(array $params): ArrayObject
	{
		$result = $this->defaultQuery($params);
		$result['collapseThreads'] = !empty($params['collapseThreads']);

		if (!empty($params['filter']['inMailbox'])) {
			$mailbox = model\Mailbox::findById($params['filter']['inMailbox']);
			if ($mailbox && $mailbox->hasPermissionLevel(Acl::LEVEL_READ)) {
				$account = model\EmailAccount::findById($mailbox->emailAccountId);
				if ($account) {
					AccountSync::requestSync($account);
				}
			}
		}
		return $result;
	}

	/**
	 * Handles Email/get
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.2
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles Email/changes
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.3
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
