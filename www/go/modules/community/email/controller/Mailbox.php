<?php

namespace go\modules\community\email\controller;

use go\core\ErrorHandler;
use go\core\exception\InvalidPropertyValue;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\SetError;
use go\core\model\Acl;
use go\core\jmap\Entity;
use go\core\util\ArrayObject;
use go\core\util\JSON;
use go\modules\community\email\model;
use go\modules\community\email\sync\AccountSync;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\write\MailboxWriter;

/**
 * The JMAP methods of mailboxes (RFC 8621)
 *
 * Reading needs read permission on the e-mail account of the mailbox, changing it "Use account"
 * ({@see model\EmailAccount::LEVEL_USE}).
 *
 * @extends EntityController<model\Mailbox>
 */
class Mailbox extends EntityController
{
	use ManagedAccountTrait;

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
	 * Handles Mailbox/set
	 *
	 * Works like {@see EntityController::defaultSet()}: the client's values are set with setValues() or a JSON patch,
	 * so the model decides what a client may set, and canCreate(), canUpdate() and canDestroy() check the permission.
	 * It differs in two ways:
	 *
	 * - A mailbox isn't saved, but created, renamed, moved, (un)subscribed or deleted on the IMAP server, and then in the
	 *   index, by {@see MailboxWriter}.
	 * - Like {@see Email::set()} it doesn't hold a lock during the IMAP commands; the states are taken around the change
	 *   log ({@see EmailIndex::flushWithStates()}).
	 *
	 * A mailbox with a role (inbox, trash, ...) can't be renamed, moved or deleted, and a new mailbox gets no role. A
	 * parent may be a mailbox created earlier in the same call ("#clientId"). The argument onDestroyRemoveEmails is
	 * supported.
	 *
	 * The properties of the user, isFavorite, favoriteName and showOnStartPage, are saved without the mail server, and need
	 * read permission only when nothing else changes.
	 *
	 * @apiPermission "Use account" on the e-mail account of the mailbox, checked in canCreate(), canUpdate() and
	 *   canDestroy(); read permission for a change of only the properties of the user (isFavorite, favoriteName,
	 *   showOnStartPage); without read permission a mailbox or account is unknown.
	 * @throws InvalidArguments
	 * @throws StateMismatch
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-2.5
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

		/** @var array<int, MailboxWriter> $writers By account ID */
		$writers = [];
		/** @var array<string, int> $createdIds Mailbox ID by client ID, for "#clientId" references */
		$createdIds = [];

		$run = function (int $accountId, \Closure $operation) use (&$writers): mixed {
			$writers[$accountId] ??= new MailboxWriter(model\EmailAccount::findById($accountId));
			try {
				return $operation($writers[$accountId]);
			} catch (\Throwable $e) {
				ErrorHandler::logException($e, "Changing mailboxes of e-mail account " . $accountId . " failed");
				return new SetError('serverFail', "The mail server couldn't be reached");
			}
		};

		foreach ($p['create'] as $clientId => $properties) {
			$properties = (array) $properties;
			if (isset($properties['parentId'])) {
				$properties['parentId'] = $this->resolveId((string) $properties['parentId'], $createdIds);
			}
			try {
				/** @var model\Mailbox $mailbox */
				$mailbox = $this->create($properties);
			} catch (InvalidPropertyValue $e) {
				$result['notCreated'][$clientId] = $this->invalidValueError($e);
				continue;
			} catch (\InvalidArgumentException $e) {
				$result['notCreated'][$clientId] = new SetError('invalidProperties', $e->getMessage());
				continue;
			}

			$parent = $this->findParent($mailbox, $error);
			if ($error) {
				$result['notCreated'][$clientId] = $error;
				continue;
			}
			if (!$this->canCreate($mailbox)) {
				$result['notCreated'][$clientId] = new SetError('forbidden', go()->t("Permission denied"));
				continue;
			}

			$id = $run((int) $mailbox->emailAccountId, fn(MailboxWriter $writer) => $writer->create(
				$mailbox->name,
				$parent ? $writer->findRow((int) $parent->id) : null,
				$mailbox->isSubscribed
			));
			if ($id instanceof SetError) {
				$result['notCreated'][$clientId] = $id;
				continue;
			}
			$createdIds[$clientId] = $id;

			// the server-set properties, as in defaultSet()
			$diff = (new ArrayObject(model\Mailbox::findById($id)->toArray()))->diff($properties);
			$diff['id'] = (string) $id;
			$result['created'][$clientId] = $diff;
		}

