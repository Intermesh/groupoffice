<?php

namespace go\modules\community\email\sync;

use go\core\db\Expression;
use go\core\db\Query;
use go\core\imap\BodyParts;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\orm\EntityType;
use go\core\util\DateTime;
use go\core\util\Lock;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\Mailbox;
use go\modules\community\email\model\Thread;

/**
 * Writes the index of one e-mail account and records the changes for JMAP
 *
 * It writes with SQL, not through the entities, because a sync handles thousands of messages. The changes are collected
 * per entity type and written with {@see flush()}. Flush at least every few hundred messages: more than 10,000 changes
 * in one push reset the sync state of every client ({@see EntityType::changes()}).
 *
 * A message is identified by its server ID (EMAILID of RFC 8474 or Gmail's X-GM-MSGID) when the server has one. A
 * message in several mailboxes, like a Gmail message with several labels, is then one Email with a row in email_map per
 * mailbox. Without a server ID every message in a mailbox is an Email of its own.
 */
final class EmailIndex
{
	/**
	 * The types of rows in email_address
	 */
	const ADDRESS_FROM = 1;
	const ADDRESS_TO = 2;
	const ADDRESS_CC = 3;
	const ADDRESS_BCC = 4;
	const ADDRESS_REPLY_TO = 5;

	/**
	 * The types of rows in email_message_id
	 */
	const MESSAGE_ID = 0;
	const IN_REPLY_TO = 1;
	const REFERENCES = 2;
	/**
	 * X-Forwarded-Message-Id: the message that a forward, or a draft of one, forwards
	 */
	const FORWARDED_MESSAGE_ID = 3;

	/**
	 * IMAP system flags by JMAP keyword (RFC 8621 section 4.1.1). \Recent and \Deleted have none.
	 */
	private const SYSTEM_FLAGS = [
		'\\seen' => '$seen',
		'\\flagged' => '$flagged',
		'\\answered' => '$answered',
		'\\draft' => '$draft',
	];

	/**
	 * The longest keyword the table stores. Longer ones are left out.
	 */
	const MAX_KEYWORD_LENGTH = 100;

	/**
	 * The lock around writing changes to the change log, see {@see flush()}
	 */
	const CHANGES_LOCK = 'email-index-changes';

	/**
	 * @var array<int, bool> Changed e-mails, the value is true when it was destroyed
	 */
	private array $emailChanges = [];

	/**
	 * @var array<int, bool>
	 */
	private array $threadChanges = [];

	/**
	 * @var array<int, bool>
	 */
	private array $mailboxChanges = [];

	/**
	 * @param int $accountId The e-mail account
	 * @param int $aclId The ACL of the account, for the change log
	 */
	public function __construct(public readonly int $accountId, private readonly int $aclId)
	{
	}

	/**
	 * The JMAP keywords of IMAP flags: system flags as "$seen", others in lower case, as RFC 8621 advises
	 *
	 * @param string[] $flags eg. ["\Seen", "$Forwarded", "\Recent"]
	 * @return string[] eg. ["$forwarded", "$seen"], sorted
	 */
	public static function flagsToKeywords(array $flags): array
	{
		$keywords = [];
		foreach ($flags as $flag) {
			$flag = strtolower($flag);
			if (str_starts_with($flag, '\\')) {
				if (isset(self::SYSTEM_FLAGS[$flag])) {
					$keywords[] = self::SYSTEM_FLAGS[$flag];
				}
			} else if ($flag !== '' && strlen($flag) <= self::MAX_KEYWORD_LENGTH && preg_match('/^[\x21-\x7e]+$/', $flag)) {
				$keywords[] = $flag;
			}
		}
		$keywords = array_values(array_unique($keywords));
		sort($keywords);
		return $keywords;
	}

