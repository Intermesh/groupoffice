<?php

namespace go\modules\community\email\sync;

use Exception;
use go\core\db\Query;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\util\DateTime;

/**
 * Brings the index of one mailbox in step with the IMAP server
 *
 * With CONDSTORE, and QRESYNC when the server has it, only the changes since the last sync are read
 * ({@see ImapMailbox::getChanges()}). Without it, like on Microsoft 365, all UIDs and flags are compared.
 *
 * New messages are indexed newest first, in batches. When the time is up, the sync stops after a batch: the UIDs below
 * "fillUid" still have to be indexed, and the next sync continues there. The mod sequence of the mailbox is only saved
 * when all its changes are in the index, so a sync that stops halfway reads the same changes again next time.
 */
final class MailboxSync
{
	/**
	 * What is fetched of a new message: what lists and threads need, without the body
	 */
	const FETCH_PROPERTIES = [
		'FLAGS', 'INTERNALDATE', 'SIZE', 'BODYSTRUCTURE', 'SUBJECT', 'FROM', 'DATE', 'TO', 'CC', 'BCC', 'REPLY-TO',
		'MESSAGE-ID', 'REFERENCES', 'IN-REPLY-TO', 'X-FORWARDED-MESSAGE-ID', 'EMAILID', 'THREADID'
	];

	/**
	 * Messages per FETCH and per write to the change log
	 */
	const BATCH_SIZE = 100;

	/**
	 * When the sync indexes the messages that were already there, like in the first sync of an account, it reads the
	 * previews of the messages of these last days only. The others get theirs when a list shows them, see
	 * {@see PreviewFill}. New messages always get one.
	 */
	const PREVIEW_DAYS = 90;

	/**
	 * UIDs per FETCH of the flags, without CONDSTORE
	 */
	const FLAGS_BATCH_SIZE = 1000;

	/**
	 * @param array $row The record of email_mailbox
	 * @param float $deadline Stop after the batch that passes this time, see microtime()
	 * @param int $batchSize Messages per FETCH and per write to the change log
	 */
	public function __construct(
		private readonly Connection $connection,
		private readonly EmailIndex $index,
		private array $row,
		private readonly float $deadline,
		private readonly int $batchSize = self::BATCH_SIZE
	) {
	}

	/**
	 * Sync the mailbox
	 *
	 * @return bool True when the index of the mailbox is complete, false when the time was up first
	 * @throws Exception
	 */
	public function run(): bool
	{
		$mailboxId = (int) $this->row['id'];
		$imap = ImapMailbox::forName($this->connection, $this->row['imapName']);
		$condStore = $this->connection->isEnabled('CONDSTORE');

		if ($condStore && isset($this->row['uidValidity'], $this->row['highestModSeq'])) {
			$known = $this->index->findUids($mailboxId);
			$changes = $imap->getChanges((int) $this->row['uidValidity'], (int) $this->row['highestModSeq'], array_keys($known));
			if (!$changes->reset) {
				// only the indexed ones: the vanished set can cover every UID below UIDNEXT
				$vanished = $changes->getVanishedUidsIn(array_keys($known)) ?? [];
				return $this->applyChanges($imap, $known, $changes->changed, $vanished, $changes->highestModSeq);
			}
			// the UID validity changed or the server lost the mod sequences: read the mailbox again
		}

		return $this->compareAll($imap, $condStore);
	}

