<?php

namespace go\core\imap;

use DateTimeZone;
use Exception;
use go\core\data\Model;
use go\core\mail\AddressList;
use go\core\mail\Util;
use go\core\util\DateTime;
use go\core\util\StringUtil;


/**
 * Mailbox object
 *
 * Handles all mailbox related IMAP functions
 *
 * ```````````````````````````````````````````````````````````````````````````
 * //Get root folders
 * $mailboxes = $connection->getMailboxes();
 *
 * foreach($mailboxes as $mailbox){
 *   $response['mailboxes'][] = [
 *     'name' => $mailbox->getName(),
 *     'unseenCount' => $mailbox->getUnseenCount(),
 *     'messagesCount' => $mailbox->getMessagesCount(),
 *     'uidnext' => $mailbox->getUidnext()
 *   ];
 * }
 *
 * //Fetch messages
 * $mailbox = Mailbox::findByName($connection, "INBOX");
 * $messages = $mailbox->getMessages('DATE', true, false, 10, 0);
 * ```````````````````````````````````````````````````````````````````````````
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Mailbox extends Model {

	/**
	 * Mailbox flags, lower case without the backslash, eg. haschildren, noselect
	 *
	 * @var string[]
	 */
	private array $flags = [];
	private ?int $unseenCount = null;
	private ?int $highestModSeq = null;
	private ?int $uidValidity = null;
	private ?int $messagesCount = null;
	private ?int $recent = null;
	private ?int $uidNext = null;

	/**
	 * The ID that stays the same when the mailbox is renamed, see {@see getId()}
	 */
	private ?string $id = null;

	/**
	 * Name of the mailbox, or null for the root
	 */
	private ?string $name = null;

	/**
	 * Reference. In most cases this is a namespace.
	 */
	private string $reference = "";

	/**
	 * Mailbox delimiter
	 *
	 * Usually "/" or "."
	 */
	private ?string $delimiter = null;

	/**
	 * Attributes that should be mime decoded
	 */
	private const MIME_DECODE_ATTRIBUTES = ['subject'];

	/**
	 * The message properties that {@see applyHeaders()} takes from header fields
	 */
	private const HEADER_PROPERTIES = ['subject', 'from', 'date', 'to', 'cc', 'bcc', 'replyTo', 'messageId', 'references',
		'inReplyTo', 'xForwardedMessageId', 'contentType', 'xPriority', 'dispositionNotificationTo'];

	/**
	 * The sort keys of RFC 5256 that {@see getMessages()} accepts
	 */
	/**
	 * The keys {@see sort()} can sort on
	 */
	public const SORT_KEYS = ['ARRIVAL', 'DATE', 'SUBJECT', 'FROM', 'TO', 'CC', 'SIZE'];

	/**
	 * The number of UID's per FETCH when the client sorts
	 */
	private const SORT_CHUNK_SIZE = 1000;

	/**
	 * The longest list of UIDs in one command. Servers limit the length of a command line, RFC 7162 advises clients to
	 * stay below 8192 bytes.
	 */
	private const MAX_UID_SEQUENCE_LENGTH = 4000;

	/**
	 * Uid of the first message of each thread, indexed by the uid of each message, see {@see threadSort()}
	 *
	 * @var array<int|string, int|string>
	 */
	private array $threadUidIndex = [];

	public function __construct(private Connection $connection) {
	}

	/**
	 * A mailbox of which the name is known, without asking the server
	 *
	 * @param string $name eg. "INBOX" or "Archive/2026"
	 * @param int|null $messagesCount The number of messages, when it's known from selecting the mailbox
	 */
	public static function forName(Connection $connection, string $name, ?int $messagesCount = null): Mailbox {
		$mailbox = new Mailbox($connection);
		$mailbox->name = $name;
		$mailbox->messagesCount = $messagesCount;
		return $mailbox;
	}

	public function getConnection(): Connection {
		return $this->connection;
	}

	/**
	 * Name of the mailbox, or null for the root
	 */
	public function getName(): ?string {
		return $this->name;
	}

	/**
	 * Renames the mailbox
	 *
	 * @throws Exception
	 */
	public function setName(string $newName): bool {
		$command = 'RENAME "' . Utils::escape(Utils::utf7Encode($this->name)) . '" "' . Utils::escape(Utils::utf7Encode($newName)) . '"';

		$result = $this->connection->execute($command);

		if (!$result->isOk()) {
			throw new Exception($result->getStatusText());
		}

		$this->name = $newName;
		return true;
	}

	/**
	 * Reference. In most cases this is a namespace.
	 */
	protected function getReference(): string {
		return $this->reference;
	}

	/**
	 * The hierarchy delimiter of the mailbox name, as the server listed it
	 *
	 * Usually "/" or ".", null when the server has no hierarchy
	 */
	public function getDelimiter(): ?string {
		return $this->delimiter;
	}

	/**
	 * Mailbox flags
	 *
	 * They are all lower case and without the leading backslash eg.:
	 *
	 * noinferiors, haschildren, noselect, hasnochildren
	 *
	 * @return string[]
	 */
	protected function getFlags(): array {
		return $this->flags;
	}

	/**
	 * True if this mailbox was selected using the SELECT mailbox command
	 */
	public function getSelected(): bool {
		return $this->connection->getSelectedMailbox() === $this->name;
	}

	public function __toString(): string {
		return (string) $this->name;
	}

	/**
	 * @throws Exception When the connection isn't logged in
	 */
	private static function assertAuthenticated(Connection $connection): void {
		if (!$connection->isAuthenticated()) {
			throw new Exception("The IMAP connection isn't authenticated");
		}
	}

	/**
	 * Finds a mailbox by name
	 *
	 * eg.
	 *
	 * $mailbox = Mailbox::findByName($conn, "INBOX");
	 *
	 * @throws Exception
	 */
	public static function findByName(Connection $connection, string $name, string $reference = ""): Mailbox|false {

		self::assertAuthenticated($connection);

		$cmd = 'LIST "' . Utils::escape(Utils::utf7Encode($reference)) . '" "' . Utils::escape(Utils::utf7Encode($name)) . '"';

		$result = $connection->execute($cmd);
		$list = $result->find('LIST');

		if (!$result->isOk() || !isset($list[0])) {
			return false;
		}

		return self::createFromListResponse($connection, $list[0]);
	}

	/**
	 * Create a mailbox from a LIST or LSUB response
	 *
	 * @param Response $response eg. * LIST (\HasNoChildren) "/" Trash
	 */
	private static function createFromListResponse(Connection $connection, Response $response): Mailbox {

		// eg. ["LIST", ["\HasNoChildren"], "/", "Trash"]
		[, $flags, $delimiter, $name] = $response->tokens + [null, [], null, ''];

		$mailbox = new Mailbox($connection);

		$mailbox->name = Utils::utf7Decode((string) $name);
		$mailbox->delimiter = is_string($delimiter) ? $delimiter : null;

		foreach (is_array($flags) ? $flags : [] as $flag) {
			if (is_string($flag)) {
				$mailbox->flags[] = strtolower(ltrim($flag, '\\'));
			}
		}

		return $mailbox;
	}

	/**
	 * Get the mailbox status
	 *
	 * @link https://tools.ietf.org/html/rfc3501#section-6.3.10
	 * @link https://tools.ietf.org/html/rfc4551#section-3.6
	 *
	 * @param string[] $props The status items to get
	 * @return array|false eg. ['messages' => 1, 'unseen' => 1, 'mailboxid' => 'F2212ea87'], false when the command failed
	 * @throws Exception
	 */
	public function getStatus(array $props = ['messages', 'uidnext', 'unseen', 'highestmodseq']): array|false {

		if ($this->getSelected()) {
			$this->connection->unselectMailbox();
		}

		$cmd = 'STATUS "' . Utils::escape(Utils::utf7Encode($this->name)) . '" (' . implode(' ', self::statusItems($this->connection, $props)) . ')';

		$result = $this->connection->execute($cmd);
		$response = $result->find('STATUS')[0] ?? null;

		if (!$result->isOk() || !isset($response)) {
			return false;
		}

		return self::parseStatus($response);
	}

	/**
	 * The status items for a command, in capitals
	 *
	 * @param string[] $props eg. ['messages', 'unseen']
	 * @return string[]
	 * @throws \InvalidArgumentException When an item isn't a status item
	 */
	private static function statusItems(Connection $connection, array $props): array {
		$items = [];
		foreach ($props as $prop) {
			$prop = strtoupper($prop);
			if (!preg_match('/^[A-Z0-9-]+$/', $prop)) {
				throw new \InvalidArgumentException("Invalid status item: " . json_encode($prop));
			}
			// the server answers BAD to a status item it doesn't know
			if ($prop !== 'HIGHESTMODSEQ' || $connection->hasCapability('CONDSTORE')) {
				$items[] = $prop;
			}
		}
		return $items;
	}

	/**
	 * Read a STATUS response
	 *
	 * @return array eg. ['mailbox' => 'INBOX', 'messages' => 3, 'unseen' => 1]
	 */
	private static function parseStatus(Response $response): array {
		// eg. * STATUS INBOX (MESSAGES 3 UNSEEN 1)
		$status = ['mailbox' => Utils::utf7Decode((string) ($response->tokens[1] ?? ''))];
		$items = $response->tokens[2] ?? [];
		for ($i = 0, $c = is_array($items) ? count($items) : 0; $i + 1 < $c; $i += 2) {
			if (is_string($items[$i])) {
				$value = $items[$i + 1];
				// numbers, and MAILBOXID (F2212ea87-6097-4256-9d51-71338625) as a string
				$status[strtolower($items[$i])] = is_array($value) ? (string) ($value[0] ?? '') : (int) $value;
			}
		}
		return $status;
	}

	/**
	 * Keep the values of a status, so the getters like {@see getUnseenCount()} don't ask again
	 */
	private function applyStatus(array $status): void {
		$this->messagesCount = $status['messages'] ?? $this->messagesCount;
		$this->unseenCount = $status['unseen'] ?? $this->unseenCount;
		$this->uidNext = $status['uidnext'] ?? $this->uidNext;
		$this->uidValidity = $status['uidvalidity'] ?? $this->uidValidity;
		$this->recent = $status['recent'] ?? $this->recent;
		$this->highestModSeq = $status['highestmodseq'] ?? $this->highestModSeq;
		if (isset($status['mailboxid']) && $status['mailboxid'] !== '') {
			$this->id = $status['mailboxid'];
		}
	}

	/**
	 * Get the UID validity
	 *
	 * {@see http://tools.ietf.org/html/rfc4551}
	 */
	public function getUidValidity(): ?int {
		if (!isset($this->uidValidity)) {
			// also when the connection has the mailbox selected already, eg. by another Mailbox object
			$this->select(true);
		}
		return $this->uidValidity;
	}

	/**
	 * Get the ID that stays the same when the mailbox is renamed (OBJECTID)
	 *
	 * @link https://tools.ietf.org/html/rfc8474
	 * @return string|null Null when the server has no OBJECTID
	 * @throws Exception
	 */
	public function getId(): ?string {
		if (!isset($this->id) && $this->connection->hasCapability('OBJECTID')) {
			$status = $this->getStatus(['MAILBOXID']);
			$this->id = isset($status['mailboxid']) && $status['mailboxid'] !== '' ? $status['mailboxid'] : null;
		}
		return $this->id;
	}

	/**
	 * Get number of recent messages
	 */
	public function getRecent(): ?int {
		if (!isset($this->recent)) {
			// also when the connection has the mailbox selected already, eg. by another Mailbox object
			$this->select(true);
		}
		return $this->recent;
	}

	/**
	 * Get the highest mod sequence
	 *
	 * {@see http://tools.ietf.org/html/rfc4551}
	 */
	public function getHighestModSeq(): ?int {
		if (!isset($this->highestModSeq)) {
			// also when the connection has the mailbox selected already, eg. by another Mailbox object
			$this->select(true);
		}
		return $this->highestModSeq;
	}

	/**
	 * Get the number of unseen messages
	 */
	public function getUnseenCount(): ?int {
		if (!isset($this->unseenCount)) {
			$status = $this->getStatus(['UNSEEN']);
			$this->unseenCount = $status['unseen'] ?? null;
		}
		return $this->unseenCount;
	}

	/**
	 * Get the next uid for the mailbox
	 */
	public function getUidnext(): ?int {
		if (!isset($this->uidNext)) {
			$status = $this->getStatus(['UIDNEXT']);
			$this->uidNext = $status['uidnext'] ?? null;
		}
		return $this->uidNext;
	}

	/**
	 * Get the number of messages
	 */
	public function getMessagesCount(): int {
		if (!isset($this->messagesCount)) {
			if ($this->getNoSelect()) {
				$this->messagesCount = 0;
			} else {
				$status = $this->getStatus(['MESSAGES']);
				$this->messagesCount = $status['messages'] ?? 0;
			}
		}
		return $this->messagesCount;
	}

	/**
	 * Returns true if this mailbox can't be selected
	 *
	 * Unselectable folders can be namespaces for example.
	 */
	public function getNoSelect(): bool {
		// a mailbox that doesn't exist, like a parent of subscribed mailboxes, can't be selected either (RFC 5258)
		return in_array('noselect', $this->flags) || in_array('nonexistent', $this->flags);
	}

	/**
	 * The special use attributes of RFC 6154 by the role of RFC 8621 (JMAP for Mail)
	 */
	private const ROLES = [
		'all' => 'all',
		'archive' => 'archive',
		'drafts' => 'drafts',
		'flagged' => 'flagged',
		'important' => 'important',
		'junk' => 'junk',
		'sent' => 'sent',
		'trash' => 'trash',
	];

	/**
	 * The role the server gave this mailbox, eg. "sent" for the mailbox with the \Sent attribute
	 *
	 * The roles are those of JMAP: "inbox", "all", "archive", "drafts", "flagged", "important", "junk", "sent" and
	 * "trash". The server gives the attributes in a LIST response when it has SPECIAL-USE, see
	 * {@see Connection::getAllMailboxes()}. Roles aren't guessed from names, except INBOX, which is always the inbox.
	 *
	 * @link https://tools.ietf.org/html/rfc6154
	 * @return string|null Null when the mailbox has no role, or it isn't known
	 */
	public function getRole(): ?string {
		if (isset($this->name) && strtoupper($this->name) === 'INBOX') {
			return 'inbox';
		}
		foreach ($this->flags as $flag) {
			if (isset(self::ROLES[$flag])) {
				return self::ROLES[$flag];
			}
		}
		return null;
	}

	/**
	 * Whether the mailbox is subscribed, when it was listed by {@see Connection::getAllMailboxes()}
	 */
	public function getSubscribed(): bool {
		return in_array('subscribed', $this->flags);
	}

	/**
	 * List all mailboxes, of every level, with their roles and whether they are subscribed
	 *
	 * With LIST-EXTENDED this is one command, otherwise LSUB tells which ones are subscribed. With LIST-STATUS the
	 * status of every mailbox comes with it, otherwise it takes a STATUS command per mailbox.
	 *
	 * @link https://tools.ietf.org/html/rfc5258
	 * @link https://tools.ietf.org/html/rfc5819
	 * @param string[] $status Status items to get too, eg. ['messages', 'unseen'], see {@see getStatus()}. The getters,
	 *   like {@see getMessagesCount()}, return them without asking again.
	 * @return Mailbox[]
	 * @throws Exception
	 */
	public static function listAll(Connection $connection, array $status = []): array {
		self::assertAuthenticated($connection);

		$items = self::statusItems($connection, $status);
		$withStatus = $items && $connection->hasCapability('LIST-STATUS') && $connection->hasCapability('LIST-EXTENDED');

		if ($connection->hasCapability('LIST-EXTENDED')) {
			$return = ['SUBSCRIBED'];
			if ($connection->hasCapability('SPECIAL-USE')) {
				$return[] = 'SPECIAL-USE';
			}
			if ($withStatus) {
				$return[] = 'STATUS (' . implode(' ', $items) . ')';
			}
			$result = $connection->execute('LIST "" "*" RETURN (' . implode(' ', $return) . ')');
			if (!$result->isOk()) {
				throw new Exception($result->getStatusText());
			}
			$mailboxes = array_map(fn(Response $response) => self::createFromListResponse($connection, $response), $result->find('LIST'));
		} else {
			$result = $connection->execute('LIST "" "*"');
			if (!$result->isOk()) {
				throw new Exception($result->getStatusText());
			}
			$mailboxes = array_map(fn(Response $response) => self::createFromListResponse($connection, $response), $result->find('LIST'));

			$subscribed = [];
			foreach ($connection->execute('LSUB "" "*"')->find('LSUB') as $response) {
				$subscribed[self::createFromListResponse($connection, $response)->name] = true;
			}
			foreach ($mailboxes as $mailbox) {
				if (isset($subscribed[$mailbox->name]) && !$mailbox->getSubscribed()) {
					$mailbox->flags[] = 'subscribed';
				}
			}
		}

		if ($withStatus) {
			// eg. * STATUS INBOX (MESSAGES 3 UNSEEN 1) after the LIST of each mailbox
			$statuses = [];
			foreach ($result->find('STATUS') as $response) {
				$parsed = self::parseStatus($response);
				$statuses[$parsed['mailbox']] = $parsed;
			}
			foreach ($mailboxes as $mailbox) {
				if (isset($statuses[$mailbox->name])) {
					$mailbox->applyStatus($statuses[$mailbox->name]);
				}
			}
		} else if ($items) {
			foreach ($mailboxes as $mailbox) {
				if (!$mailbox->getNoSelect()) {
					$parsed = $mailbox->getStatus($items);
					if ($parsed) {
						$mailbox->applyStatus($parsed);
					}
				}
			}
		}
		return $mailboxes;
	}

	/**
	 * Get children mailboxes
	 *
	 * @return Mailbox[]
	 * @throws Exception
	 */
	public function getChildren(bool $subscribedOnly = true): array {

		self::assertAuthenticated($this->connection);

		$listCmd = $subscribedOnly ? 'LSUB' : 'LIST';
		$pattern = !isset($this->name) ? '%' : Utils::escape(Utils::utf7Encode($this->name . $this->delimiter)) . '%';

		$cmd = $listCmd . ' "' . Utils::escape(Utils::utf7Encode($this->reference)) . '" "' . $pattern . '"';
		$result = $this->connection->execute($cmd);

		return array_map(fn(Response $response) => self::createFromListResponse($this->connection, $response), $result->find($listCmd));
	}

	/**
	 * Return the UIDs grouped by thread
	 *
	 * A4 UID THREAD REFERENCES UTF-8 ALL
	 * * THREAD (1)(2 3)(4 (5)(6 7))((8)(9))
	 *
	 * Messages that the server grouped without a parent, like 8 and 9, are one thread. A server without
	 * THREAD=REFERENCES, like Gmail, has no threads, so the result is empty.
	 *
	 * @return array<int|string, string[]> eg [1 => ['1'], 2 => ['3', '2'], 4 => ['7', '6', '5', '4'], 8 => ['9', '8']]:
	 *   the UIDs of each thread from high to low, with the first UID of the thread as key
	 * @throws Exception
	 */
	public function threadSort(): array {
		if (!$this->connection->hasCapability('THREAD=REFERENCES')) {
			return [];
		}

		$this->select();

		$result = $this->connection->execute('UID THREAD REFERENCES UTF-8 ALL');

		$threads = [];
		foreach ($result->find('THREAD') as $response) {
			foreach (array_slice($response->tokens, 1) as $thread) {
				$uids = is_array($thread) ? self::flattenThread($thread) : [];
				if (empty($uids)) {
					continue;
				}
				$threadUid = $uids[0];
				foreach ($uids as $uid) {
					$this->threadUidIndex[$uid] = $threadUid;
				}
				rsort($uids);
				$threads[$threadUid] = $uids;
			}
		}
		return $threads;
	}

	/**
	 * The UIDs of a thread in the order of the response
	 *
	 * @param array $thread eg. ["4", ["5"], ["6", "7"]]
	 * @return string[] eg. ["4", "5", "6", "7"]
	 */
	private static function flattenThread(array $thread): array {
		$uids = [];
		array_walk_recursive($thread, function (mixed $uid) use (&$uids) {
			if (is_string($uid)) {
				$uids[] = $uid;
			}
		});
		return $uids;
	}

	/**
	 * Get messages from this mailbox
	 *
	 * @param string $sort 'ARRIVAL', 'DATE', 'SUBJECT', 'FROM', 'TO', 'CC' or 'SIZE'
	 * @param bool $threaded Return one message of each thread, with the UIDs of the thread in {@see Message::$thread}
	 * @param int $limit The maximum number of messages, or 0 for all
	 * @param string $filter IMAP search criteria
	 * @param string[]|string $returnProperties The properties to fetch, see {@see buildFetchProps()}
	 * @return Message[] Indexed by their position in the sorted list of all messages
	 * @throws Exception
	 */
	public function getMessages(string $sort = 'DATE', bool $reverse = true, bool $threaded = false, int $limit = 10, int $offset = 0, string $filter = 'ALL', array|string $returnProperties = []): array {
		$uids = $this->sort($sort, $reverse, $filter);

		if (empty($uids)) {
			return [];
		}

		//even though the uid list is sorted UID FETCH does not return it sorted.
		$uidIndex = [];
		foreach ($uids as $position => $uid) {
			$uidIndex[(int) $uid] = $position;
		}

		if ($limit > 0) {
			if (!$threaded) {
				$uids = array_slice($uids, $offset, $limit);
			} else {
				$threads = $this->threadSort();

				//A single UID of each unique thread
				$threadUids = [];
				$max = $offset + $limit; //stop if we have enough.
				foreach ($uids as $uid) {
					$threadUid = $this->threadUidIndex[$uid] ?? $uid;
					if (!isset($threadUids[$threadUid])) {
						$threadUids[$threadUid] = $uid;
						if (count($threadUids) == $max) {
							break;
						}
					}
				}
				$uids = array_slice(array_values($threadUids), $offset, $limit);
			}
		}

		$sorted = [];
		foreach ($this->getMessagesUnsorted($uids, $returnProperties) as $message) {
			if (isset($threads)) {
				$message->thread = $threads[$this->threadUidIndex[$message->uid] ?? $message->uid] ?? null;
			}
			$position = $uidIndex[$message->uid] ?? null;
			if (isset($position)) {
				$sorted[$position] = $message;
			}
		}
		ksort($sorted);

		return $sorted;
	}

	/**
	 * Get message objects without sorting
	 *
	 * @param int[]|string[]|string $uidSequence array of uids or sequence like 1:*
	 * @param string[]|string $returnProperties See {@see buildFetchProps()}
	 * @param int|null $changedSinceModSeq Modsequence to get only changed messages
	 * @return Message[]
	 * @throws Exception
	 */
	public function getMessagesUnsorted(array|string $uidSequence, array|string $returnProperties = [], ?int $changedSinceModSeq = null): array {

		if (empty($uidSequence)) {
			return [];
		}

		$messages = [];
		foreach ($this->getMessageHeaders($this->parseUidSequence($uidSequence), $returnProperties, $changedSinceModSeq) as $response) {
			$message = $this->createMessageFromFetchResponse($response);
			if ($message) {
				$messages[] = $message;
			}
		}

		return $messages;
	}

	/**
	 * Create a message from a FETCH response
	 *
	 * eg. * 5803 FETCH (UID 5803 FLAGS (\Seen) INTERNALDATE "29-Oct-2010 19:35:58 +0200" RFC822.SIZE 160930
	 * BODYSTRUCTURE (...) BODY[HEADER.FIELDS (SUBJECT FROM DATE)] {67}
	 * Date: Fri, 29 Oct 2010 16:19:22 +0200
	 * From: info@example.com
	 * Subject: Test
	 * )
	 *
	 * @return Message|null Null for a FETCH response without UID, like a flag change that the server reports
	 * @throws Exception
	 */
	private function createMessageFromFetchResponse(Response $response): ?Message {

		$items = $response->getFetchItems();
		if (!isset($items['UID'])) {
			return null;
		}

		$attr = [];
		foreach ($items as $name => $value) {
			switch (true) {
				case $name === 'FLAGS':
					$attr['flags'] = is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
					break;

				case $name === 'INTERNALDATE':
					$attr['internaldate'] = new DateTime((string) $value);
					$attr['internaldate']->setTimezone(new DateTimeZone("UTC"));
					break;

				case $name === 'RFC822.SIZE':
					$attr['size'] = (int) $value;
					break;

				case $name === 'EMAILID' || $name === 'THREADID':
					// eg. EMAILID (M6d99ac3275bb4e) THREADID (T64b478a75b7ea9), THREADID NIL when the server has no threads
					$value = is_array($value) ? ($value[0] ?? null) : $value;
					if (is_string($value)) {
						$attr[$name === 'EMAILID' ? 'emailId' : 'threadId'] = $value;
					}
					break;

				case $name === 'X-GM-MSGID' || $name === 'X-GM-THRID':
					// eg. X-GM-MSGID 1278455344230334865
					if (is_string($value)) {
						$attr[$name === 'X-GM-MSGID' ? 'emailId' : 'threadId'] = $value;
					}
					break;

				case $name === 'MODSEQ':
					// eg. MODSEQ (624140003)
					$attr['modSeq'] = (int) (is_array($value) ? ($value[0] ?? 0) : $value);
					break;

				case $name === 'BODYSTRUCTURE':
					if (is_array($value)) {
						$attr['bodyStructure'] = $value;
					}
					break;

				case str_starts_with($name, 'BODY[HEADER'):
					$attr = array_merge($attr, self::parseHeaders((string) $value));
					break;
			}
		}

		$message = new Message($this, $items['UID']);
		self::setMessageProperties($message, $attr);

		return $message;
	}

	/**
	 * Set the properties of a message from the header fields of its source, as from a FETCH response
	 *
	 * For a message that isn't on an IMAP server, like a linked copy of one.
	 *
	 * @param string $headers The header block, eg. "From: info@example.com\r\nSubject: Test"
	 */
	public static function applyHeaders(Message $message, string $headers): void {
		// only the fields of a message, not the other properties of the object, like a "Uid" or "Flags" header
		self::setMessageProperties($message, array_intersect_key(self::parseHeaders($headers), array_flip(self::HEADER_PROPERTIES)));
	}

	/**
	 * Set message properties from the attributes of a FETCH response or of header fields
	 *
	 * @param array<string, mixed> $attr eg. ['subject' => 'Test', 'to' => 'info@example.com']
	 */
	private static function setMessageProperties(Message $message, array $attr): void {
		foreach ($attr as $prop => $value) {
			if (in_array($prop, self::MIME_DECODE_ATTRIBUTES)) {
				$value = Util::mimeHeaderDecode($value);
			}

			if ($prop == 'to' || $prop == 'cc' || $prop == 'bcc') {
				$value = (new AddressList($value))->toArray();
			}

			if ($prop == 'from' || $prop == 'replyTo' || $prop == 'dispositionNotificationTo') {
				$list = new AddressList($value);
				$value = isset($list[0]) ? $list[0] : null;
			}

			self::setMessageProperty($message, $prop, $value);
		}

		if (!isset($message->date)) {
			//can happen due to parse error
			$message->date = $message->internaldate;
		}
	}

	/**
	 * Set a public property of the message or call its setter
	 *
	 * Properties of the response that the message doesn't have, like "modseq", are skipped.
	 */
	private static function setMessageProperty(Message $message, string $prop, mixed $value): void {
		$setter = 'set' . ucfirst($prop);
		if (method_exists($message, $setter)) {
			$message->$setter($value);
			return;
		}

		if (!property_exists($message, $prop) || !(new \ReflectionProperty($message, $prop))->isPublic()) {
			return;
		}

		switch ($prop) {
			case 'messageId':
			case 'inReplyTo':
			case 'xForwardedMessageId':
				$value = self::parseMessageIds($value)[0] ?? null;
				break;

			case 'references':
				$value = self::parseMessageIds($value);
				break;

			case 'size':
			case 'xPriority':
				$value = (int) $value;
				break;
		}

		$message->$prop = $value;
	}

	/**
	 * Parse a Message-ID, In-Reply-To or References header into a list of message ID's without angle brackets
	 *
	 * Like the email module, see {@see \GO\Email\Model\Message::parseMessageIds()}.
	 *
	 * eg. References: <DUB124-W490C3E1C3A57E495104C6FF34A0@phx.gbl>
	 *  <,<714ec0acc17243a33f40b25f663b03f5@intermesh.group-office.com> <>>
	 *  <DUB124-W4084488AD7C09D18C33FE8F3300@phx.gbl>,<A5CC2BCF-A755-4471-AB58-0BEBECF918D7@intermesh.nl>
	 *
	 * @return string[]
	 */
	private static function parseMessageIds(string $ids): array {
		//remove non ascii chars. Incredimail sends invalid chars.
		$ids = preg_replace('/[[:^print:]]/', '', $ids);

		$result = [];
		foreach (preg_split('/[\s,]+/', $ids) as $id) {
			$id = trim($id, ' <>');
			if ($id !== '') {
				$result[] = $id;
			}
		}
		return array_values(array_unique($result));
	}

	/**
	 * Parse header fields into an array with the lower camel cased names as keys
	 */
	private static function parseHeaders(string $headers): array {

		$attr = [];

		$headers = str_replace("\r", "", trim($headers));
		// unfold, like the old client: "A long\n subject" is "A long subject"
		$headers = preg_replace("/\n\s/", " ", $headers);

		if (empty($headers)) {
			return $attr;
		}

		foreach (explode("\n", $headers) as $line) {
			$parts = explode(':', $line);
			$name = StringUtil::lowerCamelCasify(array_shift($parts));
			$attr[$name] = trim(implode(':', $parts));
		}

		if (isset($attr['date'])) {
			//sometimes headers contain some extra stuff between ()
			$attr['date'] = preg_replace('/\([^\)]*\)/', '', $attr['date']);
			try {
				$attr['date'] = new DateTime($attr['date']);
				$attr['date']->setTimezone(new DateTimeZone("UTC"));
			} catch (Exception $e) {
				go()->debug("Failed to parse date: " . $e->getMessage());
				unset($attr['date']); //we'll use internaldate later instead
			}
		}

		if (isset($attr['xPriority'])) {
			$attr['xPriority'] = (int) $attr['xPriority'];
		}

		return $attr;
	}

	/**
	 * Fetch a single message
	 *
	 * @param bool $noFetchProps Don't fetch properties from IMAP server. Only the UID will be known to the Message object
	 * @param string[]|string $returnProperties See {@see buildFetchProps()}
	 * @return Message|false False when the message doesn't exist
	 * @throws Exception
	 */
	public function getMessage(int|string $uid, bool $noFetchProps = false, array|string $returnProperties = []): Message|false {
		$uid = (int) $uid;

		$this->select();

		if ($noFetchProps) {
			return new Message($this, $uid);
		}

		foreach ($this->getMessageHeaders((string) $uid, $returnProperties) as $response) {
			$message = $this->createMessageFromFetchResponse($response);
			if ($message && $message->uid === $uid) {
				return $message;
			}
		}
		return false;
	}

	/**
	 * Select this mailbox on the IMAP server
	 *
	 * @param bool $refresh Select it again when the connection has it selected already, to read its state
	 */
	public function select(bool $refresh = false): bool {
		if (!$refresh && $this->getSelected()) {
			return true;
		}

		$result = $this->connection->selectMailbox($this->name);
		if (!$result->isOk()) {
			return false;
		}
		$this->readSelectResponse($result);

		return true;
	}

	/**
	 * Take the state of the mailbox from the response to SELECT
	 */
	private function readSelectResponse(CommandResponse $result): void {
		foreach ($result->responses as $response) {
			// eg. * 3 EXISTS
			match ($response->getName()) {
				'EXISTS' => $this->messagesCount = (int) $response->tokens[0],
				'RECENT' => $this->recent = (int) $response->tokens[0],
				default => null
			};
		}

		// eg. * OK [UIDNEXT 4] Predicted next UID
		$this->uidValidity = self::codeValue($result, 'UIDVALIDITY') ?? $this->uidValidity;
		$this->uidNext = self::codeValue($result, 'UIDNEXT') ?? $this->uidNext;
		// eg. * OK [MAILBOXID (F2212ea87-6097-4256-9d51-71338625)] Ok
		$id = $result->getCode('MAILBOXID')[1] ?? null;
		if (is_array($id) && is_string($id[0] ?? null)) {
			$this->id = $id[0];
		}
		// a mailbox that doesn't keep mod sequences answers * OK [NOMODSEQ]
		$this->highestModSeq = $result->getCode('NOMODSEQ') !== null ? null : self::codeValue($result, 'HIGHESTMODSEQ') ?? $this->highestModSeq;
	}

	/**
	 * Get what changed since an earlier state of this mailbox: the flags that changed, the new messages and the
	 * messages that were expunged
	 *
	 * Keep {@see getUidValidity()} and {@see getHighestModSeq()} of a full read, or of the result of this function,
	 * for the next call.
	 *
	 * With QRESYNC turned on ({@see Connection::enable()}) the server tells all of it when the mailbox is selected.
	 * With only CONDSTORE, like Gmail, it tells the changed messages. The expunged ones are then found by searching
	 * for the known UIDs.
	 *
	 * @link https://tools.ietf.org/html/rfc7162
	 * @param int $uidValidity The UID validity of the earlier state
	 * @param int $modSeq The highest mod sequence of the earlier state
	 * @param int[]|string|null $knownUids The UIDs the client has, eg. "1:100,105", to find the expunged ones without
	 *   QRESYNC. Without them, only QRESYNC can tell which messages were expunged.
	 * @return MailboxChanges See {@see MailboxChanges::$reset} for when the client has to read everything again
	 * @throws Exception
	 */
	public function getChanges(int $uidValidity, int $modSeq, array|string|null $knownUids = null): MailboxChanges {
		$qresync = $this->connection->isEnabled('QRESYNC');
		if (!$qresync && !$this->connection->hasCapability('CONDSTORE')) {
			return new MailboxChanges(true, null, null);
		}

		if (is_string($knownUids) && str_contains($knownUids, '*')) {
			throw new \InvalidArgumentException("The known UIDs can't contain *");
		}
		$known = isset($knownUids) ? $this->uidSequences($knownUids) : [];
		if ($qresync) {
			// Without the known UIDs: with them the server may leave out the messages outside them (RFC 7162 3.2.5.2),
			// and Dovecot does, so new messages would be missing. VANISHED may then name UIDs the client never knew.
			$parameters = 'QRESYNC (' . $uidValidity . ' ' . $modSeq . ')';
		} else {
			$parameters = 'CONDSTORE';
		}
		$result = $this->connection->selectMailbox($this->name, $parameters);
		if (!$result->isOk()) {
			throw new Exception($result->getStatusText());
		}
		$this->readSelectResponse($result);

		if ($this->uidValidity !== $uidValidity || !isset($this->highestModSeq)) {
			// the UIDs of the earlier state aren't valid anymore, or the server doesn't keep mod sequences here
			return new MailboxChanges(true, $this->uidValidity, $this->highestModSeq);
		}

		if ($qresync) {
			$responses = $result->responses;
		} else if ($this->messagesCount === 0) {
			// 1:* is no valid set in an empty mailbox
			$responses = [];
		} else {
			$fetch = $this->connection->execute('UID FETCH 1:* (FLAGS) (CHANGEDSINCE ' . $modSeq . ')');
			if (!$fetch->isOk()) {
				throw new Exception($fetch->getStatusText());
			}
			$responses = $fetch->responses;
		}

		$changed = [];
		$vanished = [];
		foreach ($responses as $response) {
			if ($response->getName() === 'VANISHED') {
				// eg. * VANISHED (EARLIER) 41,43:116
				$set = $response->tokens[count($response->tokens) - 1];
				if (is_string($set)) {
					$vanished[] = $set;
				}
				continue;
			}
			$items = $response->getFetchItems();
			if (!isset($items['UID'])) {
				continue;
			}
			$changed[(int) $items['UID']] = [
				'flags' => is_array($items['FLAGS'] ?? null) ? array_values(array_filter($items['FLAGS'], 'is_string')) : [],
				// eg. MODSEQ (624140003)
				'modseq' => (int) (is_array($items['MODSEQ'] ?? null) ? $items['MODSEQ'][0] : ($items['MODSEQ'] ?? 0)),
			];
		}

		if ($qresync) {
			$vanished = $vanished ? implode(',', $vanished) : '';
		} else if ($known) {
			$vanished = $this->findExpunged($known);
		} else {
			$vanished = null;
		}

		return new MailboxChanges(false, $this->uidValidity, $this->highestModSeq, $changed, $vanished);
	}

	/**
	 * The UIDs of the list that aren't in the mailbox anymore
	 *
	 * The sets are compared as ranges, so a large mailbox doesn't make a list of all its UIDs. With ESEARCH the server
	 * returns the UIDs it found as ranges too.
	 *
	 * @param string[] $sequences See {@see uidSequences()}
	 * @return string eg. "3:5,8", empty when all are there
	 * @throws Exception
	 */
	private function findExpunged(array $sequences): string {
		$esearch = $this->connection->hasCapability('ESEARCH');
		$present = [];
		foreach ($sequences as $sequence) {
			if ($esearch) {
				$result = $this->connection->execute('UID SEARCH RETURN (ALL) UID ' . $sequence);
				foreach ($result->find('ESEARCH') as $response) {
					// eg. * ESEARCH (TAG "A5") UID ALL 1:3,5, without ALL when nothing was found
					foreach ($response->tokens as $i => $token) {
						if (is_string($token) && strtoupper($token) === 'ALL' && is_string($response->tokens[$i + 1] ?? null)) {
							$present[] = $response->tokens[$i + 1];
						}
					}
				}
			} else {
				$result = $this->connection->execute('UID SEARCH UID ' . $sequence);
				$present = array_merge($present, $this->uidSequences(array_map('intval', self::parseUidList($result, 'SEARCH'))));
			}
			if (!$result->isOk()) {
				throw new Exception($result->getStatusText());
			}
		}

		$expunged = self::subtractRanges(self::parseRanges(implode(',', $sequences)), self::parseRanges(implode(',', $present)));
		return implode(',', array_map(fn(array $range) => $range[0] === $range[1] ? (string) $range[0] : $range[0] . ':' . $range[1], $expunged));
	}

	/**
	 * The ranges of a UID set, sorted and merged
	 *
	 * @param string $set eg. "5,1:3,4"
	 * @return array{0: int, 1: int}[] eg. [[1, 5]]
	 */
	private static function parseRanges(string $set): array {
		$ranges = [];
		foreach ($set === '' ? [] : explode(',', $set) as $part) {
			$startEnd = explode(':', $part);
			$start = (int) $startEnd[0];
			$end = (int) ($startEnd[1] ?? $startEnd[0]);
			$ranges[] = [min($start, $end), max($start, $end)];
		}
		usort($ranges, fn(array $a, array $b) => $a[0] <=> $b[0]);

		$merged = [];
		foreach ($ranges as $range) {
			$last = count($merged) - 1;
			if ($last >= 0 && $range[0] <= $merged[$last][1] + 1) {
				$merged[$last][1] = max($merged[$last][1], $range[1]);
			} else {
				$merged[] = $range;
			}
		}
		return $merged;
	}

	/**
	 * The UIDs of the first ranges that aren't in the second
	 *
	 * @param array{0: int, 1: int}[] $ranges Sorted and merged, see {@see parseRanges()}
	 * @param array{0: int, 1: int}[] $remove Sorted and merged
	 * @return array{0: int, 1: int}[]
	 */
	private static function subtractRanges(array $ranges, array $remove): array {
		$result = [];
		$r = 0;
		foreach ($ranges as [$start, $end]) {
			// skip the ranges to remove that end before this one
			while (isset($remove[$r]) && $remove[$r][1] < $start) {
				$r++;
			}
			for ($i = $r; isset($remove[$i]) && $remove[$i][0] <= $end; $i++) {
				if ($remove[$i][0] > $start) {
					$result[] = [$start, $remove[$i][0] - 1];
				}
				$start = max($start, $remove[$i][1] + 1);
			}
			if ($start <= $end) {
				$result[] = [$start, $end];
			}
		}
		return $result;
	}

	/**
	 * The number of a response code like [UIDNEXT 4]
	 */
	private static function codeValue(CommandResponse $result, string $name): ?int {
		$code = $result->getCode($name);
		return isset($code[1]) && is_string($code[1]) ? (int) $code[1] : null;
	}

	/**
	 * Get the UIDs sorted
	 *
	 * The server sorts them when it can (SORT capability). Otherwise, like on Gmail, the sort keys are fetched and
	 * sorted here.
	 *
	 * @param string $sort 'ARRIVAL', 'DATE', 'SUBJECT', 'FROM', 'TO', 'CC' or 'SIZE'
	 * @param string $filter IMAP search criteria
	 * @return string[]|false UID list ['1','2'], false when the command failed
	 * @throws Exception
	 */
	public function sort(string $sort = 'DATE', bool $reverse = true, string $filter = "ALL"): array|false {
		$sort = strtoupper($sort);
		if (!in_array($sort, self::SORT_KEYS, true)) {
			throw new Exception("Invalid sort key: " . $sort);
		}

		if (!$this->select()) {
			return false;
		}

		if ($this->connection->hasCapability('SORT')) {
			// a filter without 8-bit characters is sent as US-ASCII, which every server supports
			$charset = preg_match('/[\x80-\xff]/', $filter) && mb_check_encoding($filter, 'UTF-8') ? 'UTF-8' : 'US-ASCII';
			$result = $this->connection->execute('UID SORT (' . $sort . ') ' . $charset . ' ' . $filter);
			if (!$result->isOk() && $charset === 'UTF-8' && stripos($result->getStatusText(), 'utf') !== false) {
				// some servers can't sort with UTF-8
				$result = $this->connection->execute('UID SORT (' . $sort . ') US-ASCII ' . $filter);
			}
			if (!$result->isOk()) {
				return false;
			}
			$uids = self::parseUidList($result, 'SORT');
		} else {
			$uids = $this->clientSideSort($sort, $filter);
			if ($uids === false) {
				return false;
			}
		}

		return $reverse ? array_reverse($uids) : $uids;
	}

	/**
	 * Sort by fetching the sort key of every message, for a server without SORT
	 *
	 * @return string[]|false
	 * @throws Exception
	 */
	private function clientSideSort(string $sort, string $filter): array|false {
		if (trim($filter) === '' || strtoupper(trim($filter)) === 'ALL') {
			if ($this->messagesCount === 0) {
				return [];
			}
			$sequences = ['1:*'];
		} else {
			$uids = $this->search($filter);
			if ($uids === false) {
				return false;
			}
			$sequences = array_map(fn(array $chunk) => implode(',', $chunk), array_chunk($uids, self::SORT_CHUNK_SIZE));
		}

		$byDateHeader = $sort === 'DATE' && $this->connection->getClientSortOnDate();
		$item = match (true) {
			$sort === 'SIZE' => 'RFC822.SIZE',
			in_array($sort, ['SUBJECT', 'FROM', 'TO', 'CC']) => 'BODY.PEEK[HEADER.FIELDS (' . $sort . ')]',
			$byDateHeader => 'INTERNALDATE BODY.PEEK[HEADER.FIELDS (DATE)]',
			default => 'INTERNALDATE'
		};

		$keys = [];
		foreach ($sequences as $sequence) {
			$result = $this->connection->execute('UID FETCH ' . $sequence . ' (' . $item . ')');
			if (!$result->isOk()) {
				return false;
			}
			foreach ($result->find('FETCH') as $response) {
				$items = $response->getFetchItems();
				if (isset($items['UID'])) {
					$keys[(int) $items['UID']] = $this->getSortKey($sort, $items);
				}
			}
		}

		$uids = array_keys($keys);
		usort($uids, function (int $a, int $b) use ($keys) {
			$order = is_string($keys[$a]) ? strcmp($keys[$a], $keys[$b]) : $keys[$a] <=> $keys[$b];
			return $order ?: $a <=> $b;
		});
		return array_map('strval', $uids);
	}

	/**
	 * The value to sort a message on, from the items of its FETCH response
	 *
	 * Subjects are compared without "Re:" and "Fwd:" and addresses by their e-mail address, like the server does
	 * (RFC 5256), both case-insensitive.
	 */
	private function getSortKey(string $sort, array $items): int|string {
		if ($sort === 'SIZE') {
			return (int) ($items['RFC822.SIZE'] ?? 0);
		}

		$headers = [];
		foreach ($items as $name => $value) {
			if (str_starts_with($name, 'BODY[HEADER') && is_string($value)) {
				$headers = self::parseHeaders($value);
			}
		}

		switch ($sort) {
			case 'SUBJECT':
				$subject = Util::mimeHeaderDecode((string) ($headers['subject'] ?? ''));
				$subject = preg_replace('/^(\s*(re|fwd?|aw|wg)(\[\d+])?\s*:\s*)+/i', '', $subject);
				return mb_strtolower(trim($subject));

			case 'FROM':
			case 'TO':
			case 'CC':
				$list = new AddressList((string) ($headers[strtolower($sort)] ?? ''));
				return isset($list[0]) ? strtolower($list[0]->getEmail()) : '';

			case 'DATE':
				if (isset($headers['date']) && $headers['date'] instanceof DateTime) {
					return $headers['date']->getTimestamp();
				}
				// no break: without a Date header the arrival time is used

			default:
				return isset($items['INTERNALDATE']) ? (int) strtotime((string) $items['INTERNALDATE']) : 0;
		}
	}

	/**
	 * Search the mailbox for UID's.
	 *
	 * @param string $filter IMAP search criteria
	 * @return string[]|false UID list ['1','2'], false when the command failed
	 * @throws Exception
	 */
	public function search(string $filter = "ALL"): array|false {
		if (!$this->select()) {
			return false;
		}

		// some servers don't accept CHARSET, so it's only sent when needed
		$charset = preg_match('/[\x80-\xff]/', $filter) ? 'CHARSET UTF-8 ' : '';
		$result = $this->connection->execute('UID SEARCH ' . $charset . $filter);

		if (!$result->isOk()) {
			return false;
		}

		return self::parseUidList($result, 'SEARCH');
	}

	/**
	 * Get the UIDs of a SORT or SEARCH response
	 *
	 * @param string $name "SORT" or "SEARCH"
	 * @return string[]
	 */
	private static function parseUidList(CommandResponse $result, string $name): array {
		$uids = [];
		foreach ($result->find($name) as $response) {
			// eg. * SEARCH 1 3 5
			foreach (array_slice($response->tokens, 1) as $uid) {
				if (is_string($uid)) {
					$uids[] = $uid;
				}
			}
		}
		return $uids;
	}

	/**
	 * Build the items for a FETCH command
	 *
	 * @param string[]|string $returnProperties The items to fetch: "FLAGS", "INTERNALDATE", "SIZE", "BODYSTRUCTURE" and
	 *   header fields "SUBJECT", "FROM", "DATE", "CONTENT-TYPE", "X-PRIORITY", "TO", "CC", "BCC", "REPLY-TO",
	 *   "DISPOSITION-NOTIFICATION-TO", "MESSAGE-ID", "REFERENCES", "IN-REPLY-TO", as an array or comma separated.
	 *   Empty for all. "X-FORWARDED-MESSAGE-ID" is fetched only when it's named.
	 */
	private function buildFetchProps(array|string $returnProperties = []): string {
		if (is_string($returnProperties)) {
			$returnProperties = $returnProperties === '' ? [] : array_map('trim', explode(',', $returnProperties));
		}

		$availableFields = [
			'FLAGS',
			'INTERNALDATE',
			'SIZE',
			'BODYSTRUCTURE' //Important that this one comes last for parsing in Message model
		];

		$props = [];
		foreach ($availableFields as $field) {
			if (empty($returnProperties) || in_array($field, $returnProperties)) {
				$props[] = $field == 'SIZE' ? 'RFC822.SIZE' : $field;
			}
		}

		$availableBodyProps = ["SUBJECT", "FROM", "DATE", "CONTENT-TYPE", "X-PRIORITY", "TO", "CC", "BCC", "REPLY-TO", "DISPOSITION-NOTIFICATION-TO", "MESSAGE-ID", "REFERENCES", "IN-REPLY-TO"];

		$bodyProps = [];
		foreach ($availableBodyProps as $field) {
			if (empty($returnProperties) || in_array($field, $returnProperties)) {
				$bodyProps[] = $field;
			}
		}
		// only when named, so the FETCH for all stays as it was
		if (in_array('X-FORWARDED-MESSAGE-ID', $returnProperties)) {
			$bodyProps[] = 'X-FORWARDED-MESSAGE-ID';
		}

		if ($this->connection->isEnabled('CONDSTORE')) {
			$props[] = 'MODSEQ';
		}

		if (empty($returnProperties) || array_intersect(['EMAILID', 'THREADID'], $returnProperties)) {
			// stable IDs, see Message::$emailId
			if ($this->connection->hasCapability('OBJECTID')) {
				$props[] = 'EMAILID THREADID';
			} else if ($this->connection->hasCapability('X-GM-EXT-1')) {
				$props[] = 'X-GM-MSGID X-GM-THRID';
			}
		}

		if (!empty($bodyProps)) {
			$props[] = 'BODY.PEEK[HEADER.FIELDS (' . implode(' ', $bodyProps) . ')]';
		}

		return implode(' ', $props);
	}

	/**
	 * @param string[]|string $returnProperties See {@see buildFetchProps()}
	 * @return Response[] The FETCH responses
	 * @throws Exception
	 */
	private function getMessageHeaders(string $uidSequence, array|string $returnProperties = [], ?int $changedSinceModSeq = null): array {

		$this->select();

		$command = 'UID FETCH ' . $uidSequence . ' (' . $this->buildFetchProps($returnProperties) . ')';

		if (isset($changedSinceModSeq)) {
			$command .= ' (CHANGEDSINCE ' . $changedSinceModSeq . ')';
		}

		$result = $this->connection->execute($command);

		if (!$result->isOk()) {
			throw new Exception($result->getStatusText());
		}

		return $result->find('FETCH');
	}

	/**
	 * The first bytes of the same body part of several messages, without setting \Seen
	 *
	 * For a preview, which needs the start of the text only: the data is still encoded with the Content-Transfer-Encoding
	 * of the part, and may end in the middle of an encoded character.
	 *
	 * @param int[] $uids
	 * @param string $partNumber eg. "1" or "1.2"
	 * @param int $bytes The most bytes of the part to return
	 * @return array<int, string>|false The data by UID, without the messages the server didn't return. False when the
	 *   command failed.
	 * @throws Exception
	 */
	public function fetchPartialParts(array $uids, string $partNumber, int $bytes): array|false {
		if (!preg_match('/^[1-9][0-9]*(\.[1-9][0-9]*)*$/', $partNumber) || $bytes < 1) {
			throw new Exception("Invalid part number or size");
		}
		if (empty($uids)) {
			return [];
		}
		if (!$this->select()) {
			return false;
		}
		$sequence = $this->parseUidSequence(array_map('intval', $uids));
		$result = $this->connection->execute('UID FETCH ' . $sequence . ' (BODY.PEEK[' . $partNumber . ']<0.' . $bytes . '>)');
		if (!$result->isOk()) {
			return false;
		}

		$data = [];
		foreach ($result->find('FETCH') as $response) {
			$items = $response->getFetchItems();
			if (!isset($items['UID'])) {
				continue;
			}
			foreach ($items as $name => $value) {
				// eg. BODY[1]<0>
				if (str_starts_with($name, 'BODY[')) {
					$data[(int) $items['UID']] = is_string($value) ? $value : '';
				}
			}
		}
		return $data;
	}

	/**
	 * Quote an ACL identifier, like an email address with an @
	 *
	 * @throws Exception When the identifier would break the command
	 */
	private static function quoteAclIdentifier(string $identifier): string {
		if (strpbrk($identifier, "\r\n\0") !== false) {
			throw new Exception("INVALID IMAP INPUT DETECTED: ACL identifier contains line breaks");
		}
		return '"' . Utils::escape($identifier) . '"';
	}

	/**
	 * Get the rights of the logged in user on this mailbox (MYRIGHTS)
	 *
	 * The rights are letters of RFC 4314, eg. "lrswipkxtecda": l = see the mailbox, r = read, s = keep seen, w = write
	 * other flags, i = insert, p = post, k = create mailboxes, x = delete the mailbox, t = delete messages, e =
	 * expunge, a = administer.
	 *
	 * @link https://tools.ietf.org/html/rfc4314#section-3.5
	 * @return string|false False when the server has no ACL, then the user may do everything in their own mailboxes
	 * @throws Exception
	 */
	public function getMyRights(): string|false {
		if (!$this->connection->hasCapability('ACL')) {
			return false;
		}

		$result = $this->connection->execute('MYRIGHTS "' . Utils::escape(Utils::utf7Encode($this->name)) . '"');
		// eg. * MYRIGHTS INBOX lrswipkxtecda
		$rights = $result->find('MYRIGHTS')[0]->tokens[2] ?? null;
		if (!$result->isOk() || !is_string($rights)) {
			return false;
		}
		return $rights;
	}

	/**
	 * Get the access control list of this mailbox
	 *
	 * @return array{identifier: string, permissions: string}[]|false False when the command failed
	 * @throws Exception
	 */
	public function getAcl(): array|false {
		$result = $this->connection->execute('GETACL "' . Utils::escape(Utils::utf7Encode($this->name)) . '"');

		if (!$result->isOk()) {
			return false;
		}

		$acl = [];
		foreach ($result->find('ACL') as $response) {
			// eg. * ACL "INBOX" user lrswipkxtecda "other user" lr
			$tokens = $response->tokens;
			for ($i = 2, $c = count($tokens); $i + 1 < $c; $i += 2) {
				$acl[] = ['identifier' => (string) $tokens[$i], 'permissions' => (string) $tokens[$i + 1]];
			}
		}
		return $acl;
	}

	/**
	 * Set the permissions of a user or group on this mailbox
	 *
	 * @param string $permissions Rights of RFC 4314, eg. "lrs"
	 * @throws Exception
	 */
	public function setAcl(string $identifier, string $permissions): bool {
		if (!preg_match('/^[a-z0-9]*$/', $permissions)) {
			throw new Exception("INVALID IMAP INPUT DETECTED: invalid ACL permissions");
		}

		return $this->connection->execute('SETACL "' . Utils::escape(Utils::utf7Encode($this->name)) . '" ' . self::quoteAclIdentifier($identifier) . ' ' . $permissions)->isOk();
	}

	/**
	 * Remove the permissions of a user or group on this mailbox
	 *
	 * @throws Exception
	 */
	public function deleteAcl(string $identifier): bool {
		return $this->connection->execute('DELETEACL "' . Utils::escape(Utils::utf7Encode($this->name)) . '" ' . self::quoteAclIdentifier($identifier))->isOk();
	}

	/**
	 * Set or clear flags on messages in this mailbox
	 *
	 * Flags can be:
	 *
	 * \Seen
	 * \Answered
	 * \Flagged
	 * \Deleted
	 * $Forwarded
	 * other custom flags
	 *
	 * @param int[]|string[]|string|int $uidSequence UID's eg: 1:* OR 1:5 OR 1,2,3
	 * @param string[] $flags
	 * @throws \InvalidArgumentException When a flag isn't a valid IMAP flag
	 * @throws Exception
	 */
	public function setFlags(array|string|int $uidSequence, array $flags, bool $clear = false): bool {
		$flagList = self::flagList($flags);

		$this->select();

		foreach ($this->uidSequences($uidSequence) as $sequence) {
			$command = "UID STORE " . $sequence . " " . ($clear ? '-' : '+') . "FLAGS.SILENT " . $flagList;
			if (!$this->connection->execute($command)->isOk()) {
				return false;
			}
		}
		return true;
	}

	/**
	 * A parenthesized flag list for a command, eg. (\Seen $label1)
	 *
	 * Flags can come from the browser, so they are checked: a system flag like \Seen or a keyword (RFC 3501 flag).
	 *
	 * @param string[] $flags
	 * @throws \InvalidArgumentException When a flag isn't a valid IMAP flag
	 */
	private static function flagList(array $flags): string {
		foreach ($flags as $flag) {
			// an atom, without the atom-specials ( ) { SP CTL % * " \ ]
			if (!preg_match('/^\\\\?[^\x00-\x20\x7f-\xff(){%*"\\\\\]]+$/', $flag)) {
				throw new \InvalidArgumentException("Invalid IMAP flag: " . json_encode($flag));
			}
		}
		return '(' . implode(' ', $flags) . ')';
	}

	/**
	 * Expunge the mailbox
	 *
	 * Will delete all messages in the mailbox with the \Deleted flag set.
	 *
	 * @throws Exception
	 */
	public function expunge(): bool {
		return $this->connection->execute("EXPUNGE")->isOk();
	}

	/**
	 * Expunge only these messages, when they have the \Deleted flag (UID EXPUNGE)
	 *
	 * Unlike {@see expunge()}, messages that another client marked as deleted stay.
	 *
	 * @link https://tools.ietf.org/html/rfc4315#section-2.1
	 * @param int[]|string[]|string|int $uidSequence
	 * @throws Exception When the server can't expunge single messages (no UIDPLUS)
	 */
	public function expungeMessages(array|string|int $uidSequence): bool {
		if (!$this->connection->hasCapability('UIDPLUS')) {
			throw new Exception("The IMAP server can't expunge single messages (UIDPLUS)");
		}

		$this->select();

		foreach ($this->uidSequences($uidSequence) as $sequence) {
			if (!$this->connection->execute("UID EXPUNGE " . $sequence)->isOk()) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Append a message to this mailbox
	 *
	 * @param \go\core\mail\Message|string|resource $message The message, its MIME source or a stream of the source,
	 *   like a file. A stream is sent from its current position without reading it into memory.
	 * @param string[]|null $flags eg. ["\Seen"], see {@see setFlags()}
	 * @param \DateTimeInterface|null $receivedAt The arrival time (INTERNALDATE), or null for now
	 * @return int|bool The UID of the new message when the server returned it, or whether the append succeeded
	 * @throws \InvalidArgumentException When a flag isn't a valid IMAP flag
	 * @throws Exception
	 */
	public function appendMessage(mixed $message, ?array $flags = null, ?\DateTimeInterface $receivedAt = null): int|bool {
		//Select mailbox first so we can predict the UID.
		$this->select();

		$command = 'APPEND "' . Utils::escape(Utils::utf7Encode($this->name)) . '" ' . self::flagList($flags ?? []);
		if (isset($receivedAt)) {
			$command .= ' "' . $receivedAt->format("d-M-Y H:i:s O") . '"';
		}
		$this->connection->sendCommand($command, $message instanceof \go\core\mail\Message ? $message->toString() : $message);
		$result = $this->connection->getResponse();

		//A96 OK [APPENDUID 1291728129 165] Append completed.
		$code = $result->isOk() ? $result->status->code : null;
		if (($code[0] ?? null) === 'APPENDUID' && isset($code[2])) {
			return (int) $code[2];
		}
		return $result->isOk();
	}

	/**
	 * Check a UID set before it goes into a command
	 *
	 * @param string $uidSet eg. 1:5,7,9:*
	 * @throws \InvalidArgumentException When it isn't a UID set
	 */
	private static function assertUidSet(string $uidSet): string {
		if (!preg_match('/^(\d+|\*)(:(\d+|\*))?(,(\d+|\*)(:(\d+|\*))?)*$/', $uidSet)) {
			throw new \InvalidArgumentException("Invalid UID set: " . json_encode($uidSet));
		}
		return $uidSet;
	}

	/**
	 * @param int[]|string[]|string|int $uidSequence
	 */
	private function parseUidSequence(array|string|int $uidSequence): string {
		return is_array($uidSequence) ? implode(',', array_map('intval', $uidSequence)) : self::assertUidSet((string) $uidSequence);
	}

	/**
	 * Turn UIDs into UID sequences that fit in a command
	 *
	 * An array of UIDs is written with ranges: [1, 2, 3, 5] becomes "1:3,5". When that is too long, it's split up.
	 *
	 * @param int[]|string[]|string|int $uidSequence
	 * @return string[] eg. ["1:3,5"]. Empty for an empty array.
	 */
	private function uidSequences(array|string|int $uidSequence): array {
		if (!is_array($uidSequence)) {
			return [self::assertUidSet((string) $uidSequence)];
		}

		$uids = array_unique(array_map('intval', $uidSequence));
		sort($uids);

		$ranges = [];
		$start = $end = null;
		foreach ($uids as $uid) {
			if (isset($end) && $uid === $end + 1) {
				$end = $uid;
				continue;
			}
			if (isset($start)) {
				$ranges[] = $start === $end ? (string) $start : $start . ':' . $end;
			}
			$start = $end = $uid;
		}
		if (isset($start)) {
			$ranges[] = $start === $end ? (string) $start : $start . ':' . $end;
		}

		$sequences = [];
		$sequence = '';
		foreach ($ranges as $range) {
			if ($sequence !== '' && strlen($sequence) + strlen($range) + 1 > self::MAX_UID_SEQUENCE_LENGTH) {
				$sequences[] = $sequence;
				$sequence = '';
			}
			$sequence .= ($sequence === '' ? '' : ',') . $range;
		}
		if ($sequence !== '') {
			$sequences[] = $sequence;
		}
		return $sequences;
	}

	/**
	 * Run a COPY or MOVE command for every UID sequence
	 *
	 * @param string $command "COPY" or "MOVE"
	 * @return array|bool See {@see copyMessages()}
	 */
	private function transferMessages(string $command, array|string|int $uidSequence, string $targetMailbox): array|bool {
		$copied = [];
		$complete = true;
		foreach ($this->uidSequences($uidSequence) as $sequence) {
			$result = $this->connection->execute("UID " . $command . " " . $sequence . " \"" . Utils::escape(Utils::utf7Encode($targetMailbox)) . "\"");
			if (!$result->isOk()) {
				return false;
			}
			$uids = $this->getCopiedUids($result);
			if (isset($uids)) {
				$copied += $uids;
			} else {
				$complete = false;
			}
		}
		return $complete && $copied ? $copied : true;
	}

	/**
	 * Converts an uid sequence string to an array of single UID's
	 *
	 * eg. 1,2:4,6 becomes [1,2,3,4,6]
	 *
	 * @return int[]
	 */
	public static function expandUidSequence(string $uidSequence): array {
		$uids = [];
		foreach (explode(',', $uidSequence) as $part) {
			$startEnd = explode(':', $part);
			$uids = array_merge($uids, range((int) $startEnd[0], (int) ($startEnd[1] ?? $startEnd[0])));
		}
		return $uids;
	}

	/**
	 * Copy messages from this mailbox to another mailbox
	 *
	 * {@link https://tools.ietf.org/html/rfc2359#section-4.3}
	 *
	 * @param int[]|string[]|string|int $uidSequence
	 * @return array|bool False on failure, the new UID's with the old UID's as key when the server returns them, eg.
	 *   [123 => 3232, 2323 => 32434], otherwise true
	 * @throws Exception
	 */
	public function copyMessages(array|string|int $uidSequence, string $targetMailbox): array|bool {
		$this->select();

		return $this->transferMessages('COPY', $uidSequence, $targetMailbox);
	}

	/**
	 * The new UID's of copied or moved messages
	 *
	 * eg. A4 OK [COPYUID 1407933079 92 60] Copy completed. A MOVE has it in an untagged response:
	 * * OK [COPYUID 1407933079 92 60] Moved UIDs.
	 *
	 * @return array<int, int>|null The new UID's with the old UID's as key, or null when the server didn't return them
	 */
	private function getCopiedUids(CommandResponse $result): ?array {
		$code = $result->getCode('COPYUID');
		if (!isset($code[2], $code[3]) || !is_string($code[2]) || !is_string($code[3])) {
			return null;
		}
		$old = self::expandUidSequence($code[2]);
		$new = self::expandUidSequence($code[3]);
		return count($old) === count($new) ? array_combine($old, $new) : null;
	}

	/**
	 * Move messages from this mailbox to another mailbox
	 *
	 * Uses MOVE when the server has it, otherwise the messages are copied and deleted.
	 *
	 * @link https://tools.ietf.org/html/rfc6851
	 * @param int[]|string[]|string|int $uidSequence
	 * @param bool $expunge Expunge the mailbox after the copy. Without expunge, the messages stay with the \Deleted
	 *   flag, so MOVE isn't used.
	 * @return array|bool See {@see copyMessages()}
	 * @throws Exception
	 */
	public function moveMessages(array|string|int $uidSequence, string $targetMailbox, bool $expunge = true): array|bool {
		if ($expunge && $this->connection->hasCapability('MOVE')) {
			$this->select();
			return $this->transferMessages('MOVE', $uidSequence, $targetMailbox);
		}

		$newUidSequence = $this->copyMessages($uidSequence, $targetMailbox);
		if ($newUidSequence === false) {
			return false;
		}

		if (!$this->deleteMessages($uidSequence, $expunge)) {
			return false;
		}

		return $newUidSequence;
	}

	/**
	 * Delete messages from this mailbox
	 *
	 * @param int[]|string[]|string|int $uidSequence
	 * @throws Exception
	 */
	public function deleteMessages(array|string|int $uidSequence, bool $expunge = true): bool {
		if (!$this->setFlags($uidSequence, ['\Deleted', '\Seen'])) {
			return false;
		}

		return !$expunge || $this->expunge();
	}

	/**
	 * Send a command with the name of this mailbox and throw an exception when it fails
	 *
	 * @param string $command eg. SUBSCRIBE
	 * @throws Exception
	 */
	private function mailboxCommand(string $command): bool {
		$result = $this->connection->execute($command . ' "' . Utils::escape(Utils::utf7Encode($this->name)) . '"');

		if (!$result->isOk()) {
			throw new Exception($result->getStatusText());
		}

		return true;
	}

	/**
	 * Subscribe this mailbox
	 *
	 * @throws Exception
	 */
	public function subscribe(): bool {
		return $this->mailboxCommand('SUBSCRIBE');
	}

	/**
	 * Unsubscribe this mailbox
	 *
	 * @throws Exception
	 */
	public function unsubscribe(): bool {
		return $this->mailboxCommand('UNSUBSCRIBE');
	}

	/**
	 * Delete this mailbox, and unsubscribe it first
	 *
	 * A server may refuse to unsubscribe a mailbox that isn't subscribed: then it's deleted all the same.
	 *
	 * @throws Exception When the server refuses to delete it
	 */
	public function delete(): bool {
		try {
			$this->unsubscribe();
		} catch (Exception $e) {
			go()->debug("Unsubscribing " . $this->name . " before deleting it failed: " . $e->getMessage());
		}
		return $this->mailboxCommand('DELETE');
	}
}