	/**
	 * The indexed messages of a mailbox
	 *
	 * @return array<int, int> Email ID by UID, sorted by UID
	 */
	public function findUids(int $mailboxId): array
	{
		return (new Query())
			->select('uid, emailId')
			->from('email_map')
			->where('mailboxId', '=', $mailboxId)
			->orderBy(['uid' => 'ASC'])
			->fetchMode(\PDO::FETCH_KEY_PAIR)
			->all();
	}

	/**
	 * The keywords of e-mails
	 *
	 * @param int[] $emailIds
	 * @return array<int, string[]> Sorted keywords by e-mail ID. E-mails without keywords are left out.
	 */
	public function findKeywords(array $emailIds): array
	{
		$keywords = [];
		foreach (array_chunk($emailIds, 1000) as $chunk) {
			$rows = (new Query())
				->select('emailId, keyword')
				->from('email_keyword')
				->where('emailId', 'IN', $chunk)
				->orderBy(['emailId' => 'ASC', 'keyword' => 'ASC'])
				->fetchMode(\PDO::FETCH_ASSOC)
				->all();
			foreach ($rows as $row) {
				$keywords[(int) $row['emailId']][] = $row['keyword'];
			}
		}
		return $keywords;
	}

	/**
	 * Add a message of a mailbox to the index
	 *
	 * When the server ID is known, the message may be indexed already from another mailbox: then only the mailbox is
	 * added to it. A UID that is indexed already is left alone.
	 *
	 * @param Message $message Fetched with the flags, dates, size, body structure, the headers of {@see MailboxSync::FETCH_PROPERTIES}
	 *   and the server IDs
	 * @param ?string $preview See {@see PreviewReader}, null when it wasn't read
	 * @return int The e-mail ID
	 */
	public function addMessage(int $mailboxId, Message $message, ?string $preview = null): int
	{
		$db = go()->getDbConnection();
		$receivedAt = $message->internaldate ?? $message->date ?? new DateTime();
		$keywords = self::flagsToKeywords($message->flags);

		$emailId = isset($message->emailId) ? $this->findEmailIdByServerId($message->emailId) : null;

		if (!isset($emailId)) {
			$db->insert('email_email', [
				'emailAccountId' => $this->accountId,
				'threadId' => $this->findThreadId($message),
				'serverId' => $message->emailId,
				'receivedAt' => $receivedAt,
				'sentAt' => $message->date,
				'subject' => mb_substr((string) $message->subject, 0, 255),
				'size' => (int) $message->size,
				'hasAttachment' => self::hasAttachment($message),
				'preview' => $preview,
			])->execute();
			$emailId = (int) $db->getPDO()->lastInsertId();

			$this->insertAddresses($emailId, $message);
			$this->insertMessageIds($emailId, $message);
			$this->insertKeywords($emailId, $keywords);
		} else {
			// eg. a Gmail message that is in another label too. The flags are the same in every label.
			$this->setKeywords([$emailId => $keywords]);
		}

		$db->insertIgnore('email_map', [
			'mailboxId' => $mailboxId,
			'uid' => $message->uid,
			'emailId' => $emailId,
			'modSeq' => $message->modSeq,
			'receivedAt' => $receivedAt,
		])->execute();

		$this->emailChanges[$emailId] ??= false;
		$threadId = (new Query())->selectSingleValue('threadId')->from('email_email')->where('id', '=', $emailId)->single();
		if ($threadId) {
			$this->threadChanges[(int) $threadId] ??= false;
		}

		return $emailId;
	}

	/**
	 * The S/MIME parts: a signature, or an encrypted or opaque signed message. They have a file name (smime.p7s,
	 * smime.p7m), but they aren't attachments for the user.
	 */
	private const SMIME_TYPES = ['application/pkcs7-signature', 'application/x-pkcs7-signature', 'application/pkcs7-mime', 'application/x-pkcs7-mime'];

