<?php

namespace go\modules\community\email\write;

use go\core\db\Query;
use go\core\ErrorHandler;
use go\core\imap\Connection;
use go\core\imap\ConnectionLostException;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\ReadTimeoutException;
use go\core\jmap\SetError;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\sync\EmailIndex;

/**
 * Creates, renames, subscribes and deletes the mailboxes of one e-mail account on the IMAP server, and then in the index
 *
 * The sync recognises a mailbox by its server ID (RFC 8474) or its IMAP name. A rename changes the IMAP name of the
 * mailbox and of all mailboxes in it in the index right away, so the sync doesn't see them as new mailboxes, which
 * would index their messages again with new IDs.
 *
 * The caller checks the permissions and that the mailboxes belong to the account.
 */
final class MailboxWriter
{
	private readonly EmailIndex $index;

	private ?Connection $connection = null;

	/**
	 * @var \Closure(): Connection
	 */
	private readonly \Closure $connect;

	/**
	 * @param \Closure(): Connection|null $connect Opens the IMAP connection, by default {@see EmailAccount::connectImap()}
	 */
	public function __construct(private readonly EmailAccount $account, ?\Closure $connect = null)
	{
		$this->index = new EmailIndex((int) $account->id, (int) $account->getAclId());
		$this->connect = $connect ?? fn() => $account->connectImap();
	}

	public function __destruct()
	{
		$this->close();
	}

	/**
	 * The index that records the changes. The caller writes them with {@see EmailIndex::flushWithStates()}.
	 */
	public function getIndex(): EmailIndex
	{
		return $this->index;
	}

	public function close(): void
	{
		if (isset($this->connection)) {
			try {
				$this->connection->disconnect();
			} catch (\Throwable $e) {
				// the connection may be gone already
			}
			$this->connection = null;
		}
	}

	private function connection(): Connection
	{
		return $this->connection ??= ($this->connect)();
	}

	/**
	 * A mailbox of the account
	 *
	 * @return array<string, mixed>|null The row of email_mailbox
	 */
	public function findRow(int $id): ?array
	{
		$row = (new Query())->select('*')->from('email_mailbox')
			->where(['id' => $id, 'emailAccountId' => $this->account->id])
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		return $row ?: null;
	}

	/**
	 * Create a mailbox
	 *
	 * Without a parent it's created in the root of the account ({@see EmailAccount::getMailboxRoot()}), eg. "INBOX.".
	 *
	 * @param array<string, mixed>|null $parent The row of the parent mailbox
	 * @return int|SetError The ID of the new mailbox
	 * @throws \Exception When the connection fails
	 */
	public function create(string $name, ?array $parent, bool $subscribe): int|SetError
	{
		$imapName = $this->imapName($name, $parent);
		if ($imapName instanceof SetError) {
			return $imapName;
		}
		if ($this->findRowByImapName($imapName)) {
			return new SetError('invalidProperties', "A mailbox with this name exists already", ['name']);
		}

		if (!$this->run(fn() => (bool) $this->connection()->createMailbox($imapName, $subscribe))) {
			return new SetError('serverFail', "The mail server refused to create the mailbox");
		}

		$db = go()->getDbConnection();
		$db->insert('email_mailbox', [
			'emailAccountId' => $this->account->id,
			'parentId' => $this->parentIdOf($imapName, $parent),
			'name' => trim($name),
			'imapName' => $imapName,
			'delimiter' => $this->delimiter($parent),
			'sortOrder' => 10,
			'isSubscribed' => (int) $subscribe,
		])->execute();
		$id = (int) $db->getPDO()->lastInsertId();
		$this->index->mailboxChanged($id);
		return $id;
	}

