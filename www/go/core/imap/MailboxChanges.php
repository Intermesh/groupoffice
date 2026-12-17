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

	/**
	 * The UIDs of a list that were expunged
	 *
	 * Use this when the vanished set can be large: with QRESYNC the server may report a range like "1:4000000000" that
	 * covers UIDs the client never had. The set isn't expanded.
	 *
	 * @param int[] $uids eg. the UIDs the client has
	 * @return int[]|null The UIDs of the list in the vanished set, sorted. Null when they aren't known.
	 */
	public function getVanishedUidsIn(array $uids): ?array
	{
		if (!isset($this->vanished)) {
			return null;
		}
		if ($this->vanished === '' || empty($uids)) {
			return [];
		}

		$ranges = [];
		foreach (explode(',', $this->vanished) as $part) {
			$startEnd = explode(':', $part);
			$start = (int) $startEnd[0];
			$end = (int) ($startEnd[1] ?? $startEnd[0]);
			$ranges[] = [min($start, $end), max($start, $end)];
		}
		usort($ranges, fn(array $a, array $b) => $a[0] <=> $b[0]);

		$uids = array_values(array_unique(array_map('intval', $uids)));
		sort($uids);

		$result = [];
		$r = 0;
		$count = count($ranges);
		foreach ($uids as $uid) {
			// skip the ranges that end before this UID
			while ($r < $count && $ranges[$r][1] < $uid) {
				$r++;
			}
			if ($r === $count) {
				break;
			}
			// ranges may overlap, so a later one can still contain it
			for ($i = $r; $i < $count && $ranges[$i][0] <= $uid; $i++) {
				if ($ranges[$i][1] >= $uid) {
					$result[] = $uid;
					break;
				}
			}
		}
		return $result;
	}
}