	/**
	 * Whether a message has attachments: parts with a file name, as the old module shows them, but not the parts of
	 * S/MIME and not the images in the text, like a logo in a signature. The attachments of an encrypted message can't
	 * be seen, so it has none.
	 *
	 * An image in the text has a Content-ID and isn't marked as an attachment, as the message view decides it (see
	 * MessageBody.ts of the GOUI client).
	 */
	public static function hasAttachment(Message $message): bool
	{
		try {
			foreach ($message->getAttachments() as $part) {
				$inText = !empty($part->id) && BodyParts::dispositionType($part) !== 'attachment';
				if (!$inText && !in_array(strtolower($part->getContentType()), self::SMIME_TYPES, true)) {
					return true;
				}
			}
			return false;
		} catch (\Exception $e) {
			// a body structure that can't be read shouldn't stop the sync
			go()->debug("Body structure of UID " . $message->uid . " could not be read: " . $e->getMessage());
			return false;
		}
	}

	private function findEmailIdByServerId(string $serverId): ?int
	{
		$id = (new Query())
			->selectSingleValue('id')
			->from('email_email')
			->where(['emailAccountId' => $this->accountId, 'serverId' => $serverId])
			->single();
		return $id ? (int) $id : null;
	}

	/**
	 * The thread of a new message
	 *
	 * The thread ID of the server wins (X-GM-THRID, THREADID). Otherwise it's the thread of the messages it refers to
	 * with In-Reply-To and References, or of the messages that refer to it. When that are several threads, they are
	 * merged: the message connects them.
	 */
	private function findThreadId(Message $message): int
	{
		$db = go()->getDbConnection();

		if (isset($message->threadId)) {
			$db->insertIgnore('email_thread', ['emailAccountId' => $this->accountId, 'serverId' => $message->threadId])->execute();
			$id = (int) (new Query())->selectSingleValue('id')->from('email_thread')
				->where(['emailAccountId' => $this->accountId, 'serverId' => $message->threadId])->single();
			$this->threadChanges[$id] ??= false;
			return $id;
		}

		$threadIds = [];
		$refs = self::truncateIds(array_merge($message->references, isset($message->inReplyTo) ? [$message->inReplyTo] : []));
		if ($refs) {
			$threadIds = $this->findThreadIdsByMessageIds([self::MESSAGE_ID], $refs);
		}
		if (isset($message->messageId)) {
			$threadIds = array_merge($threadIds, $this->findThreadIdsByMessageIds([self::IN_REPLY_TO, self::REFERENCES], self::truncateIds([$message->messageId])));
		}
		$threadIds = array_values(array_unique($threadIds));
		sort($threadIds);

		if (empty($threadIds)) {
			$db->insert('email_thread', ['emailAccountId' => $this->accountId])->execute();
			$id = (int) $db->getPDO()->lastInsertId();
			$this->threadChanges[$id] = false;
			return $id;
		}

		$id = array_shift($threadIds);
		if ($threadIds) {
			$this->mergeThreads($id, $threadIds);
		}
		$this->threadChanges[$id] ??= false;
		return $id;
	}

	/**
	 * @param int[] $types {@see MESSAGE_ID}, {@see IN_REPLY_TO} or {@see REFERENCES}
	 * @param string[] $messageIds
	 * @return int[]
	 */
	private function findThreadIdsByMessageIds(array $types, array $messageIds): array
	{
		return array_map('intval', (new Query())
			->selectSingleValue('DISTINCT e.threadId')
			->from('email_message_id', 'mi')
			->join('email_email', 'e', 'e.id = mi.emailId')
			->where('mi.messageId', 'IN', $messageIds)
			->andWhere('mi.type', 'IN', $types)
			->andWhere('e.emailAccountId', '=', $this->accountId)
			->andWhere('e.threadId', 'IS NOT', null)
			->all());
	}

	/**
	 * Move the e-mails of threads to another thread and delete those threads
	 *
	 * @param int[] $fromIds
	 */
	private function mergeThreads(int $toId, array $fromIds): void
	{
		$db = go()->getDbConnection();
		$emailIds = (new Query())->selectSingleValue('id')->from('email_email')->where('threadId', 'IN', $fromIds)->all();
		$db->update('email_email', ['threadId' => $toId], ['threadId' => $fromIds])->execute();
		$db->delete('email_thread', ['id' => $fromIds])->execute();
		foreach ($emailIds as $emailId) {
			$this->emailChanges[(int) $emailId] ??= false;
		}
		foreach ($fromIds as $fromId) {
			$this->threadChanges[$fromId] = true;
		}
	}

