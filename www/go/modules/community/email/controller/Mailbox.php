<?php

namespace go\modules\community\email\controller;

use go\core\ErrorHandler;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\SetError;
use go\core\model\Acl;
use go\core\util\ArrayObject;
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
	 * The properties that Mailbox/set takes on create: the writable properties of the model, except the ID, and "role",
	 * which is only accepted as null. "emailAccountId" is a GroupOffice extension: the account of a mailbox without a
	 * parent.
	 *
	 * Mailbox/set doesn't save the entity with setValues(), but changes the IMAP server (see {@see MailboxWriter}).
	 *
	 * @return string[]
	 */
	private static function createProperties(): array
	{
		return [...array_diff(model\Mailbox::getWritableProperties(), ['id']), 'role'];
	}

	/**
	 * The properties that Mailbox/set can change: a mailbox stays in its account
	 *
	 * @return string[]
	 */
	private static function updateProperties(): array
	{
		return array_diff(model\Mailbox::getWritableProperties(), ['id', 'emailAccountId']);
	}

	/**
	 * The server-set properties of a created mailbox
	 */
	private const CREATED_PROPERTIES = ['id', 'role', 'sortOrder', 'totalEmails', 'unreadEmails', 'totalThreads', 'unreadThreads', 'myRights'];

	/**
	 * Handles Mailbox/set
	 *
	 * Creates, renames, moves, (un)subscribes and deletes mailboxes on the IMAP server, then in the index, see
	 * {@see MailboxWriter}. A mailbox with a role (inbox, trash, ...) can't be renamed, moved or deleted, and a new
	 * mailbox gets no role. A parent may be a mailbox created earlier in the same call ("#clientId"). The argument
	 * onDestroyRemoveEmails is supported.
	 *
	 * Like {@see Email::set()} it doesn't hold a lock during the IMAP commands; the states are taken around the change
	 * log ({@see EmailIndex::flushWithStates()}).
	 *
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
			$invalid = array_values(array_diff(array_keys($properties), self::createProperties()));
			if (isset($properties['role'])) {
				$invalid[] = 'role';
			}
			if ($invalid) {
				$result['notCreated'][$clientId] = new SetError('invalidProperties', "These properties can't be set", $invalid);
				continue;
			}
			if (!is_string($properties['name'] ?? null) || (isset($properties['isSubscribed']) && !is_bool($properties['isSubscribed']))) {
				$result['notCreated'][$clientId] = new SetError('invalidProperties', "A name is required", ['name']);
				continue;
			}

			$parent = null;
			if (isset($properties['parentId'])) {
				$parent = $this->findWritableMailbox($this->resolveId((string) $properties['parentId'], $createdIds), $error);
				if (!$parent) {
					$result['notCreated'][$clientId] = $error->type === 'notFound' ? new SetError('invalidProperties', "Unknown parent", ['parentId']) : $error;
					continue;
				}
				$accountId = (int) $parent->emailAccountId;
			} else {
				$account = model\EmailAccount::findById((string) ($properties['emailAccountId'] ?? ''));
				if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
					$result['notCreated'][$clientId] = new SetError('invalidProperties', "An emailAccountId or parentId is required", ['emailAccountId']);
					continue;
				}
				if (!$account->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
					$result['notCreated'][$clientId] = new SetError('forbidden', go()->t("Permission denied"));
					continue;
				}
				$accountId = (int) $account->id;
			}

			$id = $run($accountId, fn(MailboxWriter $writer) => $writer->create(
				$properties['name'],
				isset($parent) ? $writer->findRow((int) $parent->id) : null,
				$properties['isSubscribed'] ?? true
			));
			if ($id instanceof SetError) {
				$result['notCreated'][$clientId] = $id;
				continue;
			}
			$createdIds[$clientId] = $id;
			$result['created'][$clientId] = model\Mailbox::findById($id)->toArray(self::CREATED_PROPERTIES);
		}

		foreach ($p['update'] as $id => $patch) {
			$patch = (array) $patch;
			$mailbox = $this->findWritableMailbox((string) $id, $error);
			if (!$mailbox) {
				$result['notUpdated'][$id] = $error;
				continue;
			}
			$invalid = array_values(array_diff(array_keys($patch), self::updateProperties()));
			if ((isset($patch['name']) && !is_string($patch['name'])) || (isset($patch['isSubscribed']) && !is_bool($patch['isSubscribed']))) {
				$invalid[] = isset($patch['name']) && !is_string($patch['name']) ? 'name' : 'isSubscribed';
			}
			if ($invalid) {
				$result['notUpdated'][$id] = new SetError('invalidProperties', "These properties can't be changed", $invalid);
				continue;
			}
			$moves = array_key_exists('parentId', $patch) && (string) $patch['parentId'] !== (string) $mailbox->parentId;
			$renames = isset($patch['name']) && $patch['name'] !== $mailbox->name;
			if (($moves || $renames) && $mailbox->getRole() !== null) {
				$result['notUpdated'][$id] = new SetError('forbidden', "A mailbox with a role can't be renamed or moved");
				continue;
			}

			$parent = false;
			if ($moves && isset($patch['parentId'])) {
				$parent = $this->findWritableMailbox($this->resolveId((string) $patch['parentId'], $createdIds), $error);
				if (!$parent || $parent->emailAccountId != $mailbox->emailAccountId) {
					$result['notUpdated'][$id] = new SetError('invalidProperties', "Unknown parent", ['parentId']);
					continue;
				}
			} else if ($moves) {
				$parent = null;
			}

			$error = $run((int) $mailbox->emailAccountId, fn(MailboxWriter $writer) => $writer->update(
				$writer->findRow((int) $mailbox->id),
				$renames ? $patch['name'] : null,
				$parent instanceof model\Mailbox ? $writer->findRow((int) $parent->id) : $parent,
				$patch['isSubscribed'] ?? null
			));
			if ($error) {
				$result['notUpdated'][$id] = $error;
			} else {
				$result['updated'][$id] = null;
			}
		}

		foreach ($p['destroy'] as $id) {
			$mailbox = $this->findWritableMailbox((string) $id, $error);
			if (!$mailbox) {
				$result['notDestroyed'][$id] = $error;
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
				$result['destroyed'][] = (string) $id;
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
	 * A mailbox ID, or the ID of a mailbox created earlier in the same call for "#clientId"
	 *
	 * @param array<string, int> $createdIds
	 */
	private function resolveId(string $id, array $createdIds): string
	{
		return str_starts_with($id, '#') ? (string) ($createdIds[substr($id, 1)] ?? '') : $id;
	}

	/**
	 * Find a mailbox that the user may change
	 *
	 * @param SetError|null $error "notFound" without read permission, so it doesn't tell that the mailbox exists,
	 *   "forbidden" below "Use account"
	 */
	private function findWritableMailbox(string $id, ?SetError &$error): ?model\Mailbox
	{
		$mailbox = ctype_digit($id) ? model\Mailbox::findById($id) : null;
		if (!$mailbox || !$mailbox->hasPermissionLevel(Acl::LEVEL_READ)) {
			$error = new SetError('notFound');
			return null;
		}
		if (!$mailbox->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
			$error = new SetError('forbidden', go()->t("Permission denied"));
			return null;
		}
		return $mailbox;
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