		foreach ($p['update'] as $id => $properties) {
			$id = (string) $id;
			$properties = (array) $properties;
			$mailbox = $this->getEntity($id);
			if (!$mailbox) {
				$result['notUpdated'][$id] = new SetError('notFound', go()->t("Item not found"));
				continue;
			}
			if (isset($properties['parentId'])) {
				$properties['parentId'] = $this->resolveId((string) $properties['parentId'], $createdIds);
			}

			$clientProps = JSON::patch($mailbox->toArray(), $properties);
			try {
				/** @var model\Mailbox $mailbox */
				$mailbox = JSON::patch($mailbox, $properties);
			} catch (InvalidPropertyValue $e) {
				$result['notUpdated'][$id] = $this->invalidValueError($e);
				continue;
			} catch (\InvalidArgumentException $e) {
				$result['notUpdated'][$id] = new SetError('invalidProperties', $e->getMessage());
				continue;
			}

			// the properties of the user, like isFavorite, need read permission only, which getEntity() checked, and no
			// mail server
			$modified = array_keys($mailbox->getModified());
			$userModified = array_values(array_intersect($modified, model\Mailbox::getUserProperties()));
			if ($userModified && count($userModified) === count($modified)) {
				$error = $this->saveUserProperties($id, $mailbox, $userModified);
				if ($error) {
					$result['notUpdated'][$id] = $error;
					continue;
				}
				$diff = (new ArrayObject(model\Mailbox::findById($id)->toArray()))->diff($clientProps);
				$result['updated'][$id] = empty($diff) ? null : $diff;
				continue;
			}

			if (!$this->canUpdate($mailbox)) {
				$result['notUpdated'][$id] = new SetError('forbidden', go()->t("Permission denied"));
				continue;
			}
			if ($mailbox->isModified('emailAccountId')) {
				$result['notUpdated'][$id] = new SetError('invalidProperties', "A mailbox can't be moved to another account", ['emailAccountId']);
				continue;
			}
			$moves = $mailbox->isModified('parentId');
			$renames = $mailbox->isModified('name');
			if (($moves || $renames) && $mailbox->getRole() !== null) {
				$result['notUpdated'][$id] = new SetError('forbidden', "A mailbox with a role can't be renamed or moved");
				continue;
			}
			$error = null;
			$parent = $moves ? $this->findParent($mailbox, $error) : false;
			if ($moves && $error) {
				$result['notUpdated'][$id] = $error;
				continue;
			}

			$error = $run((int) $mailbox->emailAccountId, fn(MailboxWriter $writer) => $writer->update(
				$writer->findRow((int) $mailbox->id),
				$renames ? $mailbox->name : null,
				$parent instanceof model\Mailbox ? $writer->findRow((int) $parent->id) : $parent,
				$mailbox->isModified('isSubscribed') ? $mailbox->isSubscribed : null
			));
			if ($error) {
				$result['notUpdated'][$id] = $error;
				continue;
			}
			// after the mail server, so nothing is saved when that fails
			if ($userModified && ($error = $this->saveUserProperties($id, $mailbox, $userModified))) {
				$result['notUpdated'][$id] = $error;
				continue;
			}

			// the properties that changed otherwise than the client asked, as in defaultSet()
			$entityProps = new ArrayObject(model\Mailbox::findById($id)->toArray());
			$diff = $entityProps->diff($clientProps);
			$result['updated'][$id] = empty($diff) ? null : $diff;
		}

		foreach ($p['destroy'] as $id) {
			$id = (string) $id;
			$mailbox = $this->getEntity($id);
			if (!$mailbox) {
				$result['notDestroyed'][$id] = new SetError('notFound', go()->t("Item not found"));
				continue;
			}
			if (!$this->canDestroy($mailbox)) {
				$result['notDestroyed'][$id] = new SetError('forbidden', go()->t("Permission denied"));
				continue;
			}
			if ($mailbox->getRole() !== null) {
				$result['notDestroyed'][$id] = new SetError('forbidden', "A mailbox with a role can't be deleted");
				continue;
			}
			$error = $run((int) $mailbox->emailAccountId, fn(MailboxWriter $writer) => $writer->destroy(
				$writer->findRow((int) $mailbox->id),
				!empty($p['onDestroyRemoveEmails'])
			));
			if ($error) {
				$result['notDestroyed'][$id] = $error;
			} else {
				$result['destroyed'][] = $id;
			}
		}

