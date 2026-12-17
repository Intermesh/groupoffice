<?php

namespace go\modules\community\email\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\orm\Query;
use go\core\util\ArrayObject;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\model;
use go\modules\community\email\sync\AccountSync;

/**
 * The JMAP methods of messages (RFC 8621), read only for now
 *
 * Reading needs read permission on the e-mail account of the message. The body is read from the IMAP server, see
 * {@see get()}; the other properties come from the index.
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
	 * The most messages of which Email/get returns the body in one call: every message is read from the IMAP server
	 */
	const MAX_BODIES = 25;

	/**
	 * Handles Email/get
	 *
	 * The body properties (bodyStructure, textBody, htmlBody, attachments and bodyValues) are read from the IMAP server,
	 * so they are only returned when they are asked for in "properties": not by default, as RFC 8621 would have it,
	 * because a list of messages would then read every message from the server. The arguments bodyProperties,
	 * fetchTextBodyValues, fetchHTMLBodyValues, fetchAllBodyValues and maxBodyValueBytes are supported.
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.2
	 */
	public function get(array $params): ArrayObject
	{
		$properties = $params['properties'] ?? null;
		$bodyProperties = is_array($properties) ? array_values(array_intersect(EmailBodyReader::BODY_PROPERTIES, $properties)) : [];
		if (empty($bodyProperties)) {
			return $this->defaultGet($params);
		}

		if (!isset($params['ids']) || !is_array($params['ids']) || count($params['ids']) > self::MAX_BODIES) {
			throw new InvalidArguments("The body properties can be read of at most " . self::MAX_BODIES . " messages at once, given by ids");
		}
		if (isset($params['bodyProperties']) && (!is_array($params['bodyProperties']) || array_diff($params['bodyProperties'], array_merge(EmailBodyReader::DEFAULT_BODY_PART_PROPERTIES, ['subParts'])))) {
			throw new InvalidArguments("Unknown bodyProperties");
		}

		// without other properties defaultGet() would return all of them
		$params['properties'] = array_values(array_diff($properties, EmailBodyReader::BODY_PROPERTIES)) ?: ['id'];
		$result = $this->defaultGet($params);

		// defaultGet() returned only what the user may read
		$reader = new EmailBodyReader();
		$list = $result['list'];
		foreach ($list as &$item) {
			$email = model\Email::findById($item['id']);
			if ($email) {
				$item = array_merge($item, $reader->read($email, $bodyProperties, $params));
			}
		}
		$reader->close();
		$result['list'] = $list;

		return $result;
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
