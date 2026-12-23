<?php

namespace go\modules\community\email\controller;

use go\core\db\Expression;
use go\core\ErrorHandler;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\jmap\Capabilities;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\SetError;
use go\core\mail\Mailer;
use go\core\model\Acl;
use go\core\model\Module;
use go\core\orm\Query;
use go\core\util\ArrayObject;
use go\core\util\DateTime;
use go\modules\community\calendar\model\Scheduler;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\body\HeaderForm;
use go\modules\community\email\body\EmailParser;
use go\modules\community\email\model;
use go\modules\community\email\sync\AccountSync;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\sync\PreviewFill;
use go\modules\community\email\template\Templates;
use go\modules\community\email\template\TemplateFiller;
use go\modules\community\email\write\AttachmentRemover;
use go\modules\community\email\write\AutoLinkTags;
use go\modules\community\email\write\DraftBuilder;
use go\modules\community\email\write\EmailWriter;
use go\modules\community\email\write\InvalidPatch;
use go\modules\community\email\write\ReadNotification;
use go\modules\community\email\write\SetInParts;

/**
 * The JMAP methods of messages (RFC 8621)
 *
 * Reading needs read permission on the e-mail account of the message. Flagging and marking as read need "Delegated",
 * other changes "Use account", as in the old e-mail module ({@see model\EmailAccount::LEVEL_USE}). The body is read
 * from the IMAP server, see {@see get()}; the other properties come from the index. Changes go to the IMAP server
 * first, see {@see set()}.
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
	 * Takes collapseThreads into account, as RFC 8621 defines it: of the messages that match the filter, only the first
	 * of each thread in the sort order
	 *
	 * The query numbers the matches per thread with a window function and keeps number 1, so the database reads the
	 * matches once. The filter is in the inner query: the outer query only picks the rows, sorts and pages them, and
	 * the total is counted on it like on any query.
	 *
	 * @throws InvalidArguments for a sort that isn't a column
	 */
	protected function getQueryQuery(ArrayObject $params): Query
	{
		$query = parent::getQueryQuery($params);
		if (empty($params['collapseThreads'])) {
			return $query;
		}

		$order = $this->windowOrder($query);
		$query->select([
			'email_email.id',
			'ROW_NUMBER() OVER (PARTITION BY email_email.threadId ORDER BY ' . $order . ') AS threadPosition',
			'ROW_NUMBER() OVER (ORDER BY ' . $order . ') AS listPosition',
		]);
		$limit = $query->getLimit();
		$offset = $query->getOffset();
		$query->orderBy([], false)->limit(0)->offset(0);

		return (new Query())
			->select('collapsed.id')
			->from($query, 'collapsed')
			->where('collapsed.threadPosition = 1')
			->orderBy([new Expression('collapsed.listPosition')])
			->limit($limit)
			->offset($offset);
	}

	/**
	 * The ORDER BY of the query as SQL for a window function, with the ID last so the order is always the same
	 *
	 * @throws InvalidArguments for a sort that isn't a column
	 */
	private function windowOrder(Query $query): string
	{
		$parts = [];
		foreach ($query->getOrderBy() as $column => $direction) {
			if ($direction instanceof Expression) {
				$parts[] = (string) $direction;
				continue;
			}
			if (!preg_match('/^(?:([A-Za-z0-9_]+)\.)?([A-Za-z0-9_]+)$/', $column, $m)) {
				throw new InvalidArguments('Can\'t sort on "' . $column . '"');
			}
			$parts[] = '`' . ($m[1] ?: 'email_email') . '`.`' . $m[2] . '` ' . (strtoupper($direction) === 'DESC' ? 'DESC' : 'ASC');
		}
		$parts[] = '`email_email`.`id` DESC';
		return implode(', ', $parts);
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

		// the messages of a list: a client that has them in its cache already doesn't call Email/get for them, see get()
		PreviewFill::request((array) ($result['ids'] ?? []));

		if (!empty($params['filter']['inMailbox'])) {
			$mailbox = model\Mailbox::findById($params['filter']['inMailbox']);
			if ($mailbox && $mailbox->hasPermissionLevel(Acl::LEVEL_READ)) {
				$account = model\EmailAccount::findById($mailbox->emailAccountId);
				if ($account) {
					// the opened mailbox first, see AccountSync::syncMailboxes()
					AccountSync::requestSync($account, mailboxId: (int) $mailbox->id);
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
	 * "autoLinks" is a GroupOffice extension, read from the body too: the items a draft links to when it's sent, see
	 * {@see DraftBuilder::build()}.
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.2
	 */
	public function get(array $params): ArrayObject
	{
		$result = $this->getEmails($params);

		// the sync reads the previews of recent messages only: older ones are read now that a client shows them
		$properties = $params['properties'] ?? null;
		if (!is_array($properties) || in_array('preview', $properties, true)) {
			$ids = [];
			foreach ($result['list'] as $item) {
				if (array_key_exists('preview', (array) $item) && $item['preview'] === null) {
					$ids[] = $item['id'];
				}
			}
			if ($ids) {
				PreviewFill::request($ids);
			}
		}
		return $result;
	}

	/**
	 * Email/get without reading the missing previews, see {@see get()}
	 *
	 * @throws \Exception
	 */
	private function getEmails(array $params): ArrayObject
	{
		$properties = $params['properties'] ?? null;
		$bodyProperties = is_array($properties) ? array_values(array_intersect(EmailBodyReader::BODY_PROPERTIES, $properties)) : [];
		// header:{name}:asMessageIds of the headers in the index, other header forms from the server
		$headerTypes = [];
		$headerForms = [];
		foreach (is_array($properties) ? $properties : [] as $property) {
			if (!is_string($property)) {
				continue;
			}
			$form = HeaderForm::parse($property);
			if (isset($form)) {
				$headerForms[$property] = $form;
				continue;
			}
			$type = model\Email::idHeaderType($property);
			if (isset($type)) {
				$headerTypes[$property] = $type;
			}
		}
		$autoLinks = is_array($properties) && in_array('autoLinks', $properties, true);
		$fromServer = !empty($bodyProperties) || !empty($headerForms) || $autoLinks;
		if (!$fromServer && empty($headerTypes)) {
			return $this->defaultGet($params);
		}

		if (!$fromServer) {
			$params['properties'] = array_values(array_diff($properties, array_keys($headerTypes))) ?: ['id'];
			$result = $this->defaultGet($params);
			$list = $result['list'];
			foreach ($list as &$item) {
				$email = model\Email::findById($item['id']);
				foreach ($headerTypes as $property => $type) {
					$item[$property] = $email?->messageIds($type);
				}
			}
			$result['list'] = $list;
			return $result;
		}

		if (!isset($params['ids']) || !is_array($params['ids']) || count($params['ids']) > self::MAX_BODIES) {
			throw new InvalidArguments("The body and header properties can be read of at most " . self::MAX_BODIES . " messages at once, given by ids");
		}
		if (isset($params['bodyProperties']) && (!is_array($params['bodyProperties']) || array_diff($params['bodyProperties'], array_merge(EmailBodyReader::DEFAULT_BODY_PART_PROPERTIES, ['subParts'])))) {
			throw new InvalidArguments("Unknown bodyProperties");
		}

		// without other properties defaultGet() would return all of them
		$params['properties'] = array_values(array_diff($properties, EmailBodyReader::BODY_PROPERTIES, array_keys($headerTypes), array_keys($headerForms), ['autoLinks'])) ?: ['id'];
		$result = $this->defaultGet($params);

		// defaultGet() returned only what the user may read
		$reader = new EmailBodyReader();
		$list = $result['list'];
		foreach ($list as &$item) {
			$email = model\Email::findById($item['id']);
			if ($email) {
				if ($bodyProperties) {
					$item = array_merge($item, $reader->read($email, $bodyProperties, $params));
				}
				foreach ($headerTypes as $property => $type) {
					$item[$property] = $email->messageIds($type);
				}
				if ($headerForms) {
					$item = array_merge($item, $reader->readHeaders($email, $headerForms));
				}
				if ($autoLinks) {
					$item['autoLinks'] = self::autoLinks($reader, $email);
				}
			}
		}
		$reader->close();
		$result['list'] = $list;

		return $result;
	}

	/**
	 * The links of the autolink tags in the body of a message, to items the user may read. The whole body is read: the
	 * tags are at its end.
	 *
	 * @return array{entity: string, entityId: string}[]
	 */
	private static function autoLinks(EmailBodyReader $reader, model\Email $email): array
	{
		$body = $reader->read($email, ['htmlBody', 'textBody', 'bodyValues'],
			['bodyProperties' => ['partId', 'type'], 'fetchHTMLBodyValues' => true, 'fetchTextBodyValues' => true]);
		$values = (array) ($body['bodyValues'] ?? []);
		foreach (['htmlBody', 'textBody'] as $property) {
			$found = [];
			foreach ($body[$property] ?? [] as $part) {
				$value = $values[$part['partId']]['value'] ?? null;
				if (is_string($value)) {
					$html = $part['type'] === 'text/html';
					$found = array_merge($found, AutoLinkTags::find($value, $html, (int) $email->emailAccountId));
				}
			}
			if ($found) {
				return AutoLinkTags::readable($found);
			}
		}
		return [];
	}

	/**
	 * Handles Email/set
	 *
	 * An update may change "keywords" and "mailboxIds", as a whole or per item ("keywords/$seen", "mailboxIds/12"). The
	 * other properties of an Email can't be changed (RFC 8621). The keywords are changed before the mailboxes, see
	 * {@see EmailWriter::setMailboxes()} for moving. Destroying deletes the message for good, see
	 * {@see EmailWriter::destroy()}: a client moves it to the trash with an update. Creating makes a message, like a
	 * draft, from the properties a composer gives, see {@see DraftBuilder}, and adds it to its mailboxes as Email/import
	 * does.
	 *
	 * The changes are made on the IMAP server, then in the index, see {@see EmailWriter}. IMAP isn't transactional, so
	 * an update that the server refused gets an error of its own, and the others are done. It doesn't hold the lock
	 * of defaultSet() during the IMAP commands, which would make every user wait for the slowest mail server: the old
	 * and new state are taken around the change log instead, see {@see EmailIndex::flushWithStates()}.
	 *
	 * @throws InvalidArguments
	 * @throws StateMismatch
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.6
	 */
	public function set(array $params): ArrayObject
	{
		$p = $this->paramsSet($params);

		if (isset($p['ifInState']) && $p['ifInState'] !== $this->getState()) {
			throw new StateMismatch("State mismatch. The server state " . $this->getState() . ' does not match your state ' . $p['ifInState']);
		}

		$accounts = [];
		$result = new ArrayObject([
			'accountId' => $p['accountId'],
			'created' => null,
			'updated' => null,
			'destroyed' => null,
			'notCreated' => null,
			'notUpdated' => null,
			'notDestroyed' => null,
		]);

		// new messages, like drafts
		$createWriters = [];
		[$result['created'], $result['notCreated']] = $this->addMessages($p['create'], DraftBuilder::PROPERTIES,
			fn(array $email, model\EmailAccount $account) => DraftBuilder::build(array_intersect_key($email, array_flip(DraftBuilder::PROPERTIES)), (int) $account->id),
			$createWriters);

		// account ID => e-mail IDs
		$destroy = [];
		foreach ($p['destroy'] as $id) {
			$email = $this->findWritableEmail((string) $id, $error);
			if (!$email) {
				$result['notDestroyed'][$id] = $error;
				continue;
			}
			$destroy[$email->emailAccountId][] = (int) $email->id;
			$accounts[$email->emailAccountId] ??= model\EmailAccount::findById($email->emailAccountId);
		}

		// account ID => [e-mail ID => keywords], and the same for mailbox IDs
		$keywords = [];
		$mailboxIds = [];
		foreach ($p['update'] as $id => $patch) {
			// keywords need "Delegated", the rest is checked below
			$email = $this->findWritableEmail((string) $id, $error, model\EmailAccount::LEVEL_DELEGATED);
			if (!$email) {
				$result['notUpdated'][$id] = $error;
				continue;
			}
			try {
				$patch = (array) $patch;
				$keywordsPatch = array_filter($patch, fn($path) => $path === 'keywords' || str_starts_with($path, 'keywords/'), ARRAY_FILTER_USE_KEY);
				$mailboxesPatch = array_diff_key($patch, $keywordsPatch);
				$newKeywords = $keywordsPatch ? $this->applyKeywordsPatch($email, $keywordsPatch) : null;
				$newMailboxIds = $mailboxesPatch ? $this->applyMailboxIdsPatch($email, $mailboxesPatch) : null;
				if (!isset($newKeywords) && !isset($newMailboxIds)) {
					$result['updated'][$id] = null;
					continue;
				}
				// moving and marking as unread need "Use account", as in the old e-mail module
				$markUnread = isset($newKeywords) && !in_array('$seen', $newKeywords) && array_key_exists('$seen', (array) $email->getKeywords());
				if ((isset($newMailboxIds) || $markUnread) && !$email->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
					$result['notUpdated'][$id] = new SetError('forbidden', go()->t("Permission denied"));
					continue;
				}
				if (isset($newKeywords)) {
					$keywords[$email->emailAccountId][$email->id] = $newKeywords;
				}
				if (isset($newMailboxIds)) {
					$mailboxIds[$email->emailAccountId][$email->id] = $newMailboxIds;
				}
			} catch (InvalidPatch $e) {
				$result['notUpdated'][$id] = new SetError('invalidProperties', $e->getMessage(), $e->properties);
				continue;
			}
			$accounts[$email->emailAccountId] ??= model\EmailAccount::findById($email->emailAccountId);
		}

		$indexes = [];
		foreach ($accounts as $accountId => $account) {
			$accountKeywords = $keywords[$accountId] ?? [];
			$accountMailboxIds = $mailboxIds[$accountId] ?? [];
			$accountDestroy = $destroy[$accountId] ?? [];
			$writer = new EmailWriter($account);
			$errors = [];
			$destroyErrors = [];
			try {
				if ($accountKeywords) {
					$errors = $writer->setKeywords($accountKeywords);
				}
				if ($accountMailboxIds) {
					// one error per e-mail is enough: the first
					$errors += $writer->setMailboxes(array_diff_key($accountMailboxIds, $errors));
				}
				if ($accountDestroy) {
					$destroyErrors = $writer->destroy($accountDestroy);
				}
			} catch (\Throwable $e) {
				ErrorHandler::logException($e, "Changing messages of e-mail account " . $accountId . " failed");
				// what was done before the connection failed is in the index, the rest is reported as failed
				$fail = new SetError('serverFail', "The mail server couldn't be reached");
				$errors += array_fill_keys(array_keys($accountKeywords + $accountMailboxIds), $fail);
				$destroyErrors += array_fill_keys($accountDestroy, $fail);
			}
			$writer->close();
			$indexes[] = $writer->getIndex();
			if ($writer->syncNeeded) {
				AccountSync::requestSync($account, 0);
			}

			foreach (array_keys($accountKeywords + $accountMailboxIds) as $emailId) {
				if (isset($errors[$emailId])) {
					$result['notUpdated'][$emailId] = $errors[$emailId];
				} else {
					$result['updated'][$emailId] = null;
				}
			}
			foreach ($accountDestroy as $emailId) {
				if (isset($destroyErrors[$emailId])) {
					$result['notDestroyed'][$emailId] = $destroyErrors[$emailId];
				} else {
					$result['destroyed'][] = (string) $emailId;
				}
			}
		}

		foreach ($createWriters as $accountId => $writer) {
			$writer->close();
			$indexes[] = $writer->getIndex();
			if ($writer->syncNeeded) {
				AccountSync::requestSync(model\EmailAccount::findById($accountId), 0);
			}
		}

		[$result['oldState'], $result['newState']] = EmailIndex::flushWithStates($indexes, fn() => $this->getState());

		return $result;
	}

	/**
	 * Handles Email/import
	 *
	 * Adds messages from blobs to mailboxes on the IMAP server, then to the index. A blob can be an upload or a
	 * message or attached message of another e-mail ("community-email-message-1", "community-email-part-1-2"), which
	 * {@see Blob::findReadable()} checks the permission of, like that of an upload. The mailboxes must be of one account
	 * that the user may write.
	 *
	 * @throws InvalidArguments
	 * @throws StateMismatch
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.8
	 */
	public function import($params): ArrayObject
	{
		$accountId = $params['accountId'] ?? null;
		$emails = $params['emails'] ?? null;
		if ((!is_array($emails) && !is_object($emails)) || array_diff(array_keys($params), ['accountId', 'ifInState', 'emails'])) {
			throw new InvalidArguments("Email/import takes accountId, ifInState and emails");
		}
		$emails = (array) $emails;
		if (count($emails) > Capabilities::get()->maxObjectsInSet) {
			throw new InvalidArguments("Too many messages, the maximum is " . Capabilities::get()->maxObjectsInSet);
		}
		if (isset($params['ifInState']) && $params['ifInState'] !== $this->getState()) {
			throw new StateMismatch("State mismatch. The server state " . $this->getState() . ' does not match your state ' . $params['ifInState']);
		}

		$result = new ArrayObject(['accountId' => $accountId, 'created' => null, 'notCreated' => null]);

		$writers = [];
		[$result['created'], $result['notCreated']] = $this->addMessages($emails, ['blobId'], function (array $import): Blob {
			$blob = is_string($import['blobId'] ?? null) ? Blob::findReadable($import['blobId']) : null;
			if (!$blob instanceof Blob) {
				throw new InvalidPatch("Unknown blob", ['blobId']);
			}
			return $blob;
		}, $writers);

		foreach ($writers as $accountId => $writer) {
			$writer->close();
			if ($writer->syncNeeded) {
				AccountSync::requestSync(model\EmailAccount::findById($accountId), 0);
			}
		}
		[$result['oldState'], $result['newState']] = EmailIndex::flushWithStates(
			array_map(fn(EmailWriter $writer) => $writer->getIndex(), array_values($writers)),
			fn() => $this->getState()
		);

		return $result;
	}

	/**
	 * Add messages to mailboxes on the IMAP server and to the index, for Email/import and Email/set create
	 *
	 * The mailboxes must be of one account per message, on which the user has "Use account". The permission is checked
	 * before the source is made: a routed blob ID connects to the mail server of its message.
	 *
	 * @param array<string, mixed> $messages By creation ID: mailboxIds, keywords, receivedAt and $properties
	 * @param string[] $properties The other properties a message may have
	 * @param \Closure(array<string, mixed>, model\EmailAccount): Blob $source The MIME source of a message in the account
	 * @param array<int, EmailWriter> $writers By account ID. The caller closes them and writes the index changes.
	 * @return array{array<string, array>|null, array<string, SetError>|null} created and notCreated
	 */
	private function addMessages(array $messages, array $properties, \Closure $source, array &$writers): array
	{
		$created = null;
		$notCreated = null;
		foreach ($messages as $clientId => $message) {
			$message = (array) $message;
			try {
				[$account, $mailboxIds, $keywords, $receivedAt] = $this->validMessage($message, $properties);
				if (!$account->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
					$notCreated[$clientId] = new SetError('forbidden', go()->t("Permission denied"));
					continue;
				}
				$blob = $source($message, $account);
			} catch (InvalidPatch $e) {
				$notCreated[$clientId] = new SetError('invalidProperties', $e->getMessage(), $e->properties);
				continue;
			} catch (\Throwable $e) {
				// eg. the mail server of a message in a routed blob ID can't be reached
				ErrorHandler::logException($e, "Making the source of a new message failed");
				$notCreated[$clientId] = new SetError('serverFail', "The message couldn't be made");
				continue;
			}

			$writer = $writers[(int) $account->id] ??= new EmailWriter($account);
			try {
				$emailId = $writer->import($blob, $mailboxIds, $keywords, $receivedAt);
			} catch (\Throwable $e) {
				ErrorHandler::logException($e, "Adding a message to e-mail account " . $account->id . " failed");
				$emailId = new SetError('serverFail', "The mail server couldn't be reached");
			}
			if ($emailId instanceof SetError) {
				$notCreated[$clientId] = $emailId;
				continue;
			}
			$email = model\Email::findById($emailId);
			$created[$clientId] = [
				'id' => (string) $emailId,
				'blobId' => $email->getBlobId(),
				'threadId' => (string) $email->threadId,
				'size' => (int) $email->size,
			];
		}
		return [$created, $notCreated];
	}

	/**
	 * The mailboxIds, keywords and receivedAt of a new message, from Email/import or Email/set create
	 *
	 * A mailbox that the user may not read is reported as unknown, so it doesn't tell that it exists.
	 *
	 * @param array<string, mixed> $message
	 * @param string[] $properties The other properties the message may have
	 * @return array{model\EmailAccount, int[], string[], \DateTimeInterface}
	 * @throws InvalidPatch
	 */
	private function validMessage(array $message, array $properties): array
	{
		$invalid = array_values(array_diff(array_keys($message), array_merge(['mailboxIds', 'keywords', 'receivedAt'], $properties)));
		if ($invalid) {
			throw new InvalidPatch("Unknown properties", $invalid);
		}

		$mailboxIds = [];
		foreach ((array) ($message['mailboxIds'] ?? []) as $mailboxId => $set) {
			if ($set !== true || !ctype_digit((string) $mailboxId)) {
				throw new InvalidPatch("mailboxIds must have mailbox IDs with the value true", ['mailboxIds']);
			}
			$mailboxIds[] = (int) $mailboxId;
		}
		if (!$mailboxIds || (!is_array($message['mailboxIds']) && !is_object($message['mailboxIds']))) {
			throw new InvalidPatch("A message must be in at least one mailbox", ['mailboxIds']);
		}
		$mailboxIds = array_values(array_unique($mailboxIds));
		// mailbox ID => account ID, of mailboxes that can hold messages
		$accountIds = (new Query())->select('id, emailAccountId')->from('email_mailbox')
			->where('id', 'IN', $mailboxIds)->andWhere('noSelect', '=', 0)->fetchMode(\PDO::FETCH_KEY_PAIR)->all();
		$account = count($accountIds) === count($mailboxIds) && count(array_unique($accountIds)) === 1
			? model\EmailAccount::findById(reset($accountIds)) : null;
		if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new InvalidPatch("Unknown mailbox, or mailboxes of more than one account", ['mailboxIds']);
		}

		$keywords = [];
		if (isset($message['keywords'])) {
			if (!is_array($message['keywords']) && !is_object($message['keywords'])) {
				throw new InvalidPatch("keywords must be an object", ['keywords']);
			}
			foreach ((array) $message['keywords'] as $keyword => $set) {
				if ($set !== true) {
					throw new InvalidPatch("The value of a keyword must be true", ['keywords']);
				}
				$keywords[] = $this->validKeyword((string) $keyword, 'keywords');
			}
		}

		$receivedAt = new DateTime();
		if (isset($message['receivedAt'])) {
			// a UTCDate (RFC 8620), also with fractions of a second like JavaScript's toISOString() gives
			if (!is_string($message['receivedAt']) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z\z/', $message['receivedAt'])) {
				throw new InvalidPatch("receivedAt must be a UTCDate like 2026-12-17T10:00:00Z", ['receivedAt']);
			}
			try {
				$receivedAt = new DateTime($message['receivedAt']);
			} catch (\Exception $e) {
				throw new InvalidPatch("receivedAt must be a UTCDate like 2026-12-17T10:00:00Z", ['receivedAt']);
			}
		}

		return [$account, $mailboxIds, array_values(array_unique($keywords)), $receivedAt];
	}

	/**
	 * Find an e-mail that the user may change
	 *
	 * @param SetError|null $error The error when it's not found: "notFound" without read permission, so it doesn't tell
	 *   that the e-mail exists, "forbidden" below the level
	 * @param int $level {@see model\EmailAccount::LEVEL_DELEGATED} or {@see model\EmailAccount::LEVEL_USE}
	 */
	private function findWritableEmail(string $id, ?SetError &$error, int $level = model\EmailAccount::LEVEL_USE): ?model\Email
	{
		$email = ctype_digit($id) ? model\Email::findById($id) : null;
		if (!$email || !$email->hasPermissionLevel(Acl::LEVEL_READ)) {
			$error = new SetError('notFound');
			return null;
		}
		if (!$email->hasPermissionLevel($level)) {
			$error = new SetError('forbidden', go()->t("Permission denied"));
			return null;
		}
		return $email;
	}

	/**
	 * The keywords of an e-mail after a patch of Email/set
	 *
	 * @param array<string, mixed> $patch eg. ["keywords/$seen" => true] or ["keywords" => ["$seen" => true]]
	 * @return string[] Sorted
	 * @throws InvalidPatch For another property than keywords, or an invalid keyword
	 */
	private function applyKeywordsPatch(model\Email $email, array $patch): array
	{
		$keywords = array_keys((array) $email->getKeywords());

		foreach ($patch as $path => $value) {
			if ($path === 'keywords') {
				if (!is_array($value) && !is_object($value)) {
					throw new InvalidPatch("keywords must be an object", ['keywords']);
				}
				$keywords = [];
				foreach ((array) $value as $keyword => $set) {
					if ($set !== true) {
						throw new InvalidPatch("The value of a keyword must be true", ['keywords']);
					}
					$keywords[] = $this->validKeyword((string) $keyword, 'keywords');
				}
			} else if (str_starts_with($path, 'keywords/')) {
				// a JSON pointer: "~1" is "/" and "~0" is "~"
				$keyword = $this->validKeyword(str_replace(['~1', '~0'], ['/', '~'], substr($path, 9)), $path);
				if ($value === true) {
					$keywords[] = $keyword;
				} else if ($value === null) {
					$keywords = array_diff($keywords, [$keyword]);
				} else {
					throw new InvalidPatch("The value of a keyword must be true or null", [$path]);
				}
			} else {
				throw new InvalidPatch("Only keywords and mailboxIds can be changed", [$path]);
			}
		}

		$keywords = array_values(array_unique($keywords));
		sort($keywords);
		return $keywords;
	}

	/**
	 * The mailboxes of an e-mail after a patch of Email/set
	 *
	 * @param array<string, mixed> $patch eg. ["mailboxIds/12" => true, "mailboxIds/5" => null] or ["mailboxIds" => ["12" => true]]
	 * @return int[] Sorted mailbox IDs of the account of the e-mail
	 * @throws InvalidPatch For another property than mailboxIds, a mailbox of another account, or no mailbox at all
	 */
	private function applyMailboxIdsPatch(model\Email $email, array $patch): array
	{
		$mailboxIds = array_map('intval', array_keys((array) $email->getMailboxIds()));

		foreach ($patch as $path => $value) {
			if ($path === 'mailboxIds') {
				if (!is_array($value) && !is_object($value)) {
					throw new InvalidPatch("mailboxIds must be an object", ['mailboxIds']);
				}
				$mailboxIds = [];
				foreach ((array) $value as $mailboxId => $set) {
					if ($set !== true || !ctype_digit((string) $mailboxId)) {
						throw new InvalidPatch("mailboxIds must have mailbox IDs with the value true", ['mailboxIds']);
					}
					$mailboxIds[] = (int) $mailboxId;
				}
			} else if (str_starts_with($path, 'mailboxIds/')) {
				$mailboxId = substr($path, 11);
				if (!ctype_digit($mailboxId)) {
					throw new InvalidPatch("Invalid mailbox ID", [$path]);
				}
				if ($value === true) {
					$mailboxIds[] = (int) $mailboxId;
				} else if ($value === null) {
					$mailboxIds = array_diff($mailboxIds, [(int) $mailboxId]);
				} else {
					throw new InvalidPatch("The value of a mailbox ID must be true or null", [$path]);
				}
			} else {
				throw new InvalidPatch("Only keywords and mailboxIds can be changed", [$path]);
			}
		}

		$mailboxIds = array_values(array_unique($mailboxIds));
		if (empty($mailboxIds)) {
			throw new InvalidPatch("A message must be in at least one mailbox", ['mailboxIds']);
		}

		// mailboxes of the account of the e-mail, that can hold messages
		$valid = array_map('intval', (new Query())
			->selectSingleValue('id')
			->from('email_mailbox')
			->where(['emailAccountId' => $email->emailAccountId, 'noSelect' => 0])
			->andWhere('id', 'IN', $mailboxIds)
			->all());
		if (count($valid) !== count($mailboxIds)) {
			throw new InvalidPatch("Unknown mailbox", ['mailboxIds']);
		}

		sort($mailboxIds);
		return $mailboxIds;
	}

	/**
	 * @throws InvalidPatch
	 */
	private function validKeyword(string $keyword, string $property): string
	{
		// keywords are case-insensitive, and stored in lower case
		$keyword = strtolower($keyword);
		if (!EmailIndex::isValidKeyword($keyword)) {
			throw new InvalidPatch("Invalid keyword " . json_encode($keyword), [$property]);
		}
		return $keyword;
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

	/**
	 * Handles Email/parse (RFC 8621): messages in blobs as Emails, without the mail server
	 *
	 * For messages that are stored elsewhere, like a copy that is linked to an item. See {@see EmailParser::parse()}.
	 *
	 * @apiParam string[] blobIds Required. At most 10 blobs of messages
	 * @apiPermission Checked in EmailParser::parse(): read permission on each blob (Blob::findReadable()). A blob the user may not read is in notFound.
	 * @apiReadOnly
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-4.9
	 */
	public function parse(array $params): ArrayObject
	{
		return new ArrayObject(EmailParser::parse($params));
	}

	/**
	 * A copy of a message without its attachments, as a blob
	 *
	 * Each attachment is replaced by a short text saying that it was deleted; the headers and the other parts stay, see
	 * {@see AttachmentRemover}. The message itself isn't changed: to replace it, add the blob with Email/import to the
	 * mailboxes of the message, with its keywords and receivedAt, and destroy the message with Email/set.
	 *
	 * @apiParam string emailId Required. The message
	 * @apiPermission Checked in Blob::findReadable(): read permission on the message. Replacing it needs the
	 *   permissions of Email/import and Email/set.
	 * @apiReadOnly
	 * @return ArrayObject With blobId, null when the message has no attachments, and removed: the number of attachments
	 * @throws InvalidArguments When the message is signed or encrypted
	 * @throws NotFound
	 */
	public function withoutAttachments(array $params): ArrayObject
	{
		if (array_diff(array_keys($params), ['accountId', 'emailId']) || !isset($params['emailId']) || !ctype_digit((string) $params['emailId'])) {
			throw new InvalidArguments("Email/withoutAttachments takes emailId");
		}
		$message = Blob::findReadable('community-email-message-' . $params['emailId']);
		if (!$message) {
			throw new NotFound("Message not found");
		}

		[$source, $removed] = AttachmentRemover::remove($message->getFile()->getContents());
		if (!$removed) {
			return new ArrayObject(['blobId' => null, 'removed' => 0]);
		}

		$blob = Blob::fromString($source);
		$blob->name = $message->name;
		$blob->type = 'message/rfc822';
		if (!$blob->save()) {
			throw new \Exception("The message could not be saved");
		}
		return new ArrayObject(['blobId' => $blob->id, 'removed' => $removed]);
	}

	/**
	 * Process the calendar invitation, cancellation or reply of a message, as the old e-mail module does when it shows
	 * the message
	 *
	 * The iCalendar attachment is processed for the user who calls this, with {@see Scheduler::handleItip()}: when the
	 * user is invited, or organizes the event of a reply, the event in the user's calendar is added or updated. The
	 * client shows the buttons to respond with the event. Unlike the old module it isn't processed for the owner of a
	 * shared account: that would put events in the calendar of another user and show them to the caller.
	 *
	 * @apiParam string emailId Required. The message
	 * @apiPermission Read permission on the message (its e-mail account) and access to the calendar module. The event
	 *   goes in the calendar of the user who calls it.
	 * @return ArrayObject With "itip": null when the message has no event or the calendar module isn't available, else
	 *   method, event, feedback, recurrenceId, status and alreadyProcessed as {@see Scheduler::handleItip()} returns them
	 * @throws InvalidArguments
	 * @throws NotFound
	 */
	public function invitation(array $params): ArrayObject
	{
		if (array_diff(array_keys($params), ['accountId', 'emailId']) || !isset($params['emailId']) || !ctype_digit((string) $params['emailId'])) {
			throw new InvalidArguments("Email/invitation takes emailId");
		}
		$email = model\Email::findById($params['emailId']);
		if (!$email || !$email->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new NotFound("Message not found");
		}
		if (!Module::isAvailableFor('community', 'calendar')) {
			return new ArrayObject(['itip' => null]);
		}

		$reader = new EmailBodyReader();
		try {
			$vcalendar = $reader->readInvitation($email);
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Reading the invitation of e-mail " . $email->id . " failed");
			$vcalendar = null;
		} finally {
			$reader->close();
		}
		if (!$vcalendar) {
			return new ArrayObject(['itip' => null]);
		}

		$from = $email->getFrom()[0] ?? ['email' => '', 'name' => null];
		$itip = Scheduler::handleItip($vcalendar, go()->getUserId(), (object) ['email' => $from['email'], 'name' => $from['name'] ?? null]);
		return new ArrayObject(['itip' => $itip ?: null]);
	}

	/**
	 * Fill an e-mail template for a message that the user writes
	 *
	 * The tags of the template are filled with the contact the message is written to, the identity it's sent from and
	 * the current user, see {@see TemplateFiller}. Without "templateId" the default template of the account of the
	 * identity is filled, or else the default of the user; "templateId" is null in the response when there's none.
	 * The images of "html" are "cid:<blobId>" URLs of the blobs in "inline". "{body}" is left for the text that the
	 * message starts with.
	 *
	 * @apiParam string identityId Required. The identity the message is sent from
	 * @apiParam string templateId The template. Without it the default template.
	 * @apiParam string contactId The contact the message is written to
	 * @apiParam string to The address the message is written to: its contact fills the template when there's no contactId
	 * @apiPermission Checked in Email::fillTemplate(): read permission on the template (Templates::findReadable()), "Use account" on the account of the identity, and read permission on the contact, which is left out otherwise.
	 * @apiReadOnly
	 * @throws InvalidArguments|NotFound
	 */
	public function fillTemplate(array $params): ArrayObject
	{
		if (array_diff(array_keys($params), ['accountId', 'identityId', 'templateId', 'contactId', 'to'])) {
			throw new InvalidArguments("Email/fillTemplate takes identityId, templateId, contactId and to");
		}
		$identity = isset($params['identityId']) && is_scalar($params['identityId']) ? model\Identity::findById($params['identityId']) : null;
		$account = $identity ? model\EmailAccount::findById($identity->getEmailAccountId()) : null;
		if (!$account || !$account->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
			throw new NotFound("Identity not found");
		}

		if (isset($params['templateId'])) {
			$template = is_scalar($params['templateId']) ? Templates::findReadable((string) $params['templateId']) : null;
			if (!$template) {
				throw new NotFound("Template not found");
			}
		} else {
			$template = Templates::default((int) $account->id);
			if (!$template) {
				return new ArrayObject(['templateId' => null]);
			}
		}

		$contact = TemplateFiller::findContact(
			isset($params['contactId']) && is_scalar($params['contactId']) ? (string) $params['contactId'] : null,
			isset($params['to']) && is_string($params['to']) ? $params['to'] : null
		);

		return new ArrayObject(['templateId' => $template->id, 'name' => $template->name] +
			TemplateFiller::fill($template, $identity, $contact));
	}

	/**
	 * Send the read notification that a message asks for in its Disposition-Notification-To header (RFC 8098)
	 *
	 * The address is read from the message on the server, never taken from the client. The notification is sent from
	 * the identity that the message was sent to, else the default identity of the account. The message gets the keyword
	 * "$mdnsent" (RFC 9007), so it isn't sent twice. To not send one, set that keyword with Email/set.
	 *
	 * @apiParam string emailId Required. The message that was displayed
	 * @apiPermission Read permission on the message and "Use account" on its e-mail account, which the notification is sent from
	 * @return ArrayObject With "sent": true, or false when it was sent before
	 * @throws InvalidArguments When the message doesn't ask for a read notification
	 * @throws NotFound|Forbidden
	 */
	public function sendReadNotification(array $params): ArrayObject
	{
		if (array_diff(array_keys($params), ['accountId', 'emailId']) || !isset($params['emailId']) || !ctype_digit((string) $params['emailId'])) {
			throw new InvalidArguments("Email/sendReadNotification takes emailId");
		}
		$email = model\Email::findById($params['emailId']);
		if (!$email || !$email->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new NotFound("Message not found");
		}
		$account = model\EmailAccount::findById($email->emailAccountId);
		if (!$account || !$account->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
			throw new Forbidden(go()->t("Permission denied"));
		}
		if (isset(((array) $email->getKeywords())[ReadNotification::KEYWORD])) {
			return new ArrayObject(['sent' => false]);
		}

		$property = 'header:Disposition-Notification-To:asAddresses';
		$reader = new EmailBodyReader();
		try {
			$header = $reader->readHeaders($email, [$property => HeaderForm::parse($property)])[$property];
		} finally {
			$reader->close();
		}
		$recipients = ReadNotification::recipients($header);
		if (!$recipients) {
			throw new InvalidArguments("The message doesn't ask for a read notification");
		}
		$identities = model\Identity::find()->where('account_id', '=', $account->id)->all();
		$identity = ReadNotification::identity($email, $identities);
		if (!$identity) {
			throw new InvalidArguments("The e-mail account has no identity to send from");
		}

		$mailer = (new Mailer())->setEmailAccount($account);
		if (!$mailer->sendMime(ReadNotification::build($email, $identity, $recipients))) {
			throw new \Exception("The read notification wasn't sent");
		}

		$result = $this->set(['update' => [(string) $email->id => ['keywords/' . ReadNotification::KEYWORD => true]]]);
		if (!empty($result['notUpdated'])) {
			// it was sent: the client shouldn't offer to send it again, but it doesn't fail
			ErrorHandler::log("The read notification of e-mail " . $email->id . " was sent, but the keyword couldn't be set: " . json_encode($result['notUpdated']));
		}
		return new ArrayObject(['sent' => true]);
	}

	/**
	 * Senders that no one writes to, as LIKE patterns, left out of {@see addresses()}
	 */
	private const AUTOMATED_SENDERS = ['noreply@%', 'no-reply@%', 'no_reply@%', 'donotreply@%', 'do-not-reply@%', 'mailer-daemon@%', 'postmaster@%', 'bounce%@%'];

	/**
	 * The addresses that the user wrote to or received mail from, for the autocomplete of recipients, in the e-mail
	 * accounts that the user may read: the recipients of the messages in the sent mailboxes, and the senders of the
	 * messages in the other mailboxes, except drafts, spam, trash and "All Mail", which has the sent messages too. The
	 * user's own identities and senders like noreply@ and mailer-daemon@ are left out. It finds the addresses or names
	 * that start with the text, not a later word of the name, so the indexes on email and name are used. The addresses
	 * the user wrote to come first, then the most used, with the name they had most recently.
	 *
	 * @apiParam string text Required, at least 2 characters
	 * @apiParam int limit At most 50, 10 by default
	 * @apiPermission Checked here: only the messages of the e-mail accounts that the user may read (EmailAccount
	 *   permissionLevel read), like Email/query
	 * @apiReadOnly
	 * @return ArrayObject With "list": [{"name": string|null, "email": string}]
	 * @throws InvalidArguments
	 */
	public function addresses(array $params): ArrayObject
	{
		if (array_diff(array_keys($params), ['accountId', 'text', 'limit']) || !is_string($params['text'] ?? null)) {
			throw new InvalidArguments("Give text, and limit optionally");
		}
		$text = trim($params['text']);
		$limit = max(1, min(50, (int) ($params['limit'] ?? 10)));
		if (mb_strlen($text) < 2) {
			return new ArrayObject(['list' => []]);
		}

		$accountIds = model\EmailAccount::find()
			->selectSingleValue('em_accounts.id')
			->filter(['permissionLevel' => Acl::LEVEL_READ])
			->all();
		if (empty($accountIds)) {
			return new ArrayObject(['list' => []]);
		}

		$like = addcslashes($text, '%_\\') . '%';
		$query = go()->getDbConnection()
			// STRAIGHT_JOIN: start with the addresses that match, through the indexes on email and name. For a text that
			// many messages match, the database would read all of email_map first otherwise.
			// The name it had most recently: GROUP_CONCAT skips NULL. A message in several mailboxes counts once.
			->select("STRAIGHT_JOIN a.email, SUBSTRING_INDEX(GROUP_CONCAT(NULLIF(a.name, '') ORDER BY e.receivedAt DESC SEPARATOR '\\n'), '\\n', 1) AS name, "
				. "MAX(m.role = 'sent') AS wrote, COUNT(DISTINCT e.id) AS uses, MAX(e.receivedAt) AS lastUsed")
			->from('email_address', 'a')
			->join('email_map', 'p', 'p.emailId = a.emailId')
			->join('email_mailbox', 'm', 'm.id = p.mailboxId')
			->join('email_email', 'e', 'e.id = a.emailId')
			->where('m.emailAccountId', 'IN', $accountIds)
			->andWhere((new \go\core\db\Criteria())
				->where((new \go\core\db\Criteria())
					->where('m.role', '=', 'sent')
					->andWhere('a.type', 'IN', [EmailIndex::ADDRESS_TO, EmailIndex::ADDRESS_CC, EmailIndex::ADDRESS_BCC]))
				->orWhere((new \go\core\db\Criteria())
					->where('(m.role IS NULL OR m.role NOT IN (\'sent\', \'drafts\', \'junk\', \'trash\', \'all\'))')
					->andWhere('a.type', '=', EmailIndex::ADDRESS_FROM)))
			->andWhere('a.email', '!=', '');
		foreach (self::AUTOMATED_SENDERS as $sender) {
			$query->andWhere('a.email', 'NOT LIKE', $sender);
		}
		$own = go()->getDbConnection()->selectSingleValue('email')->from('em_aliases')->where('account_id', 'IN', $accountIds)->all();
		if (!empty($own)) {
			$query->andWhere('a.email', 'NOT IN', $own);
		}
		$rows = $query
			->andWhere((new \go\core\db\Criteria())
				->where('a.email', 'LIKE', $like)
				->orWhere('a.name', 'LIKE', $like))
			->groupBy(['a.email'])
			->orderBy(['wrote' => 'DESC', 'uses' => 'DESC', 'lastUsed' => 'DESC'])
			->limit($limit)
			->all();

		$list = array_map(fn(array $row) => ['name' => $row['name'] ?: null, 'email' => $row['email']], $rows);
		return new ArrayObject(['list' => $list]);
	}

	/**
	 * Change or delete all messages that a filter finds, like all results of a search, also those a client didn't load
	 *
	 * The messages are found as with Email/query, which only finds the messages the user may read, and changed with
	 * Email/set in parts, which checks every message. Returns the numbers updated and notUpdated, or destroyed and
	 * notDestroyed.
	 *
	 * @apiParam object filter Required, not empty. The filter of Email/query
	 * @apiParam object update The patch of Email/set for every message, like {"mailboxIds": {"5": true}} or {"keywords/$seen": true}
	 * @apiParam bool destroy Delete the messages for good, instead of update
	 * @apiPermission Checked in Email/set (Email::set()) for every message, like "Use account" on its e-mail account to move or delete it. Email/query finds only the messages the user may read.
	 * @throws InvalidArguments
	 */
	public function setAll(array $params): ArrayObject
	{
		if (array_diff(array_keys($params), ['accountId', 'filter', 'update', 'destroy'])) {
			throw new InvalidArguments("Email/setAll takes filter and update or destroy");
		}
		// not every message of the user by mistake
		if (empty($params['filter']) || !is_array($params['filter'])) {
			throw new InvalidArguments("Email/setAll needs a filter");
		}
		$update = $params['update'] ?? null;
		$destroy = !empty($params['destroy']);
		if ($destroy === isset($update) || (isset($update) && (!is_array($update) || !$update))) {
			throw new InvalidArguments("Email/setAll takes either a patch in update or destroy");
		}

		$ids = (array) $this->defaultQuery(['filter' => $params['filter']])['ids'];
		return $destroy
			? SetInParts::run($ids, fn(array $chunk) => ['destroy' => $chunk], 'destroyed', 'notDestroyed')
			: SetInParts::run($ids, fn(array $chunk) => ['update' => array_fill_keys($chunk, $update)], 'updated', 'notUpdated');
	}
}
