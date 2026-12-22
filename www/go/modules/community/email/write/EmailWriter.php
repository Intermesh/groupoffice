<?php

namespace go\modules\community\email\write;

use go\core\db\Query;
use go\core\fs\Blob;
use go\core\ErrorHandler;
use go\core\imap\Connection;
use go\core\imap\ConnectionLostException;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\ReadTimeoutException;
use go\core\jmap\SetError;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\sync\MailboxSync;

/**
 * Changes the messages of one e-mail account on the IMAP server, and then the index
 *
 * The IMAP server is changed first. The index follows for what the server accepted, so the client sees the change
 * right away instead of after the next sync. That sync finds the same values and changes nothing.
 *
 * It doesn't take the lock of the sync: a client shouldn't wait up to a minute for a sync to mark a message as read.
 * A sync that runs at the same time may write what it fetched before the change. It took the mod sequence of the
 * mailbox before it fetched, so the next sync fetches the change again and the index is right after that.
 *
 * Messages are changed per mailbox in as few commands as possible: marking 50 messages of a mailbox as read is one
 * UID STORE. An error is given per e-mail, because IMAP isn't transactional: what succeeded stays done.
 */
final class EmailWriter
{
	private readonly EmailIndex $index;

	/**
	 * Whether the index needs a sync to be complete: the server didn't return the UIDs of copied or moved messages
	 */
	public bool $syncNeeded = false;

	private ?Connection $connection = null;

	/**
	 * @var \Closure(): Connection
	 */
	private readonly \Closure $connect;

	/**
	 * @param \Closure(): Connection|null $connect Opens the IMAP connection, by default {@see EmailAccount::connectImap()}
	 */
	public function __construct(EmailAccount $account, ?\Closure $connect = null)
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
	 * Set the keywords of e-mails, as IMAP flags in every mailbox of the e-mail
	 *
	 * @param array<int, string[]> $keywords The new keywords by e-mail ID, sorted and valid ({@see EmailIndex::isValidKeyword()})
	 * @return array<int, SetError> The errors by e-mail ID. The e-mails without an error were changed.
	 * @throws \Exception When the connection fails: then nothing was changed after that
	 */
	public function setKeywords(array $keywords): array
	{
		$errors = [];
		$ids = array_keys($keywords);
		$current = $this->index->findKeywords($ids);
		$locations = $this->index->findLocations($ids);

		/** @var array<int, array<string, array{flags: string[], clear: bool, uids: int[], emailIds: array<int, true>}>> $commands By mailbox ID and change, eg. "+\Seen" */
		$commands = [];
		$imapNames = [];
		foreach ($keywords as $emailId => $new) {
			$old = $current[$emailId] ?? [];
			$add = array_values(array_diff($new, $old));
			$remove = array_values(array_diff($old, $new));
			if (!$add && !$remove) {
				continue;
			}
			if (empty($locations[$emailId])) {
				$errors[$emailId] = new SetError('notFound', "The message isn't in a mailbox");
				continue;
			}
			foreach ($locations[$emailId] as $location) {
				$imapNames[$location['mailboxId']] = $location['imapName'];
				foreach ([[$add, false], [$remove, true]] as [$list, $clear]) {
					if (!$list) {
						continue;
					}
					$flags = array_map(EmailIndex::keywordToFlag(...), $list);
					$key = ($clear ? '-' : '+') . implode(' ', $flags);
					$mailboxId = $location['mailboxId'];
					$commands[$mailboxId][$key] ??= ['flags' => $flags, 'clear' => $clear, 'uids' => [], 'emailIds' => []];
					$commands[$mailboxId][$key]['uids'][] = $location['uid'];
					$commands[$mailboxId][$key]['emailIds'][$emailId] = true;
				}
			}
		}

		$failed = [];
		foreach ($commands as $mailboxId => $mailboxCommands) {
			$mailbox = ImapMailbox::forName($this->connection(), $imapNames[$mailboxId]);
			foreach ($mailboxCommands as $command) {
				if (!$this->run(fn() => $mailbox->setFlags($command['uids'], $command['flags'], $command['clear']))) {
					$failed += $command['emailIds'];
				}
			}
		}

		$done = [];
		foreach ($keywords as $emailId => $new) {
			if (isset($errors[$emailId])) {
				continue;
			}
			if (isset($failed[$emailId])) {
				// some mailboxes may have the new flags already: the sync takes them over
				$errors[$emailId] = new SetError('serverFail', "The mail server refused to change the keywords");
				continue;
			}
			$done[$emailId] = $new;
		}
		$this->index->setKeywords($done);

		// The sync sets the counts from the server. Until then they follow the change, so a client sees it right away.
		$unread = [];
		foreach ($done as $emailId => $new) {
			$wasSeen = in_array('$seen', $current[$emailId] ?? [], true);
			$isSeen = in_array('$seen', $new, true);
			if ($wasSeen !== $isSeen) {
				foreach ($locations[$emailId] ?? [] as $location) {
					$unread[$location['mailboxId']] = ($unread[$location['mailboxId']] ?? 0) + ($isSeen ? -1 : 1);
				}
			}
		}
		$this->index->changeUnreadEmails($unread);

		return $errors;
	}