	/**
	 * Message IDs that fit in the column, without duplicates
	 *
	 * @param string[] $ids
	 * @return string[]
	 */
	private static function truncateIds(array $ids): array
	{
		return array_values(array_unique(array_filter(array_map(fn(string $id) => substr($id, 0, 255), $ids), fn(string $id) => $id !== '')));
	}

	private function insertAddresses(int $emailId, Message $message): void
	{
		$lists = [
			self::ADDRESS_FROM => isset($message->from) ? [$message->from] : [],
			self::ADDRESS_TO => $message->to,
			self::ADDRESS_CC => $message->cc,
			self::ADDRESS_BCC => $message->bcc,
			self::ADDRESS_REPLY_TO => isset($message->replyTo) ? [$message->replyTo] : [],
		];

		$rows = [];
		foreach ($lists as $type => $addresses) {
			$position = 0;
			foreach ($addresses as $address) {
				if (!$address instanceof Address) {
					continue;
				}
				$name = $address->getName();
				$rows[] = [
					'emailId' => $emailId,
					'type' => $type,
					'position' => $position++,
					'name' => isset($name) && $name !== '' ? mb_substr($name, 0, 255) : null,
					'email' => mb_substr($address->getEmail(), 0, 255),
				];
			}
		}
		if ($rows) {
			go()->getDbConnection()->insert('email_address', $rows)->execute();
		}
	}

	private function insertMessageIds(int $emailId, Message $message): void
	{
		$lists = [
			self::MESSAGE_ID => isset($message->messageId) ? [$message->messageId] : [],
			self::IN_REPLY_TO => isset($message->inReplyTo) ? [$message->inReplyTo] : [],
			self::REFERENCES => $message->references,
			self::FORWARDED_MESSAGE_ID => isset($message->xForwardedMessageId) ? [$message->xForwardedMessageId] : [],
		];

		$rows = [];
		foreach ($lists as $type => $ids) {
			foreach (self::truncateIds($ids) as $position => $id) {
				$rows[] = ['emailId' => $emailId, 'type' => $type, 'position' => $position, 'messageId' => $id];
			}
		}
		if ($rows) {
			go()->getDbConnection()->insert('email_message_id', $rows)->execute();
		}
	}

	/**
	 * @param string[] $keywords
	 */
	private function insertKeywords(int $emailId, array $keywords): void
	{
		if ($keywords) {
			go()->getDbConnection()->insert('email_keyword', array_map(fn(string $keyword) => ['emailId' => $emailId, 'keyword' => $keyword], $keywords))->execute();
		}
	}

	/**
	 * The IMAP flag of a JMAP keyword, the opposite of {@see flagsToKeywords()}
	 *
	 * @param string $keyword eg. "$seen" or "$forwarded"
	 * @return string eg. "\Seen" or "$forwarded"
	 */
	public static function keywordToFlag(string $keyword): string
	{
		$flag = array_search($keyword, self::SYSTEM_FLAGS, true);
		return $flag === false ? $keyword : '\\' . ucfirst(substr($flag, 1));
	}

	/**
	 * Whether a keyword can be stored: IMAP flag characters, in lower case, as RFC 8621 asks of a server
	 */
	public static function isValidKeyword(string $keyword): bool
	{
		return strlen($keyword) <= self::MAX_KEYWORD_LENGTH && preg_match('/^[\x21-\x7e]+\z/', $keyword)
			&& strpbrk($keyword, '(){]%*"\\') === false && strtolower($keyword) === $keyword;
	}

