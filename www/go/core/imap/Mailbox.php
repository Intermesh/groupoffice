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
	 * Uid of the first message of each thread, indexed by the uid of each message, see {@see threadSort()}
	 *
	 * @var array<int|string, int|string>
	 */
	private array $threadUidIndex = [];

	public function __construct(private Connection $connection) {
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

		$this->connection->sendCommand($command);
		$response = $this->connection->getResponse();

		if (!$response['success']) {
			throw new Exception($response['status']);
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
	 * Mailbox delimiter
	 *
	 * Usually "/" or "."
	 */
	protected function getDelimiter(): ?string {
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

		$connection->sendCommand($cmd);
		$response = $connection->getResponse();

		if (!$response['success'] || !isset($response['data'][0][0])) {
			return false;
		}

		return self::createFromImapListResponse($connection, $response['data'][0][0]);
	}

	/**
	 * Create a mailbox from a line of a LIST or LSUB response
	 *
	 * @param string $responseLine eg. * LIST (\HasNoChildren) "/" Trash
	 */
	private static function createFromImapListResponse(Connection $connection, string $responseLine): Mailbox {

		$lineParts = str_getcsv($responseLine, ' ', '"', "");

		$mailbox = new Mailbox($connection);

		$mailbox->name = Utils::utf7Decode(array_pop($lineParts));
		$mailbox->delimiter = array_pop($lineParts);

		while ($part = array_pop($lineParts)) {
			$flag = strtolower(trim($part, '\()'));
			if ($flag == 'list' || $flag == 'lsub') {
				break;
			}
			if (!empty($flag)) {
				$mailbox->flags[] = $flag;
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
	 * @return array|false eg. ['messages' => 1, 'unseen' => 1], false when the command failed
	 * @throws Exception
	 */
	public function getStatus(array $props = ['messages', 'uidnext', 'unseen', 'highestmodseq']): array|false {

		if ($this->getSelected()) {
			$this->connection->unselectMailbox();
		}

		$props = array_map("strtoupper", $props);

		$cmd = 'STATUS "' . Utils::escape(Utils::utf7Encode($this->name)) . '" (' . implode(' ', $props) . ')';

		$this->connection->sendCommand($cmd);
		$response = $this->connection->getResponse();

		if (!$response['success'] || !isset($response['data'][0][0])) {
			return false;
		}

		//remove mailbox name
		$str = str_replace(Utils::escape(Utils::utf7Encode($this->name)), '', $response['data'][0][0]);
		$parts = explode(' ', $str);

		$status = ['mailbox' => $parts[1]];

		for ($i = 3, $c = count($parts); $i < $c; $i++) {
			$name = trim($parts[$i], ' ()');

			$i++;
			if (!isset($parts[$i]) || $parts[$i] === '') {
				throw new Exception("Expected another part in the array: " . var_export($parts, true));
			}

			$status[strtolower($name)] = (int) trim($parts[$i], ' ()');
		}

		return $status;
	}

	/**
	 * Get the UID validity
	 *
	 * {@see http://tools.ietf.org/html/rfc4551}
	 */
	public function getUidValidity(): ?int {
		if (!isset($this->uidValidity)) {
			$this->select();
		}
		return $this->uidValidity;
	}

	/**
	 * Get number of recent messages
	 */
	public function getRecent(): ?int {
		if (!isset($this->recent)) {
			$this->select();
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
			$this->select();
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
		return in_array('noselect', $this->flags);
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
		$this->connection->sendCommand($cmd);
		$response = $this->connection->getResponse();

		$mailboxes = [];
		foreach ($response['data'] as $responseLine) {
			if (isset($responseLine[0])) {
				$mailboxes[] = self::createFromImapListResponse($this->connection, $responseLine[0]);
			}
		}

		return $mailboxes;
	}

	/**
	 * Return the UIDs grouped by thread
	 *
	 * @return array<int|string, array> eg [1 => [1], 2 => [4, 3, 2]]: the UIDs of each thread, with the UID of the first
	 *   message of the thread as key
	 * @throws Exception
	 */
	public function threadSort(): array {
		// A4 UID THREAD REFERENCES UTF-8 ALL
		// * THREAD ((3)(9)(13 14)(15))(2)(1)((4)(5)(7))(6)(8)(10)(11)(12)(16 (17 19)(18))
		// A4 OK Thread completed.

		$this->select();

		$this->connection->sendCommand('UID THREAD REFERENCES UTF-8 ALL');
		$response = $this->connection->getResponse();

		$str = substr($response['data'][0][0] ?? '', 9); //Take off THREAD

		return $this->parseThreadResponse($str);
	}

	/**
	 * Parses:
	 *
	 * (11)(12)(16(17 19)(18))(20)
	 *
	 * Into: [11 => ['11'], 12 => ['12'], 16 => ['19', '18', '17', '16'], 20 => ['20']]
	 *
	 * With $recursive the threads are nested instead: [16 => [17 => [19 => []], 18 => []]]
	 *
	 * @param bool $recursive Nest the replies instead of listing all UIDs of a thread
	 * @param int|string|false $highestLevelUid Every thread group has the highest level UID as group ID. The index of
	 *   every uid to this group is set in {@see $threadUidIndex}
	 */
	private function parseThreadResponse(string $str, bool $recursive = false, int|string|false $highestLevelUid = false): array {

		$str = str_replace([' )', ' ) ', ')', ' (', ' ( ', '( '], [')', ')', ')', '(', '(', '('], $str);

		$tokens = str_split($str);
		$threads = [];
		$level = 0;
		$closeLevels = 0;
		$threadUid = "";
		$subStr = "";

		while (($token = array_shift($tokens)) !== null) {
			switch ($token) {
				case ' ':
					$closeLevels++;
					// no break: a space opens a level like a parenthesis

				case '(':
					$level++;

					if ($level == 1) {
						$threadUid = "";
						while (($token = array_shift($tokens)) !== null && is_numeric($token)) {
							$threadUid .= $token;
						}

						if ($threadUid !== "") {
							$threads[$threadUid] = [];
							$this->threadUidIndex[$threadUid] = $highestLevelUid ?: $threadUid;
						} else {
							//(11)(12)(16(17(19 22 23)(21))(18))(20)((24)(25))
							//this happens with 24 and 25. They are grouped without a parent.
							$level--;
						}

						if ($token !== null) {
							array_unshift($tokens, $token);
						}

						$subStr = "";
					} else {
						$subStr .= $token;
					}
					break;

				case ')':
					$level -= $closeLevels;
					$closeLevels = 0;

					$level--;
					if ($level == -1) {
						//happens with extra ()
						//((1)(9)(10(11)(12))(13)(14))(2)(3)(4)((5)(6(32)(33)))((7)(8))(34)(15 16 17(18 19(21 25 26 27(28)(31))(24))(20))(22)(23)((29)(30))
						//happens on (2) here.
						$level = 0;
					}

					$subStr .= $token;
					if ($level == 0) {
						if (!$recursive) {
							preg_match_all('/\d+/', $subStr, $matches);

							$threads[$threadUid] = array_merge([$threadUid], $matches[0]);
							foreach ($threads[$threadUid] as $uid) {
								$this->threadUidIndex[$uid] = $threadUid;
							}

							rsort($threads[$threadUid]);
						} else {
							$threads[$threadUid] = $this->parseThreadResponse($subStr, true, $highestLevelUid ?: $threadUid);
						}
					}
					break;

				default:
					$subStr .= $token;
					break;
			}
		}
		return $threads;
	}

	/**
	 * Get messages from this mailbox
	 *
	 * @param string $sort 'DATE', 'ARRIVAL', 'SUBJECT', 'FROM'
	 * @param bool $threaded Return one message of each thread, with the UIDs of the thread in {@see Message::$thread}
	 * @param int $limit The maximum number of messages, or 0 for all
	 * @param string $filter IMAP search criteria
	 * @param string[]|string $returnProperties The properties to fetch, see {@see buildFetchProps()}
	 * @return Message[] Indexed by their position in the sorted list of all messages
	 * @throws Exception
	 */
	public function getMessages(string $sort = 'DATE', bool $reverse = true, bool $threaded = false, int $limit = 10, int $offset = 0, string $filter = 'ALL', array|string $returnProperties = []): array {
		$uids = $this->serverSideSort($sort, $reverse, $filter);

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

		$responses = $this->getMessageHeaders($this->parseUidSequence($uidSequence), $returnProperties, $changedSinceModSeq);

		$messages = [];
		foreach ($responses as $response) {
			//when changedSince is given it may reply with: * OK [HIGHESTMODSEQ 1] Highest
			if (isset($response[0]) && !str_starts_with($response[0], '* OK')) {
				$messages[] = $this->createMessageFromImapResponse($response[0]);
			}
		}

		return $messages;
	}

	/**
	 * Create a message from a FETCH response
	 *
	 * eg. * 5803 FETCH (UID 5803 FLAGS (\Seen) INTERNALDATE "29-Oct-2010 19:35:58 +0200" RFC822.SIZE 160930
	 * BODYSTRUCTURE (...) BODY[HEADER.FIELDS (SUBJECT FROM DATE)] "Date: Fri, 29 Oct 2010 16:19:22 +0200
	 * From: info@example.com
	 * Subject: Test"
	 *
	 * @throws Exception
	 */
	private function createMessageFromImapResponse(string $data): Message {

		//headers will be split off here
		$start = (int) strpos($data, 'UID');
		$end = strpos($data, 'BODY['); //match BODY[HEADER.FIELDS or BODYSTRUCTURE because they need different parsing
		if ($end === false) {
			$end = strlen($data);
		}

		$attr = $this->parseFetchResponse(trim(substr($data, $start, $end - $start - 1)));

		if (preg_match('/BODY\[[^\]]+\] "(.*)"/s', $data, $matches)) {
			$attr = array_merge($attr, $this->parseHeaders(trim($matches[1])));
		}

		$message = new Message($this, $attr['uid']);
		unset($attr['uid']);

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

		return $message;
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
				//remove non ascii chars. Incredimail sends invalid chars.
				$value = trim(preg_replace('/[[:^print:]]/', '', $value), '<> ');
				break;

			case 'references':
				$value = self::parseReferences($value);
				break;

			case 'size':
			case 'xPriority':
				$value = (int) $value;
				break;
		}

		$message->$prop = $value;
	}

	/**
	 * Parse the References header into a list of message ID's without angle brackets
	 *
	 * eg. References: <DUB124-W490C3E1C3A57E495104C6FF34A0@phx.gbl>
	 *  <,<714ec0acc17243a33f40b25f663b03f5@intermesh.group-office.com> <>>
	 *  <DUB124-W4084488AD7C09D18C33FE8F3300@phx.gbl>,<A5CC2BCF-A755-4471-AB58-0BEBECF918D7@intermesh.nl>
	 *
	 * @return string[]
	 */
	private static function parseReferences(string $references): array {
		//remove non ascii chars. Incredimail sends invalid chars.
		$references = preg_replace('/[[:^print:]]/', '', $references);

		//remove whitespaces
		$references = preg_replace('/[\s,]+/', ',', $references);

		//explode id's
		$references = trim(str_replace('><', ',', $references), '<> ');
		$references = str_replace(',,', ',', $references);

		return empty($references) ? [] : array_values(array_unique(explode(',', $references)));
	}

	/**
	 * Parse the part of a FETCH response before the headers
	 *
	 * @param string $response eg. UID 1 FLAGS (\Seen) INTERNALDATE "29-Oct-2010 19:35:58 +0200" RFC822.SIZE 160930
	 * @throws Exception
	 */
	private function parseFetchResponse(string $response): array {

		$attr = [];

		$start = (int) strpos($response, 'UID');
		$end = strpos($response, 'BODY'); //match BODY[HEADER.FIELDS or BODYSTRUCTURE because they need different parsing

		if ($end === false) {
			$end = strlen($response);
		} else {
			$end--; //Not sure about this!
		}

		if (str_contains($response, 'BODYSTRUCTURE')) {
			$attr['bodyStructureStr'] = $response;
		}

		$arr = str_getcsv(trim(substr($response, $start, $end - $start)), ' ', '"', "");

		for ($i = 0, $c = count($arr); $i < $c; $i++) {
			$name = StringUtil::lowerCamelCasify($arr[$i]);

			if (!isset($arr[$i + 1])) {
				throw new Exception("Value not found for " . $name);
			}
			$value = $arr[$i + 1];

			if ($name == 'rfc822.size') {
				$name = 'size';
				$value = (int) $value;
			}

			if (is_string($value) && str_starts_with($value, '(')) {
				$values = [];
				do {
					$i++;
					if (!isset($arr[$i])) {
						go()->debug("Abnormal structure encountered: " . $response);
						break;
					}
					$values[] = trim($arr[$i], '()');
				} while (!str_ends_with($arr[$i], ')') && $i < $c);

				// an empty list like FLAGS () has no values
				$attr[$name] = array_values(array_filter($values, fn($v) => $v !== ''));
			} else {
				$attr[$name] = $value;
				$i++;
			}
		}

		if (isset($attr['internaldate'])) {
			$attr['internaldate'] = new DateTime($attr['internaldate']);
			$attr['internaldate']->setTimezone(new DateTimeZone("UTC"));
		}

		return $attr;
	}

	/**
	 * Parse header fields into an array with the lower camel cased names as keys
	 */
	private function parseHeaders(string $headers): array {

		$attr = [];

		$headers = str_replace("\r", "", trim($headers));
		$headers = preg_replace("/\n[\s]/", "", $headers);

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

		$responses = $this->getMessageHeaders((string) $uid, $returnProperties);
		if (empty($responses[0][0])) {
			return false;
		}

		return $this->createMessageFromImapResponse($responses[0][0]);
	}

	/**
	 * Select this mailbox on the IMAP server
	 */
	public function select(): bool {
		if ($this->getSelected()) {
			return true;
		}

		$responses = $this->connection->selectMailbox($this->name);
		if (!$responses['success']) {
			return false;
		}

		foreach ($responses['data'] as $response) {
			$line = $response[0] ?? '';
			if (preg_match('/\* ([0-9]+) EXISTS/', $line, $matches)) {
				$this->messagesCount = (int) $matches[1];
			} elseif (preg_match('/\* ([0-9]+) RECENT/', $line, $matches)) {
				$this->recent = (int) $matches[1];
			} elseif (preg_match('/\* OK \[UIDVALIDITY ([0-9]+)\]/', $line, $matches)) {
				$this->uidValidity = (int) $matches[1];
			} elseif (preg_match('/\* OK \[UIDNEXT ([0-9]+)\]/', $line, $matches)) {
				$this->uidNext = (int) $matches[1];
			} elseif (preg_match('/\* OK \[HIGHESTMODSEQ ([0-9]+)\]/', $line, $matches)) {
				$this->highestModSeq = (int) $matches[1];
			}
		}

		return true;
	}

	/**
	 * Get the UIDs sorted by the server.
	 *
	 * @param string $sort 'DATE', 'ARRIVAL', 'SUBJECT', 'FROM'
	 * @return string[]|false UID list ['1','2'], false when the command failed
	 * @throws Exception
	 */
	private function serverSideSort(string $sort = 'DATE', bool $reverse = true, string $filter = "ALL"): array|false {
		if (!$this->select()) {
			return false;
		}

		$this->connection->sendCommand('UID SORT (' . $sort . ') UTF-8 ' . $filter);
		$response = $this->connection->getResponse();

		if (!$response['success']) {
			return false;
		}

		$uids = self::parseUidList($response['data'][0] ?? [], '* SORT');
		return $reverse ? array_reverse($uids) : $uids;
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

		$this->connection->sendCommand('UID SEARCH ' . $filter);
		$response = $this->connection->getResponse();

		if (!$response['success']) {
			return false;
		}

		return self::parseUidList($response['data'][0] ?? [], '* SEARCH');
	}

	/**
	 * Get the UIDs of a SORT or SEARCH response
	 *
	 * @param string[] $lines
	 * @param string $prefix eg. "* SEARCH"
	 * @return string[]
	 */
	private static function parseUidList(array $lines, string $prefix): array {
		$uids = [];
		foreach ($lines as $line) {
			$str = trim(str_replace($prefix, '', $line));
			if ($str !== '') {
				$uids = array_merge($uids, explode(" ", $str));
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
	 *   Empty for all.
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

		if (!empty($bodyProps)) {
			$props[] = 'BODY.PEEK[HEADER.FIELDS (' . implode(' ', $bodyProps) . ')]';
		}

		return implode(' ', $props);
	}

	/**
	 * @param string[]|string $returnProperties See {@see buildFetchProps()}
	 * @return array The data of the response, see {@see Connection::getResponse()}
	 * @throws Exception
	 */
	private function getMessageHeaders(string $uidSequence, array|string $returnProperties = [], ?int $changedSinceModSeq = null): array {

		$this->select();

		$command = 'UID FETCH ' . $uidSequence . ' (' . $this->buildFetchProps($returnProperties) . ')';

		if (isset($changedSinceModSeq)) {
			$command .= ' (CHANGEDSINCE ' . $changedSinceModSeq . ')';
		}

		$this->connection->sendCommand($command);
		$res = $this->connection->getResponse();

		if (!$res['success']) {
			throw new Exception((string) $this->connection->lastCommandStatus);
		}

		return $res['data'];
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
	 * Get the access control list of this mailbox
	 *
	 * @return array{identifier: string, permissions: string}[]|false False when the command failed
	 * @throws Exception
	 */
	public function getAcl(): array|false {
		$this->connection->sendCommand('GETACL "' . Utils::escape(Utils::utf7Encode($this->name)) . '"');
		$response = $this->connection->getResponse();

		if (!$response['success']) {
			return false;
		}

		$acl = [];
		foreach ($response['data'] as $lines) {
			// eg. * ACL "INBOX" user lrswipkxtecda "other user" lr
			$line = $lines[0] ?? '';
			if (!str_starts_with($line, '* ACL ')) {
				continue;
			}
			$parts = str_getcsv(substr($line, 6), ' ', '"', "\\");
			for ($i = 1, $c = count($parts); $i + 1 < $c; $i += 2) {
				$acl[] = ['identifier' => $parts[$i], 'permissions' => $parts[$i + 1]];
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

		$this->connection->sendCommand('SETACL "' . Utils::escape(Utils::utf7Encode($this->name)) . '" ' . self::quoteAclIdentifier($identifier) . ' ' . $permissions);
		return (bool) $this->connection->getResponse()['success'];
	}

	/**
	 * Remove the permissions of a user or group on this mailbox
	 *
	 * @throws Exception
	 */
	public function deleteAcl(string $identifier): bool {
		$this->connection->sendCommand('DELETEACL "' . Utils::escape(Utils::utf7Encode($this->name)) . '" ' . self::quoteAclIdentifier($identifier));
		return (bool) $this->connection->getResponse()['success'];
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
	 * @throws Exception
	 */
	public function setFlags(array|string|int $uidSequence, array $flags, bool $clear = false): bool {

		$this->select();

		$command = "UID STORE " . $this->parseUidSequence($uidSequence) . " " . ($clear ? '-' : '+') . "FLAGS.SILENT (" . implode(' ', $flags) . ")";

		$this->connection->sendCommand($command);
		return (bool) $this->connection->getResponse()['success'];
	}

	/**
	 * Expunge the mailbox
	 *
	 * Will delete all messages in the mailbox with the \Deleted flag set.
	 *
	 * @throws Exception
	 */
	public function expunge(): bool {
		$this->connection->sendCommand("EXPUNGE");
		return (bool) $this->connection->getResponse()['success'];
	}

	/**
	 * Append a message to this mailbox
	 *
	 * @param string[]|null $flags eg. ["\Seen"], see {@see setFlags()}
	 * @return int|bool The UID of the new message when the server returned it, or whether the append succeeded
	 * @throws Exception
	 */
	public function appendMessage(\go\core\mail\Message $message, ?array $flags = null): int|bool {
		$data = $message->toString();

		if (!$this->appendStart(strlen($data), $flags)) {
			return false;
		}

		$this->appendFeed($data . "\r\n");

		return $this->appendEnd();
	}

	/**
	 * Ends an append operation
	 *
	 * @return int|bool The UID of the new message when the server returned it, or whether the append succeeded
	 * @throws Exception
	 */
	private function appendEnd(): int|bool {
		$result = $this->connection->getResponse();

		//A96 OK [APPENDUID 1291728129 165] Append completed.
		if (preg_match('/\[APPENDUID [0-9]+ ([0-9]+)\]/', (string) $result['status'], $matches)) {
			return (int) $matches[1];
		}
		return (bool) $result['success'];
	}

	/**
	 * Feed data after {@see appendStart()}
	 *
	 * @throws Exception
	 */
	private function appendFeed(string $str): bool {
		return $this->connection->fputs($str);
	}

	/**
	 * Start an append operation. Data can be fed with {@see appendFeed()} after this function is called.
	 *
	 * @param int $size The size of the message in bytes
	 * @param string[]|null $flags eg. ["\Seen"]
	 * @throws Exception
	 */
	private function appendStart(int $size, ?array $flags = null): bool {
		//Select mailbox first so we can predict the UID.
		$this->select();

		$command = 'APPEND "' . Utils::escape(Utils::utf7Encode($this->name)) . '" (' . implode(' ', $flags ?? []) . ') {' . $size . "}";

		$this->connection->sendCommand($command);
		$result = $this->connection->readLine();

		return is_string($result) && str_starts_with($result, '+');
	}

	/**
	 * @param int[]|string[]|string|int $uidSequence
	 */
	private function parseUidSequence(array|string|int $uidSequence): string {
		return is_array($uidSequence) ? implode(',', $uidSequence) : (string) $uidSequence;
	}

	/**
	 * Converts an uid sequence string to an array of single UID's
	 *
	 * eg. 1,2:4,6 becomes [1,2,3,4,6]
	 *
	 * @return int[]
	 */
	private function expandUidSequence(string $uidSequence): array {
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
		$uidSequence = $this->parseUidSequence($uidSequence);

		$this->select();

		$this->connection->sendCommand("UID COPY $uidSequence \"" . Utils::escape(Utils::utf7Encode($targetMailbox)) . "\"");
		$response = $this->connection->getResponse();

		if (!$response['success']) {
			return false;
		}

		//A4 OK [COPYUID 1407933079 92 60] Copy completed.
		if (preg_match('/\[COPYUID [0-9]+ ([0-9,:]+) ([0-9,:]+)\]/', (string) $response['status'], $matches)) {
			return array_combine($this->expandUidSequence($matches[1]), $this->expandUidSequence($matches[2]));
		}

		return true;
	}

	/**
	 * Move messages from this mailbox to another mailbox
	 *
	 * @param int[]|string[]|string|int $uidSequence
	 * @return array|bool See {@see copyMessages()}
	 * @throws Exception
	 */
	public function moveMessages(array|string|int $uidSequence, string $targetMailbox, bool $expunge = true): array|bool {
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
		$this->connection->sendCommand($command . ' "' . Utils::escape(Utils::utf7Encode($this->name)) . '"');
		$response = $this->connection->getResponse();

		if (!$response['success']) {
			throw new Exception((string) $response['status']);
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
	 * Delete this mailbox
	 *
	 * @throws Exception
	 */
	public function delete(): bool {
		$this->unsubscribe();
		return $this->mailboxCommand('DELETE');
	}
}