	/**
	 * Put e-mails in other mailboxes: MOVE, COPY, or \Deleted and UID EXPUNGE
	 *
	 * Per e-mail, a mailbox it leaves and a mailbox it goes to make a MOVE. More mailboxes to go to are a COPY, more
	 * mailboxes to leave an expunge. The copies come first, the expunges last, and an e-mail of which a copy or move
	 * failed isn't expunged anywhere: it's never only on the server in fewer mailboxes than asked.
	 *
	 * The e-mail keeps its ID when the server returns the new UIDs (COPYUID, RFC 4315). Without them the old UID leaves
	 * the index, and the next sync, which is requested here, indexes the message in its new mailbox: without a server ID
	 * (RFC 8474) that's a new e-mail.
	 *
	 * Expunging needs UID EXPUNGE (UIDPLUS): a plain EXPUNGE would also remove the messages that another client marked
	 * as deleted.
	 *
	 * A message isn't removed from a mailbox with the role "all", like Gmail's "All Mail": the server keeps every
	 * message there, and an expunge from it would delete the message or archive it, depending on the Gmail settings. A
	 * client that replaces mailboxIds with only the new mailbox, which leaves out "All Mail", moves the message.
	 *
	 * @param array<int, int[]> $mailboxIds The new mailbox IDs by e-mail ID: mailboxes of this account, not empty
	 * @return array<int, SetError> The errors by e-mail ID. The e-mails without an error were changed.
	 * @throws \Exception When the connection fails: then nothing was changed after that
	 */
	public function setMailboxes(array $mailboxIds): array
	{
		$errors = [];
		$locations = $this->index->findLocations(array_keys($mailboxIds));
		$imapNames = $this->findImapNames();
		$allMailboxIds = $this->findMailboxIdsWithRole('all');

		/** @var array<string, array{from: int, to: int, uids: array<int, int>}> $copies By "from-to", e-mail ID by UID */
		$copies = [];
		/** @var array<string, array{from: int, to: int, uids: array<int, int>}> $moves */
		$moves = [];
		/** @var array<int, array<int, int>> $expunges E-mail ID by UID by mailbox ID */
		$expunges = [];

		foreach ($mailboxIds as $emailId => $target) {
			if (empty($locations[$emailId])) {
				$errors[$emailId] = new SetError('notFound', "The message isn't in a mailbox");
				continue;
			}
			$uids = array_column($locations[$emailId], 'uid', 'mailboxId');
			$current = array_keys($uids);
			$add = array_values(array_diff($target, $current));
			$remove = array_values(array_diff($current, $target, $allMailboxIds));

			// a mailbox that it stays in is the best source of a copy
			$source = array_values(array_intersect($current, $target))[0] ?? $current[0];
			while ($add && $remove) {
				$from = array_shift($remove);
				$to = array_shift($add);
				$moves[$from . '-' . $to] ??= ['from' => $from, 'to' => $to, 'uids' => []];
				$moves[$from . '-' . $to]['uids'][$uids[$from]] = $emailId;
			}
			foreach ($add as $to) {
				$copies[$source . '-' . $to] ??= ['from' => $source, 'to' => $to, 'uids' => []];
				$copies[$source . '-' . $to]['uids'][$uids[$source]] = $emailId;
			}
			foreach ($remove as $from) {
				$expunges[$from][$uids[$from]] = $emailId;
			}
		}

		$failed = [];
		$syncNeeded = false;

		foreach ($copies as $copy) {
			$mailbox = ImapMailbox::forName($this->connection(), $imapNames[$copy['from']]);
			$newUids = $this->transfer(fn() => $mailbox->copyMessages(array_keys($copy['uids']), $imapNames[$copy['to']]));
			if ($newUids === false) {
				$failed += array_fill_keys($copy['uids'], true);
				continue;
			}
			foreach ($copy['uids'] as $uid => $emailId) {
				if (is_array($newUids) && isset($newUids[$uid])) {
					$this->index->addLocation($emailId, $copy['to'], $newUids[$uid]);
				} else {
					$syncNeeded = true;
				}
			}
		}

		foreach ($moves as $move) {
			$newUids = $this->move($imapNames[$move['from']], array_keys($move['uids']), $imapNames[$move['to']]);
			if ($newUids === false) {
				$failed += array_fill_keys($move['uids'], true);
				continue;
			}
			foreach ($move['uids'] as $uid => $emailId) {
				if (is_array($newUids) && isset($newUids[$uid])) {
					$this->index->moveLocation($move['from'], $uid, $move['to'], $newUids[$uid]);
				} else {
					$this->index->removeUids($move['from'], [$uid], false);
					$this->index->mailboxChanged($move['from']);
					$syncNeeded = true;
				}
			}
		}

		foreach ($expunges as $mailboxId => $mailboxUids) {
			$mailboxUids = array_filter($mailboxUids, fn(int $emailId) => !isset($failed[$emailId]));
			if (!$mailboxUids) {
				continue;
			}
			if (!$this->expunge($imapNames[$mailboxId], array_keys($mailboxUids))) {
				$failed += array_fill_keys($mailboxUids, true);
				continue;
			}
			$this->index->removeUids($mailboxId, array_keys($mailboxUids), false);
			$this->index->mailboxChanged($mailboxId);
		}

		$this->syncNeeded = $this->syncNeeded || $syncNeeded;

		foreach (array_keys($mailboxIds) as $emailId) {
			if (!isset($errors[$emailId]) && isset($failed[$emailId])) {
				$errors[$emailId] = new SetError('serverFail', "The mail server refused to move the message");
			}
		}
		return $errors;
	}