	/**
	 * Where e-mails are on the IMAP server
	 *
	 * @param int[] $emailIds
	 * @return array<int, list<array{mailboxId: int, uid: int, imapName: string}>> By e-mail ID, in the order of the
	 *   mailboxes. E-mails that aren't in a mailbox are left out.
	 */
	public function findLocations(array $emailIds): array
	{
		$locations = [];
		foreach (array_chunk($emailIds, 1000) as $chunk) {
			$rows = (new Query())
				->select('m.emailId, m.mailboxId, m.uid, mb.imapName')
				->from('email_map', 'm')
				->join('email_mailbox', 'mb', 'mb.id = m.mailboxId')
				->where('m.emailId', 'IN', $chunk)
				->andWhere('mb.emailAccountId', '=', $this->accountId)
				->orderBy(['m.mailboxId' => 'ASC', 'm.uid' => 'ASC'])
				->fetchMode(\PDO::FETCH_ASSOC)
				->all();
			foreach ($rows as $row) {
				$locations[(int) $row['emailId']][] = ['mailboxId' => (int) $row['mailboxId'], 'uid' => (int) $row['uid'], 'imapName' => $row['imapName']];
			}
		}
		return $locations;
	}

	/**
	 * Set the keywords of e-mails and record a change for the ones that changed
	 *
	 * When "$seen" changes, the mailboxes of the e-mail change too: they have the number of unread e-mails.
	 *
	 * @param array<int, string[]> $keywords Sorted keywords by e-mail ID, see {@see flagsToKeywords()}
	 */
	public function setKeywords(array $keywords): void
	{
		$db = go()->getDbConnection();
		$current = $this->findKeywords(array_keys($keywords));
		$seenChanged = [];
		foreach ($keywords as $emailId => $new) {
			$old = $current[$emailId] ?? [];
			if ($old === $new) {
				continue;
			}
			$db->delete('email_keyword', ['emailId' => $emailId])->execute();
			$this->insertKeywords($emailId, $new);
			$this->emailChanges[$emailId] ??= false;
			if (in_array('$seen', $old, true) !== in_array('$seen', $new, true)) {
				$seenChanged[] = $emailId;
			}
		}

		foreach (array_chunk($seenChanged, 1000) as $chunk) {
			$mailboxIds = (new Query())->selectSingleValue('DISTINCT mailboxId')->from('email_map')->where('emailId', 'IN', $chunk)->all();
			foreach ($mailboxIds as $mailboxId) {
				$this->mailboxChanged((int) $mailboxId);
			}
		}
	}

	/**
	 * Change the unread counts of mailboxes after the user changed $seen, until the next sync sets them from the server
	 *
	 * Not for changes that the sync finds: it reads the counts from the server itself.
	 *
	 * @param array<int, int> $changes The number to add, negative to subtract, by mailbox ID
	 */
	public function changeUnreadEmails(array $changes): void
	{
		foreach ($changes as $mailboxId => $change) {
			if ($change === 0) {
				continue;
			}
			go()->getDbConnection()->update('email_mailbox',
				// an integer, and not below 0 when the count was off already
				['unreadEmails' => new Expression('GREATEST(0, CAST(unreadEmails AS SIGNED) + ' . (int) $change . ')')],
				['id' => $mailboxId])->execute();
			$this->mailboxChanged($mailboxId);
		}
	}

	/**
	 * Save the previews of indexed messages, see {@see PreviewReader}
	 *
	 * @param array<int, string> $previews Preview by e-mail ID
	 */
	public function setPreviews(array $previews): void
	{
		$db = go()->getDbConnection();
		foreach ($previews as $emailId => $preview) {
			$db->update('email_email', ['preview' => $preview], ['id' => $emailId, 'emailAccountId' => $this->accountId])->execute();
			$this->emailChanges[$emailId] ??= false;
		}
	}

