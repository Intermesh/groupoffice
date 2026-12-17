<?php

namespace go\modules\community\email\controller;

use go\core\ErrorHandler;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\SetError;
use go\core\model\Acl;
use go\core\orm\Query;
use go\core\util\ArrayObject;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\model;
use go\modules\community\email\sync\AccountSync;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\write\EmailWriter;
use go\modules\community\email\write\InvalidPatch;

/**
 * The JMAP methods of messages (RFC 8621)
 *
 * Reading needs read permission on the e-mail account of the message, changing it write permission. The body is read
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
	 * Handles Email/set
	 *
	 * An update may change "keywords", as a whole or per keyword ("keywords/$seen"). The other properties of an Email
	 * can't be changed (RFC 8621). Creating and destroying aren't supported yet.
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

		$result = new ArrayObject([
			'accountId' => $p['accountId'],
			'created' => null,
			'updated' => null,
			'destroyed' => null,
			'notCreated' => null,
			'notUpdated' => null,
			'notDestroyed' => null,
		]);

		foreach (array_keys($p['create']) as $clientId) {
			$result['notCreated'][$clientId] = new SetError('forbidden', "Creating messages isn't supported yet");
		}
		foreach ($p['destroy'] as $id) {
			$result['notDestroyed'][$id] = new SetError('forbidden', "Destroying messages isn't supported yet");
		}

		// account ID => [e-mail ID => keywords]
		$keywords = [];
		$accounts = [];
		foreach ($p['update'] as $id => $patch) {
			$email = $this->findWritableEmail((string) $id, $error);
			if (!$email) {
				$result['notUpdated'][$id] = $error;
				continue;
			}
			try {
				$keywords[$email->emailAccountId][$email->id] = $this->applyKeywordsPatch($email, (array) $patch);
			} catch (InvalidPatch $e) {
				$result['notUpdated'][$id] = new SetError('invalidProperties', $e->getMessage(), $e->properties);
				continue;
			}
			$accounts[$email->emailAccountId] ??= model\EmailAccount::findById($email->emailAccountId);
		}

		$indexes = [];
		foreach ($keywords as $accountId => $accountKeywords) {
			$writer = new EmailWriter($accounts[$accountId]);
			try {
				$errors = $writer->setKeywords($accountKeywords);
			} catch (\Throwable $e) {
				ErrorHandler::logException($e, "Changing messages of e-mail account " . $accountId . " failed");
				$errors = array_fill_keys(array_keys($accountKeywords), new SetError('serverFail', "The mail server couldn't be reached"));
			}
			$writer->close();
			$indexes[] = $writer->getIndex();

			foreach (array_keys($accountKeywords) as $emailId) {
				if (isset($errors[$emailId])) {
					$result['notUpdated'][$emailId] = $errors[$emailId];
				} else {
					$result['updated'][$emailId] = null;
				}
			}
		}

		[$result['oldState'], $result['newState']] = EmailIndex::flushWithStates($indexes, fn() => $this->getState());

		return $result;
	}

	/**
	 * Find an e-mail that the user may change
	 *
	 * @param SetError|null $error The error when it's not found: "notFound" without read permission, so it doesn't tell
	 *   that the e-mail exists, "forbidden" with read permission only
	 */
	private function findWritableEmail(string $id, ?SetError &$error): ?model\Email
	{
		$email = ctype_digit($id) ? model\Email::findById($id) : null;
		if (!$email || !$email->hasPermissionLevel(Acl::LEVEL_READ)) {
			$error = new SetError('notFound');
			return null;
		}
		if (!$email->hasPermissionLevel(Acl::LEVEL_WRITE)) {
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
				throw new InvalidPatch("Only keywords can be changed", [$path]);
			}
		}

		$keywords = array_values(array_unique($keywords));
		sort($keywords);
		return $keywords;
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
}