	/**
	 * Delete e-mails for good: \Deleted and UID EXPUNGE in every mailbox of the e-mail
	 *
	 * On Gmail an expunge only removes a label and the message stays in "All Mail". There it's moved to the trash first
	 * and expunged from the trash, as Gmail documents.
	 *
	 * @param int[] $emailIds
	 * @return array<int, SetError> The errors by e-mail ID. The e-mails without an error were deleted.
	 * @throws \Exception When the connection fails: then nothing was changed after that
	 */
	public function destroy(array $emailIds): array
	{
		$errors = [];
		$locations = $this->index->findLocations($emailIds);
		$imapNames = $this->findImapNames();
		$gmail = $this->connection()->hasCapability('X-GM-EXT-1');
		$trashId = $gmail ? $this->findTrashId() : null;

		/** @var array<int, array<int, int>> $expunges E-mail ID by UID by mailbox ID */
		$expunges = [];
		/** @var array<int, array<int, int>> $toTrash E-mail ID by UID by mailbox ID, the messages that Gmail moves to the trash first */
		$toTrash = [];
		foreach ($emailIds as $emailId) {
			if (empty($locations[$emailId])) {
				$errors[$emailId] = new SetError('notFound', "The message isn't in a mailbox");
				continue;
			}
			$uids = array_column($locations[$emailId], 'uid', 'mailboxId');
			if (!$gmail) {
				foreach ($uids as $mailboxId => $uid) {
					$expunges[$mailboxId][$uid] = $emailId;
				}
			} else if (!isset($trashId)) {
				$errors[$emailId] = new SetError('serverFail', "The account has no trash mailbox");
			} else if (isset($uids[$trashId])) {
				$expunges[$trashId][$uids[$trashId]] = $emailId;
			} else {
				$mailboxId = array_key_first($uids);
				$toTrash[$mailboxId][$uids[$mailboxId]] = $emailId;
			}
		}

		$failed = [];
		foreach ($toTrash as $mailboxId => $mailboxUids) {
			$newUids = $this->move($imapNames[$mailboxId], array_keys($mailboxUids), $imapNames[$trashId]);
			foreach ($mailboxUids as $uid => $emailId) {
				if (is_array($newUids) && isset($newUids[$uid])) {
					$expunges[$trashId][$newUids[$uid]] = $emailId;
				} else {
					// moved without the new UID it can't be expunged: it's in the trash, which the sync shows
					$failed[$emailId] = true;
					$this->syncNeeded = $this->syncNeeded || $newUids !== false;
				}
			}
		}

		foreach ($expunges as $mailboxId => $mailboxUids) {
			if (!$this->expunge($imapNames[$mailboxId], array_keys($mailboxUids))) {
				$failed += array_fill_keys($mailboxUids, true);
			}
		}

		$deleted = array_diff(array_keys($locations), array_keys($failed));
		foreach ($deleted as $emailId) {
			// in every mailbox, also the Gmail labels that the move to the trash removed
			foreach ($locations[$emailId] as $location) {
				$this->index->removeUids($location['mailboxId'], [$location['uid']], false);
				$this->index->mailboxChanged($location['mailboxId']);
			}
		}

		foreach ($emailIds as $emailId) {
			if (!isset($errors[$emailId]) && isset($failed[$emailId])) {
				$errors[$emailId] = new SetError('serverFail', "The mail server refused to delete the message");
			}
		}
		return $errors;
	}