	/**
	 * Update the mod sequences of indexed messages
	 *
	 * @param array<int, int> $modSeqs Mod sequence by UID
	 */
	public function setModSeqs(int $mailboxId, array $modSeqs): void
	{
		$db = go()->getDbConnection();
		foreach ($modSeqs as $uid => $modSeq) {
			$db->update('email_map', ['modSeq' => $modSeq], ['mailboxId' => $mailboxId, 'uid' => $uid])->execute();
		}
	}

	/**
	 * Remove messages of a mailbox from the index
	 *
	 * An e-mail that isn't in any mailbox anymore is deleted, and a thread without e-mails too. The changes are flushed
	 * per chunk, so this can remove a mailbox of any size.
	 *
	 * @param int[] $uids
	 * @param bool $flush Flush the changes per chunk. A set method doesn't, as it flushes with its states
	 *   ({@see flushWithStates()}).
	 */
	public function removeUids(int $mailboxId, array $uids, bool $flush = true): void
	{
		$db = go()->getDbConnection();
		foreach (array_chunk($uids, 500) as $chunk) {
			$emailIds = array_map('intval', (new Query())->selectSingleValue('DISTINCT emailId')->from('email_map')
				->where('mailboxId', '=', $mailboxId)->andWhere('uid', 'IN', $chunk)->all());
			if (empty($emailIds)) {
				continue;
			}
			$db->delete('email_map', (new Query())->where('mailboxId', '=', $mailboxId)->andWhere('uid', 'IN', $chunk))->execute();
			$this->removeEmailsWithoutMailbox($emailIds);
			if ($flush) {
				$this->flush();
			}
		}
	}

	/**
	 * Add an indexed e-mail to a mailbox, after it was copied there on the server
	 *
	 * Nothing happens when the e-mail is gone, eg. removed by a sync at the same time: the next sync adds the copy.
	 */
	public function addLocation(int $emailId, int $mailboxId, int $uid): void
	{
		$email = (new Query())
			->select(':mailboxId, :uid, id, receivedAt')
			->from('email_email')
			->where(['id' => $emailId, 'emailAccountId' => $this->accountId])
			->bind([':mailboxId' => $mailboxId, ':uid' => $uid]);
		$statement = go()->getDbConnection()->insertIgnore('email_map', $email, ['mailboxId', 'uid', 'emailId', 'receivedAt']);
		$statement->execute();
		if ($statement->rowCount() > 0) {
			$this->emailChanges[$emailId] ??= false;
			$this->mailboxChanged($mailboxId);
		}
	}

	/**
	 * Move a message of the index to another mailbox, after it was moved on the server: the e-mail keeps its ID
	 *
	 * When a sync at the same time removed the old UID or indexed the new one already, the old UID is removed and the
	 * sync's version stays.
	 */
	public function moveLocation(int $fromMailboxId, int $uid, int $toMailboxId, int $newUid): void
	{
		$emailId = (new Query())->selectSingleValue('emailId')->from('email_map')
			->where(['mailboxId' => $fromMailboxId, 'uid' => $uid])->single();
		$this->mailboxChanged($fromMailboxId);
		$this->mailboxChanged($toMailboxId);
		if (!$emailId) {
			return;
		}

		// IGNORE: the sync may have indexed the new UID already
		$statement = go()->getDbConnection()->getPDO()->prepare("UPDATE IGNORE email_map SET mailboxId = ?, uid = ?, modSeq = NULL WHERE mailboxId = ? AND uid = ?");
		$statement->execute([$toMailboxId, $newUid, $fromMailboxId, $uid]);
		if ($statement->rowCount() > 0) {
			$this->emailChanges[(int) $emailId] ??= false;
		} else {
			$this->removeUids($fromMailboxId, [$uid], false);
		}
	}

	/**
	 * Remove all messages of a mailbox from the index, eg. when the UID validity changed or the mailbox is gone
	 *
	 * @param bool $flush See {@see removeUids()}
	 */
	public function clearMailbox(int $mailboxId, bool $flush = true): void
	{
		$this->removeUids($mailboxId, array_keys($this->findUids($mailboxId)), $flush);
	}