	/**
	 * Apply what {@see ImapMailbox::getChanges()} reported, then continue the first fill
	 *
	 * @param array<int, int> $known Email ID by indexed UID
	 * @param array<int, array{flags: string[], modseq: int}> $changed
	 * @param int[] $vanished The indexed UIDs that were expunged
	 * @throws Exception
	 */
	private function applyChanges(ImapMailbox $imap, array $known, array $changed, array $vanished, ?int $highestModSeq): bool
	{
		$mailboxId = (int) $this->row['id'];

		if ($vanished) {
			$this->index->removeUids($mailboxId, $vanished);
		}

		$vanished = array_fill_keys($vanished, true);
		$keywords = [];
		$modSeqs = [];
		$new = [];
		foreach ($changed as $uid => $change) {
			if (isset($known[$uid])) {
				$keywords[$known[$uid]] = EmailIndex::flagsToKeywords($change['flags']);
				$modSeqs[$uid] = $change['modseq'];
			} else if (!isset($vanished[$uid])) {
				// a new message, or one below fillUid that wasn't indexed yet
				$new[] = $uid;
			}
		}
		$this->index->setKeywords($keywords);
		$this->index->setModSeqs($mailboxId, $modSeqs);
		$this->index->flush();

		// A safety net: a server that doesn't report a new message would leave it out of the index for good
		$new = array_merge($new, $this->findUnreportedNew($imap, $known, $changed));

		if (!$this->fetchNew($imap, $new, false)) {
			// The new messages that weren't fetched come with the same changes next time
			return false;
		}

		$this->update(['highestModSeq' => $highestModSeq, 'uidValidity' => $imap->getUidValidity()]);

		return $this->fill($imap);
	}

	/**
	 * The new messages since the last sync that the changes didn't report
	 *
	 * Only when UIDNEXT moved: then one search for the UIDs from the UIDNEXT of the last sync.
	 *
	 * @param array<int, int> $known Email ID by indexed UID
	 * @param array<int, mixed> $changed The changes by UID
	 * @return int[]
	 * @throws Exception
	 */
	private function findUnreportedNew(ImapMailbox $imap, array $known, array $changed): array
	{
		$from = isset($this->row['uidNext']) ? (int) $this->row['uidNext'] : null;
		$uidNext = $imap->getUidnext();
		if (!isset($from, $uidNext) || $uidNext <= $from) {
			return [];
		}

		$uids = $imap->search('UID ' . $from . ':*');
		if ($uids === false) {
			throw new Exception("Search for new UIDs failed in " . $this->row['imapName']);
		}
		$missing = [];
		foreach (array_map('intval', $uids) as $uid) {
			// "n:*" includes the highest UID also when it's below n
			if ($uid >= $from && !isset($known[$uid]) && !isset($changed[$uid])) {
				$missing[] = $uid;
			}
		}
		if ($missing) {
			go()->debug("IMAP server didn't report the new UIDs " . implode(',', $missing) . " in " . $this->row['imapName']);
		}
		return $missing;
	}

	/**
	 * Index the UIDs below fillUid that aren't indexed yet, newest first
	 *
	 * @throws Exception
	 */
	private function fill(ImapMailbox $imap): bool
	{
		if (!isset($this->row['fillUid'])) {
			return true;
		}

		$fillUid = (int) $this->row['fillUid'];
		$uids = $fillUid > 1 ? $imap->search('UID 1:' . ($fillUid - 1)) : [];
		if ($uids === false) {
			throw new Exception("Search for the UIDs to index failed in " . $this->row['imapName']);
		}
		$known = $this->index->findUids((int) $this->row['id']);
		$uids = array_values(array_filter(array_map('intval', $uids), fn(int $uid) => $uid < $fillUid && !isset($known[$uid])));

		return $this->fetchNew($imap, $uids, true);
	}

	/**
	 * Compare all UIDs and, without CONDSTORE, all flags with the index
	 *
	 * This is the first sync of a mailbox, a sync after the UID validity changed, or every sync on a server without
	 * CONDSTORE.
	 *
	 * @throws Exception
	 */
	private function compareAll(ImapMailbox $imap, bool $condStore): bool
	{
		$mailboxId = (int) $this->row['id'];

		if (!$imap->select(true)) {
			throw new Exception("Could not select " . $this->row['imapName']);
		}
		$uidValidity = $imap->getUidValidity();
		$highestModSeq = $condStore ? $imap->getHighestModSeq() : null;

		if (isset($this->row['uidValidity']) && (int) $this->row['uidValidity'] !== $uidValidity) {
			// the UIDs of the index belong to other messages now
			$this->index->clearMailbox($mailboxId);
			$this->row['fillUid'] = null;
		}

		$uids = $imap->getMessagesCount() > 0 ? $imap->search('ALL') : [];
		if ($uids === false) {
			throw new Exception("Search for all UIDs failed in " . $this->row['imapName']);
		}
		$present = array_fill_keys(array_map('intval', $uids), true);
		$known = $this->index->findUids($mailboxId);

		$gone = array_keys(array_diff_key($known, $present));
		if ($gone) {
			$this->index->removeUids($mailboxId, $gone);
		}

		if (!$condStore) {
			$this->compareFlags($imap, array_intersect_key($known, $present));
		}

		$new = array_keys(array_diff_key($present, $known));
		$complete = $this->fetchNew($imap, $new, true);

		// With CONDSTORE the changes since this mod sequence come next time, also of the messages that weren't
		// indexed yet: the fill fetches them as new ones.
		$this->update([
			'uidValidity' => $uidValidity,
			'highestModSeq' => $highestModSeq,
		]);

		return $complete;
	}