	/**
	 * Add a message to the server and the index, for Email/import
	 *
	 * It's appended to the first mailbox and then copied to the others. The server must report the UID of the new
	 * message (UIDPLUS), otherwise it isn't appended: without it the message can't be returned. On Gmail the message
	 * also appears in "All Mail"; the sync finds it there by its X-GM-MSGID and adds that location to the same e-mail.
	 *
	 * @param Blob $blob The message source (RFC 5322)
	 * @param int[] $mailboxIds Mailboxes of the account, at least one
	 * @param string[] $keywords Valid keywords, eg. "$seen"
	 * @return int|SetError The ID of the new e-mail
	 * @throws \Exception When the connection is lost
	 */
	public function import(Blob $blob, array $mailboxIds, array $keywords, \DateTimeInterface $receivedAt): int|SetError
	{
		$imapNames = $this->findImapNames();
		$mailboxId = (int) array_shift($mailboxIds);
		if (!isset($imapNames[$mailboxId])) {
			return new SetError('invalidProperties', "Unknown mailbox", ['mailboxIds']);
		}

		$connection = $this->connection();
		if (!$connection->hasCapability('UIDPLUS')) {
			return new SetError('serverFail', "The mail server doesn't report the UID of an added message (UIDPLUS)");
		}
		$limit = self::appendLimit($connection);
		if (isset($limit) && $blob->size > $limit) {
			return new SetError('tooLarge', "The message is larger than the mail server accepts: " . $limit . " bytes");
		}

		$imap = ImapMailbox::forName($connection, $imapNames[$mailboxId]);
		$flags = array_map(fn(string $keyword) => EmailIndex::keywordToFlag($keyword), $keywords);
		$uid = false;
		$fp = fopen($blob->path(), 'r');
		if ($fp === false) {
			return new SetError('serverFail', "The message couldn't be read");
		}
		try {
			$this->run(function () use ($imap, $fp, $flags, $receivedAt, &$uid) {
				$uid = $imap->appendMessage($fp, $flags, $receivedAt);
				return $uid !== false;
			});
		} finally {
			fclose($fp);
		}
		if ($uid === false) {
			return new SetError('serverFail', "The mail server refused the message");
		}
		if ($uid === true) {
			// added, but without a UID: the sync will find it
			$this->syncNeeded = true;
			return new SetError('serverFail', "The message was added, but the mail server didn't report its UID. It appears after the next sync.");
		}

		$message = null;
		$this->run(function () use ($imap, $uid, &$message) {
			$messages = $imap->getMessagesUnsorted([$uid], MailboxSync::FETCH_PROPERTIES);
			$message = array_values($messages)[0] ?? null;
			return isset($message);
		});
		if (!isset($message)) {
			$this->syncNeeded = true;
			return new SetError('serverFail', "The message was added, but couldn't be read back. It appears after the next sync.");
		}
		$emailId = $this->index->addMessage($mailboxId, $message);
		$this->index->mailboxChanged($mailboxId);
		// the counts of the mailbox come from the server
		$this->syncNeeded = true;

		if ($mailboxIds) {
			$all = array_merge([$mailboxId], $mailboxIds);
			sort($all);
			$errors = $this->setMailboxes([$emailId => $all]);
			if (isset($errors[$emailId])) {
				// the message exists, only not in every mailbox: the client sees its mailboxes in the changes
				ErrorHandler::log("Copying imported message " . $emailId . " to its other mailboxes failed: " . $errors[$emailId]->description);
			}
		}

		return $emailId;
	}

