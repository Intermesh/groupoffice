<?php

namespace go\core\imap;

/**
 * What changed in a mailbox since an earlier state, see {@see Mailbox::getChanges()}
 */
final readonly class MailboxChanges
{
	/**
	 * @param bool $reset True when the changes can't be told: the UID validity changed, the mailbox doesn't keep mod
	 *   sequences or the server has no CONDSTORE. The client has to read the mailbox again.
	 * @param int|null $uidValidity The UID validity now
	 * @param int|null $highestModSeq The highest mod sequence now, for the next call
	 * @param array<int, array{flags: string[], modseq: int}> $changed The new messages and the messages with changed
	 *   flags, by UID
	 * @param string|null $vanished The UIDs of the expunged messages as a UID set, eg. "41,43:116", or null when they
	 *   aren't known
	 */
	public function __construct(
		public bool $reset,
		public ?int $uidValidity,
		public ?int $highestModSeq,
		public array $changed = [],
		public ?string $vanished = null
	) {
	}

	/**
	 * The UIDs of the expunged messages, one by one. A UID set can stand for many UIDs: use it only for a known
	 * number of messages.
	 *
	 * @return int[]|null Null when they aren't known
	 */
	public function getVanishedUids(): ?array
	{
		if (!isset($this->vanished)) {
			return null;
		}
		return $this->vanished === '' ? [] : Mailbox::expandUidSequence($this->vanished);
	}
}