	/**
	 * Rename a mailbox, move it to another parent, or (un)subscribe it
	 *
	 * @param array<string, mixed> $row The mailbox
	 * @param string|null $name The new name, or null to keep it
	 * @param array<string, mixed>|false|null $parent The row of the new parent, null for the root, false to keep it
	 * @param bool|null $subscribe Null to keep it
	 * @throws \Exception When the connection fails
	 */
	public function update(array $row, ?string $name, array|false|null $parent, ?bool $subscribe): ?SetError
	{
		$imapName = $row['imapName'];

		if (isset($name) || $parent !== false) {
			if ($parent === false) {
				$parent = isset($row['parentId']) ? $this->findRow((int) $row['parentId']) : null;
			} else if (isset($parent) && $this->isInSubtree($parent, $row)) {
				return new SetError('invalidProperties', "A mailbox can't be moved into itself", ['parentId']);
			}

			$newImapName = $this->imapName($name ?? $row['name'], $parent);
			if ($newImapName instanceof SetError) {
				return $newImapName;
			}
			if ($newImapName !== $imapName) {
				if ($this->findRowByImapName($newImapName)) {
					return new SetError('invalidProperties', "A mailbox with this name exists already", ['name']);
				}
				if (!$this->run(fn() => ImapMailbox::forName($this->connection(), $imapName)->setName($newImapName))) {
					return new SetError('serverFail', "The mail server refused to rename the mailbox");
				}
				$this->renameInIndex($row, $newImapName, trim($name ?? $row['name']), $this->parentIdOf($newImapName, $parent));
				$imapName = $newImapName;
			}
		}

		if (isset($subscribe) && $subscribe !== (bool) $row['isSubscribed']) {
			$mailbox = ImapMailbox::forName($this->connection(), $imapName);
			if (!$this->run(fn() => $subscribe ? $mailbox->subscribe() : $mailbox->unsubscribe())) {
				return new SetError('serverFail', "The mail server refused to change the subscription");
			}
			go()->getDbConnection()->update('email_mailbox', ['isSubscribed' => (int) $subscribe], ['id' => $row['id']])->execute();
			$this->index->mailboxChanged((int) $row['id']);
		}

		return null;
	}

	/**
	 * Delete a mailbox
	 *
	 * @param array<string, mixed> $row The mailbox
	 * @param bool $removeEmails Delete it also when it has messages (onDestroyRemoveEmails of RFC 8621). A message that
	 *   is in another mailbox too, like a Gmail message with another label, stays there.
	 * @throws \Exception When the connection fails
	 */
	public function destroy(array $row, bool $removeEmails): ?SetError
	{
		$id = (int) $row['id'];
		$db = go()->getDbConnection();

		if ((new Query())->selectSingleValue('id')->from('email_mailbox')->where('parentId', '=', $id)->single()) {
			return new SetError('mailboxHasChild', "Delete the mailboxes in this mailbox first");
		}
		if (!$removeEmails && (new Query())->selectSingleValue('uid')->from('email_map')->where('mailboxId', '=', $id)->single()) {
			return new SetError('mailboxHasEmail', "The mailbox has messages");
		}

		if (!$this->run(fn() => ImapMailbox::forName($this->connection(), $row['imapName'])->delete())) {
			return new SetError('serverFail', "The mail server refused to delete the mailbox");
		}

		$this->index->clearMailbox($id, false);
		$db->delete('email_mailbox', ['id' => $id])->execute();
		$this->index->mailboxChanged($id, true);
		return null;
	}

	/**
	 * The IMAP name of a mailbox
	 *
	 * @param array<string, mixed>|null $parent
	 */
	private function imapName(string $name, ?array $parent): string|SetError
	{
		$name = trim($name);
		$delimiter = $this->delimiter($parent);

		// "*" and "%" are wildcards of LIST
		if ($name === '' || mb_strlen($name) > 255 || preg_match('/[\x00-\x1f\x7f*%]/', $name)
			|| (isset($delimiter) && $delimiter !== '' && str_contains($name, $delimiter))) {
			return new SetError('invalidProperties', "Invalid mailbox name", ['name']);
		}
		if (!isset($parent)) {
			return $this->account->getMailboxRoot() . $name;
		}
		if (!isset($delimiter) || $delimiter === '') {
			return new SetError('invalidProperties', "The mail server has no mailboxes in mailboxes", ['parentId']);
		}
		return $parent['imapName'] . $delimiter . $name;
	}