		foreach ($writers as $writer) {
			$writer->close();
		}
		[$result['oldState'], $result['newState']] = EmailIndex::flushWithStates(
			array_map(fn(MailboxWriter $writer) => $writer->getIndex(), array_values($writers)),
			fn() => $this->getState()
		);

		return $result;
	}

	/**
	 * A new mailbox is subscribed unless the client says otherwise
	 */
	protected function create(array $properties): Entity
	{
		$mailbox = new model\Mailbox();
		$mailbox->isSubscribed = true;
		$mailbox->setValues($properties);
		return $mailbox;
	}

	/**
	 * Changing mailboxes needs "Use account" on the e-mail account
	 *
	 * For a new mailbox the account is set from its parent first, by {@see findParent()}.
	 */
	protected function canCreate(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(model\EmailAccount::LEVEL_USE);
	}

	protected function canUpdate(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(model\EmailAccount::LEVEL_USE);
	}

	protected function canDestroy(Entity $entity): bool
	{
		return $entity->hasPermissionLevel(model\EmailAccount::LEVEL_USE);
	}

	/**
	 * The parent of a new or moved mailbox, and for a new one its account
	 *
	 * The parent must be readable and in the same account; a new mailbox gets the account of its parent, so the
	 * permission is checked on the account the mailbox is created in. A mailbox without a parent needs an account that
	 * the user can read.
	 *
	 * @param SetError|null $error invalidProperties when the parent or account is unknown or in another account
	 * @return model\Mailbox|null Null for the root
	 */
	private function findParent(model\Mailbox $mailbox, ?SetError &$error): ?model\Mailbox
	{
		$error = null;
		if (!isset($mailbox->parentId)) {
			$account = isset($mailbox->emailAccountId) ? model\EmailAccount::findById($mailbox->emailAccountId) : null;
			if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
				$error = new SetError('invalidProperties', "An emailAccountId or parentId is required", ['emailAccountId']);
			}
			return null;
		}

		$parent = ctype_digit((string) $mailbox->parentId) ? $this->getEntity($mailbox->parentId) : null;
		if (!$parent || ($mailbox->isNew() && isset($mailbox->emailAccountId) && $mailbox->emailAccountId != $parent->emailAccountId)
			|| (!$mailbox->isNew() && $parent->emailAccountId != $mailbox->emailAccountId)) {
			$error = new SetError('invalidProperties', "Unknown parent", ['parentId']);
			return null;
		}
		if (!$parent->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
			$error = new SetError('forbidden', go()->t("Permission denied"));
			return null;
		}
		$mailbox->emailAccountId = $parent->emailAccountId;
		return $parent;
	}

	/**
	 * A mailbox ID, or the ID of a mailbox created earlier in the same call for "#clientId"
	 *
	 * @param array<string, int> $createdIds
	 */
	private function resolveId(string $id, array $createdIds): string
	{
		return str_starts_with($id, '#') ? (string) ($createdIds[substr($id, 1)] ?? '') : $id;
	}

	/**
	 * Save the properties of the user, like isFavorite, on the stored mailbox. The patched mailbox itself is never saved:
	 * its other properties change on the mail server first, see {@see MailboxWriter}.
	 *
	 * @param string[] $properties The names of the user properties to save
	 * @return SetError|null
	 */
	private function saveUserProperties(string $id, model\Mailbox $patched, array $properties): ?SetError
	{
		$mailbox = model\Mailbox::findById($id);
		$mailbox->setValues($patched->toArray($properties));
		if (!$mailbox->save()) {
			return new SetError('invalidProperties', $mailbox->getValidationErrorsAsString(), array_keys($mailbox->getValidationErrors()));
		}
		return null;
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

	/**
	 * The rights of RFC 4314 that the IMAP ACL methods take: l lookup, r read, s keep seen, w write flags, i insert,
	 * p post, k create mailboxes, x delete the mailbox, t delete messages, e expunge, a administer
	 */
	const IMAP_RIGHT_LETTERS = 'lrswipkxtea';

	/**
	 * Who the IMAP server shares a mailbox with, and their rights (GETACL, RFC 4314)
	 *
	 * Arguments: mailboxId. Returns mailboxId and acl: a list of {identifier, rights}, like
	 * [{"identifier": "anne@example.com", "rights": "lrswipkxtea"}]. The identifiers are logins of the mail server, not
	 * users of GroupOffice.
	 *
	 * @apiPermission Checked in Mailbox::managedMailbox(): manage permission on the e-mail account of the mailbox. The
	 *   mail server checks the right "a" of the IMAP user on the mailbox.
	 * @apiReadOnly
	 * @throws InvalidArguments When the mailbox isn't found or the user may not manage its account
	 * @throws \Exception When the server can't be reached or refuses it
	 */
	public function getImapAcl(array $params): ArrayObject
	{
		[$mailbox, $account] = $this->managedMailbox($params);
		$imap = self::imapMailbox($mailbox, $account);
		try {
			$acl = $imap->getAcl();
		} finally {
			$imap->getConnection()->disconnect();
		}
		if ($acl === false) {
			throw new \Exception("The mail server doesn't share this mailbox: it has no ACL or the right to administer it is missing");
		}
		return new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'mailboxId' => (string) $mailbox->id,
			'acl' => array_map(fn(array $entry) => ['identifier' => $entry['identifier'], 'rights' => $entry['permissions']], $acl),
		]);
	}

	/**
	 * Share a mailbox with a user of the mail server, change their rights or stop sharing (SETACL and DELETEACL)
	 *
	 * Arguments: mailboxId, identifier (a login of the mail server) and rights: letters of {@see IMAP_RIGHT_LETTERS},
	 * or "" to stop sharing. The rights of the account's own login can't be changed, so the account can't lock itself
	 * out. Returns the new acl, as {@see getImapAcl()}.
	 *
	 * @apiPermission Checked in Mailbox::managedMailbox(): manage permission on the e-mail account of the mailbox. The
	 *   mail server checks the right "a" of the IMAP user on the mailbox.
	 * @throws InvalidArguments For an invalid identifier or rights, or when the mailbox isn't found or the user may not
	 *   manage its account
	 * @throws \Exception When the server can't be reached or refuses it
	 */
	public function setImapAcl(array $params): ArrayObject
	{
		$identifier = $params['identifier'] ?? null;
		$rights = $params['rights'] ?? null;
		if (!is_string($identifier) || trim($identifier) === '' || strlen($identifier) > 255 || preg_match('/[\x00-\x1f\x7f]/', $identifier)) {
			throw new InvalidArguments("identifier must be a login of the mail server");
		}
		if (!is_string($rights) || strspn($rights, self::IMAP_RIGHT_LETTERS) !== strlen($rights)) {
			throw new InvalidArguments("rights must be letters of " . self::IMAP_RIGHT_LETTERS);
		}

		[$mailbox, $account] = $this->managedMailbox($params);
		if (strcasecmp(trim($identifier), (string) $account->getUsername()) === 0) {
			throw new InvalidArguments("The rights of the account itself can't be changed");
		}
		$imap = self::imapMailbox($mailbox, $account);
		try {
			// each letter once, in the order of the RFC
			$rights = implode('', array_filter(str_split(self::IMAP_RIGHT_LETTERS), fn(string $l) => str_contains($rights, $l)));
			$ok = $rights === '' ? $imap->deleteAcl($identifier) : $imap->setAcl($identifier, $rights);
			if (!$ok) {
				throw new \Exception("The mail server refused to change the rights of " . $identifier);
			}
			$acl = $imap->getAcl();
		} finally {
			$imap->getConnection()->disconnect();
		}
		return new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'mailboxId' => (string) $mailbox->id,
			'acl' => $acl === false ? [] : array_map(fn(array $entry) => ['identifier' => $entry['identifier'], 'rights' => $entry['permissions']], $acl),
		]);
	}

	/**
	 * Delete all messages of the trash or the spam mailbox for good
	 *
	 * Arguments: mailboxId, of a mailbox with the role trash or junk. The messages are destroyed as with Email/set, in
	 * parts, so a message is also removed from the other mailboxes it's in. Returns destroyed and notDestroyed, the
	 * numbers of messages.
	 *
	 * @apiParam string mailboxId The trash or spam mailbox
	 * @apiPermission Checked in Email/set (Email::set()) for every message: "Use account" on the e-mail account. The
	 *   mailbox must be readable and its role trash or junk.
	 * @throws InvalidArguments When the mailbox isn't found or isn't the trash or spam mailbox
	 */
	public function empty(array $params): ArrayObject
	{
		$mailbox = $this->readableMailbox($params);
		if (!in_array($mailbox->getRole(), ['trash', 'junk'], true)) {
			throw new InvalidArguments("Only the trash and the spam mailbox can be emptied");
		}
		$ids = (new \go\core\db\Query())
			->selectSingleValue('emailId')
			->from('email_map')
			->where('mailboxId', '=', $mailbox->id)
			->all();
		return $this->setInParts($ids, fn(array $chunk) => ['destroy' => $chunk], 'destroyed', 'notDestroyed');
	}

	/**
	 * Mark all messages of a mailbox as read
	 *
	 * Arguments: mailboxId. The unread messages get the keyword $seen as with Email/set, in parts. Returns updated and
	 * notUpdated, the numbers of messages.
	 *
	 * @apiParam string mailboxId The mailbox
	 * @apiPermission Checked in Email/set (Email::set()) for every message: "Delegated" on the e-mail account
	 * @throws InvalidArguments When the mailbox isn't found
	 */
	public function markRead(array $params): ArrayObject
	{
		$mailbox = $this->readableMailbox($params);
		$ids = (new \go\core\db\Query())
			->selectSingleValue('m.emailId')
			->from('email_map', 'm')
			->join('email_keyword', 'k', "k.emailId = m.emailId AND k.keyword = '\$seen'", 'LEFT')
			->where('m.mailboxId', '=', $mailbox->id)
			->andWhere('k.emailId', 'IS', null)
			->all();
		return $this->setInParts($ids, fn(array $chunk) => ['update' => array_fill_keys($chunk, ['keywords/$seen' => true])], 'updated', 'notUpdated');
	}

	/**
	 * Run Email/set on many messages, in parts of at most maxObjectsInSet
	 *
	 * @param array<int|string> $ids
	 * @param \Closure(array): array $arguments The arguments of Email/set for a part
	 * @param string $done The result property of the messages that were changed
	 * @param string $failed The result property of those that failed
	 * @return ArrayObject With the numbers of $done and $failed
	 */
	private function setInParts(array $ids, \Closure $arguments, string $done, string $failed): ArrayObject
	{
		go()->getEnvironment()->setMaxExecutionTime(300);
		$counts = [$done => 0, $failed => 0];
		$controller = new Email();
		foreach (array_chunk(array_map('strval', array_unique($ids)), \go\core\jmap\Capabilities::get()->maxObjectsInSet) as $chunk) {
			$result = $controller->set($arguments($chunk));
			$counts[$done] += count((array) ($result[$done] ?? []));
			$counts[$failed] += count((array) ($result[$failed] ?? []));
		}
		return new ArrayObject($counts);
	}

	/**
	 * The mailbox of the argument mailboxId, when the user may read it
	 *
	 * @throws InvalidArguments When the mailbox isn't found
	 */
	private function readableMailbox(array $params): model\Mailbox
	{
		$id = $params['mailboxId'] ?? null;
		$mailbox = is_scalar($id) && ctype_digit((string) $id) ? model\Mailbox::findById($id) : null;
		// a mailbox the user may not read is unknown
		if (!$mailbox || !$mailbox->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new InvalidArguments("mailboxId must be the ID of a mailbox");
		}
		return $mailbox;
	}

	/**
	 * The mailbox of the argument mailboxId with its account, when the user may manage the account
	 *
	 * @return array{0: model\Mailbox, 1: model\EmailAccount}
	 * @throws InvalidArguments When the mailbox isn't found or the user may not manage its account
	 */
	private function managedMailbox(array $params): array
	{
		$id = $params['mailboxId'] ?? null;
		$mailbox = is_scalar($id) && ctype_digit((string) $id) ? model\Mailbox::findById($id) : null;
		// a mailbox the user may not read is unknown
		if (!$mailbox || !$mailbox->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new InvalidArguments("mailboxId must be the ID of a mailbox");
		}
		return [$mailbox, self::account($mailbox->emailAccountId)];
	}

	/**
	 * The mailbox on the IMAP server, connected
	 *
	 * @throws \Exception When the server can't be reached
	 */
	private static function imapMailbox(model\Mailbox $mailbox, model\EmailAccount $account): \go\core\imap\Mailbox
	{
		return \go\core\imap\Mailbox::forName($account->connectImap(), $mailbox->getImapName());
	}
}