	/**
	 * Update the keywords of indexed messages from their flags on the server
	 *
	 * @param array<int, int> $known Email ID by UID, of the messages that are still there
	 * @throws Exception
	 */
	private function compareFlags(ImapMailbox $imap, array $known): void
	{
		foreach (array_chunk(array_keys($known), self::FLAGS_BATCH_SIZE) as $chunk) {
			$keywords = [];
			foreach ($imap->getMessagesUnsorted($chunk, ['FLAGS']) as $message) {
				if (isset($known[$message->uid])) {
					$keywords[$known[$message->uid]] = EmailIndex::flagsToKeywords($message->flags);
				}
			}
			$this->index->setKeywords($keywords);
			$this->index->flush();
		}
	}

	/**
	 * Index new messages, newest first, until the deadline
	 *
	 * @param int[] $uids
	 * @param bool $filling Whether these are all the messages that aren't indexed yet. Then every UID from the lowest
	 *   one of a batch is indexed, and the next sync continues below it: fillUid.
	 * @return bool True when all are indexed
	 * @throws Exception
	 */
	private function fetchNew(ImapMailbox $imap, array $uids, bool $filling): bool
	{
		if (empty($uids)) {
			if ($filling) {
				$this->update(['fillUid' => null]);
			}
			return true;
		}

		rsort($uids);
		$mailboxId = (int) $this->row['id'];
		$previewSince = new DateTime('-' . self::PREVIEW_DAYS . ' days');
		$fillUid = isset($this->row['fillUid']) ? (int) $this->row['fillUid'] : null;

		foreach (array_chunk($uids, $this->batchSize) as $i => $chunk) {
			if ($i > 0 && microtime(true) > $this->deadline) {
				return false;
			}

			$messages = $imap->getMessagesUnsorted($chunk, self::FETCH_PROPERTIES);
			$previews = PreviewReader::read($imap, $filling
				? array_filter($messages, fn(Message $m) => !isset($m->internaldate) || $m->internaldate >= $previewSince)
				: $messages);
			$db = go()->getDbConnection();
			$db->beginTransaction();
			try {
				foreach ($messages as $message) {
					$this->index->addMessage($mailboxId, $message, $previews[$message->uid] ?? null);
				}
				$db->commit();
			} catch (\Throwable $e) {
				$db->rollBack();
				throw $e;
			}

			// Messages below the lowest UID of the batch may still be missing. A UID that was expunged in the meantime
			// isn't in the response, but it's no longer needed either.
			if ($filling) {
				$lowest = min($chunk);
				if (!isset($fillUid) || $lowest < $fillUid) {
					$fillUid = $lowest;
					$this->update(['fillUid' => $fillUid]);
				}
			}
			$this->index->flush();
		}

		if ($filling) {
			// everything is there
			$this->update(['fillUid' => null]);
		}
		return true;
	}

	/**
	 * Update the record of the mailbox
	 */
	private function update(array $values): void
	{
		$this->row = array_merge($this->row, $values);
		go()->getDbConnection()->update('email_mailbox', $values, ['id' => (int) $this->row['id']])->execute();
	}

	/**
	 * The record of the mailbox after the sync
	 */
	public function getRow(): array
	{
		return $this->row;
	}
}