	/**
	 * The largest message the server accepts (APPENDLIMIT, RFC 7889), or null when it doesn't tell
	 */
	private static function appendLimit(Connection $connection): ?int
	{
		foreach ($connection->getCapabilities() as $capability) {
			if (preg_match('/^APPENDLIMIT=(\d+)$/i', $capability, $matches)) {
				return (int) $matches[1];
			}
		}
		return null;
	}

	/**
	 * The mailboxes of the account with a role
	 *
	 * @return int[]
	 */
	private function findMailboxIdsWithRole(string $role): array
	{
		return array_map('intval', (new Query())->selectSingleValue('id')->from('email_mailbox')
			->where(['emailAccountId' => $this->index->accountId, 'role' => $role])->all());
	}

	/**
	 * The trash mailbox of the account
	 */
	private function findTrashId(): ?int
	{
		$id = (new Query())->selectSingleValue('id')->from('email_mailbox')
			->where(['emailAccountId' => $this->index->accountId, 'role' => 'trash'])->single();
		return $id ? (int) $id : null;
	}

	/**
	 * The IMAP names of the mailboxes of the account
	 *
	 * @return array<int, string> By mailbox ID
	 */
	private function findImapNames(): array
	{
		return array_map('strval', (new Query())
			->select('id, imapName')
			->from('email_mailbox')
			->where('emailAccountId', '=', $this->index->accountId)
			->fetchMode(\PDO::FETCH_KEY_PAIR)
			->all());
	}

	/**
	 * Move messages with MOVE, or with COPY and UID EXPUNGE when the server has no MOVE
	 *
	 * Unlike {@see ImapMailbox::moveMessages()} it never uses a plain EXPUNGE.
	 *
	 * @param int[] $uids
	 * @return array<int, int>|bool The new UIDs by old UID, true when the server didn't return them, false on failure
	 */
	private function move(string $from, array $uids, string $to): array|bool
	{
		$mailbox = ImapMailbox::forName($this->connection(), $from);
		if ($this->connection()->hasCapability('MOVE')) {
			return $this->transfer(fn() => $mailbox->moveMessages($uids, $to));
		}
		if (!$this->connection()->hasCapability('UIDPLUS')) {
			go()->debug("The IMAP server can't move single messages: it has no MOVE and no UIDPLUS");
			return false;
		}
		$newUids = $this->transfer(fn() => $mailbox->copyMessages($uids, $to));
		if ($newUids === false || !$this->expunge($from, $uids)) {
			return false;
		}
		return $newUids;
	}

	/**
	 * Remove messages from a mailbox: \Deleted and UID EXPUNGE
	 *
	 * @param int[] $uids
	 */
	private function expunge(string $imapName, array $uids): bool
	{
		if (!$this->connection()->hasCapability('UIDPLUS')) {
			go()->debug("The IMAP server can't expunge single messages: it has no UIDPLUS");
			return false;
		}
		$mailbox = ImapMailbox::forName($this->connection(), $imapName);
		return $this->run(fn() => $mailbox->setFlags($uids, ['\\Deleted'])) && $this->run(fn() => $mailbox->expungeMessages($uids));
	}

	/**
	 * Run a COPY or MOVE
	 *
	 * @param \Closure(): (array<int, int>|bool) $command
	 * @return array<int, int>|bool
	 * @throws \Exception When the connection is lost
	 */
	private function transfer(\Closure $command): array|bool
	{
		$result = false;
		$this->run(function () use ($command, &$result) {
			$result = $command();
			return $result !== false;
		});
		return $result;
	}

	/**
	 * Run an IMAP command
	 *
	 * @param \Closure(): bool $command
	 * @return bool False when the server refused it
	 * @throws \Exception When the connection is lost: the next commands would fail as well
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