	/**
	 * The hierarchy delimiter: that of the parent, or of the other mailboxes of the account
	 *
	 * @param array<string, mixed>|null $parent
	 */
	private function delimiter(?array $parent): ?string
	{
		if (isset($parent['delimiter'])) {
			return $parent['delimiter'];
		}
		$delimiter = (new Query())->selectSingleValue('delimiter')->from('email_mailbox')
			->where('emailAccountId', '=', $this->account->id)->andWhere('delimiter', 'IS NOT', null)->single();
		return $delimiter ?: null;
	}

	/**
	 * The parent ID as the sync finds it: the mailbox with the name before the last delimiter, eg. INBOX for
	 * "INBOX.Projects" when the root of the account is "INBOX."
	 *
	 * @param array<string, mixed>|null $parent
	 */
	private function parentIdOf(string $imapName, ?array $parent): ?int
	{
		if (isset($parent)) {
			return (int) $parent['id'];
		}
		$delimiter = $this->delimiter(null);
		if (!isset($delimiter) || $delimiter === '' || ($pos = strrpos($imapName, $delimiter)) === false) {
			return null;
		}
		$row = $this->findRowByImapName(substr($imapName, 0, $pos));
		return $row ? (int) $row['id'] : null;
	}

	/**
	 * Whether a mailbox is the mailbox itself or one in it
	 *
	 * @param array<string, mixed> $candidate
	 * @param array<string, mixed> $row
	 */
	private function isInSubtree(array $candidate, array $row): bool
	{
		return $candidate['imapName'] === $row['imapName']
			|| (isset($row['delimiter']) && str_starts_with($candidate['imapName'], $row['imapName'] . $row['delimiter']));
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function findRowByImapName(string $imapName): ?array
	{
		$row = (new Query())->select('*')->from('email_mailbox')
			->where(['emailAccountId' => $this->account->id, 'imapName' => $imapName])
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		return $row ?: null;
	}

	/**
	 * Rename a mailbox and the mailboxes in it in the index, as the server renamed them
	 *
	 * @param array<string, mixed> $row
	 */
	private function renameInIndex(array $row, string $imapName, string $name, ?int $parentId): void
	{
		$db = go()->getDbConnection();
		$old = $row['imapName'];

		if (isset($row['delimiter']) && $row['delimiter'] !== '') {
			$prefix = $old . $row['delimiter'];
			$children = (new Query())->select('id, imapName')->from('email_mailbox')
				->where('emailAccountId', '=', $this->account->id)
				->andWhere('imapName', 'LIKE', addcslashes($prefix, '\\%_') . '%')
				->fetchMode(\PDO::FETCH_KEY_PAIR)->all();
			foreach ($children as $id => $childName) {
				// LIKE ignores case in some collations, the IMAP name doesn't
				if (str_starts_with($childName, $prefix)) {
					$db->update('email_mailbox', ['imapName' => $imapName . substr($childName, strlen($old))], ['id' => $id])->execute();
				}
			}
		}

		$db->update('email_mailbox', ['imapName' => $imapName, 'name' => $name, 'parentId' => $parentId], ['id' => $row['id']])->execute();
		$this->index->mailboxChanged((int) $row['id']);
	}

	/**
	 * Run an IMAP command
	 *
	 * @param \Closure(): bool $command
	 * @return bool False when the server refused it
	 * @throws \Exception When the connection is lost
	 */
	private function run(\Closure $command): bool
	{
		try {
			return $command();
		} catch (ConnectionLostException|ReadTimeoutException $e) {
			throw $e;
		} catch (\Exception $e) {
			ErrorHandler::logException($e, "IMAP command failed");
			return false;
		}
	}
}
