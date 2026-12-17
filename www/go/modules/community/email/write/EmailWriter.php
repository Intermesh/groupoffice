<?php

namespace go\modules\community\email\write;

use go\core\ErrorHandler;
use go\core\imap\Connection;
use go\core\imap\ConnectionLostException;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\ReadTimeoutException;
use go\core\jmap\SetError;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\sync\EmailIndex;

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

		return $errors;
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