	/**
	 * Delete the e-mails of the list that aren't in a mailbox anymore, and record the changes
	 *
	 * @param int[] $emailIds
	 */
	private function removeEmailsWithoutMailbox(array $emailIds): void
	{
		$db = go()->getDbConnection();
		$remaining = array_map('intval', (new Query())->selectSingleValue('DISTINCT emailId')->from('email_map')
			->where('emailId', 'IN', $emailIds)->all());
		foreach ($remaining as $emailId) {
			// its mailboxIds changed
			$this->emailChanges[$emailId] ??= false;
		}

		$orphans = array_values(array_diff($emailIds, $remaining));
		if (empty($orphans)) {
			return;
		}

		$threadIds = array_values(array_unique(array_filter(array_map('intval', (new Query())->selectSingleValue('threadId')
			->from('email_email')->where('id', 'IN', $orphans)->all()))));
		$db->delete('email_email', ['id' => $orphans])->execute();
		foreach ($orphans as $emailId) {
			$this->emailChanges[$emailId] = true;
		}

		if ($threadIds) {
			$used = array_map('intval', (new Query())->selectSingleValue('DISTINCT threadId')->from('email_email')
				->where('threadId', 'IN', $threadIds)->all());
			$empty = array_values(array_diff($threadIds, $used));
			if ($empty) {
				$db->delete('email_thread', ['id' => $empty])->execute();
			}
			foreach ($threadIds as $threadId) {
				$this->threadChanges[$threadId] = in_array($threadId, $empty);
			}
		}
	}

	/**
	 * Record a change of a mailbox
	 */
	public function mailboxChanged(int $mailboxId, bool $destroyed = false): void
	{
		$this->mailboxChanges[$mailboxId] = $destroyed || ($this->mailboxChanges[$mailboxId] ?? false);
	}

	/**
	 * Whether there are changes that {@see flush()} would write
	 */
	public function hasChanges(): bool
	{
		return $this->emailChanges || $this->threadChanges || $this->mailboxChanges;
	}

	/**
	 * Write the changes to the JMAP change log
	 *
	 * With a lock that the set methods hold as well, so the states that they return cover only their own changes, see
	 * {@see flushWithStates()}.
	 */
	public function flush(): void
	{
		$lock = new Lock(self::CHANGES_LOCK);
		if (!$lock->lock()) {
			throw new \Exception("Could not obtain the lock " . self::CHANGES_LOCK);
		}
		try {
			$this->writeChanges();
		} finally {
			$lock->unlock();
		}
	}

	/**
	 * Write the changes of indexes to the JMAP change log and return the state before and after them, for a set method
	 *
	 * No other changes of the index can come in between, so a client that was in the old state misses nothing when it
	 * goes to the new one.
	 *
	 * @param EmailIndex[] $indexes The indexes of the accounts that the set method changed
	 * @param \Closure(): string $state Gives the state, eg. of Email
	 * @return array{0: string, 1: string} The old and the new state
	 */
	public static function flushWithStates(array $indexes, \Closure $state): array
	{
		$lock = new Lock(self::CHANGES_LOCK);
		if (!$lock->lock()) {
			throw new \Exception("Could not obtain the lock " . self::CHANGES_LOCK);
		}
		try {
			$oldState = $state();
			foreach ($indexes as $index) {
				$index->writeChanges();
			}
			return [$oldState, $state()];
		} finally {
			$lock->unlock();
		}
	}

	private function writeChanges(): void
	{
		$types = [
			[Email::entityType(), &$this->emailChanges],
			[Thread::entityType(), &$this->threadChanges],
			[Mailbox::entityType(), &$this->mailboxChanges],
		];
		foreach ($types as [$type, &$changes]) {
			if ($changes) {
				$rows = [];
				foreach ($changes as $id => $destroyed) {
					$rows[] = [$id, $this->aclId, $destroyed];
				}
				$type->changes($rows);
				$changes = [];
			}
		}
		unset($changes);
		EntityType::push();
	}
}
