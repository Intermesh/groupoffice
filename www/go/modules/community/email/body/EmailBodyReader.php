<?php

namespace go\modules\community\email\body;

use go\core\db\Query;
use go\core\ErrorHandler;
use go\core\imap\BodyParts;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\imap\SinglePart;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

/**
 * Reads the bodies of indexed messages from the IMAP server: the index has no bodies
 *
 * It opens one connection per account and finds a message by the folder and UID in email_map. The parts are read
 * with BODY.PEEK, so reading a message doesn't mark it as seen.
 */
class EmailBodyReader
{
	/**
	 * The properties of Email/get that need the body (RFC 8621)
	 */
	const BODY_PROPERTIES = ['bodyStructure', 'textBody', 'htmlBody', 'attachments', 'bodyValues'];

	/**
	 * The default of bodyProperties in Email/get (RFC 8621)
	 */
	const DEFAULT_BODY_PART_PROPERTIES = ['partId', 'blobId', 'size', 'name', 'type', 'charset', 'disposition', 'cid', 'language', 'location'];

	/**
	 * @var array<string, Connection> By account ID
	 */
	private array $connections = [];

	public function __destruct()
	{
		$this->close();
	}

	public function close(): void
	{
		foreach ($this->connections as $connection) {
			try {
				$connection->disconnect();
			} catch (\Throwable $e) {
				// the connection may be gone already
			}
		}
		$this->connections = [];
	}

	/**
	 * The blob ID of a part: a route to {@see \go\modules\community\email\Module::downloadPart()}
	 *
	 * @param string $section The IMAP section, eg. "2.1"
	 */
	public static function partBlobId(string $emailId, string $section): string
	{
		return 'community-email-part-' . $emailId . '-' . str_replace('.', '_', $section);
	}

	/**
	 * The IMAP section of the part argument of a blob ID, eg. "2.1" for "2_1"
	 *
	 * @return string|null Null when it's no section
	 */
	public static function sectionOf(string $partId): ?string
	{
		$section = str_replace('_', '.', $partId);
		return preg_match('/^[1-9][0-9]*(\.[1-9][0-9]*)*\z/', $section) ? $section : null;
	}

	/**
	 * Find the message of an Email on the IMAP server, with its body structure
	 *
	 * The caller must have checked that the user may read the Email.
	 *
	 * @return Message|null Null when it's not on the server anymore, eg. moved since the last sync
	 */
	public function findMessage(Email $email): ?Message
	{
		// the body and the headers of a message are read one after the other
		if (isset($this->found) && $this->found[0] === $email->id) {
			return $this->found[1];
		}
		$message = $this->locateMessage($email);
		$this->found = [$email->id, $message];
		return $message;
	}

	/**
	 * The message that {@see findMessage()} found last
	 *
	 * @var array{0: mixed, 1: ?Message}|null
	 */
	private ?array $found = null;

	private function locateMessage(Email $email): ?Message
	{
		$locations = (new Query())
			->select('mb.imapName, mb.role, m.uid')
			->from('email_map', 'm')
			->join('email_mailbox', 'mb', 'mb.id = m.mailboxId')
			->where('m.emailId', '=', $email->id)
			->orderBy(['mb.id' => 'ASC'])
			->fetchMode(\PDO::FETCH_ASSOC)
			->all();
		// the inbox first, then the other mailboxes
		usort($locations, fn(array $a, array $b) => ($b['role'] === 'inbox') <=> ($a['role'] === 'inbox'));

		foreach ($locations as $location) {
			$connection = $this->connect((string) $email->emailAccountId);
			$mailbox = ImapMailbox::forName($connection, $location['imapName']);
			if (!$mailbox->select()) {
				continue;
			}
			$messages = $mailbox->getMessagesUnsorted([(int) $location['uid']], ['BODYSTRUCTURE']);
			if (!empty($messages)) {
				return $messages[0];
			}
		}
		return null;
	}

	private function connect(string $accountId): Connection
	{
		if (!isset($this->connections[$accountId])) {
			$account = EmailAccount::findById($accountId);
			if (!$account) {
				throw new \Exception("E-mail account " . $accountId . " not found");
			}
			$this->connections[$accountId] = $account->connectImap();
		}
		return $this->connections[$accountId];
	}

	/**
	 * The header properties of Email/get for a message, read from the IMAP server
	 *
	 * @param array<string, HeaderForm> $forms By property
	 * @return array<string, mixed> The properties, null when the message isn't on the server
	 */
	public function readHeaders(Email $email, array $forms): array
	{
		$values = array_fill_keys(array_keys($forms), null);
		try {
			$message = $this->findMessage($email);
			if ($message) {
				foreach ($forms as $property => $form) {
					$values[$property] = $form->read($message);
				}
			}
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Reading the headers of e-mail " . $email->id . " failed");
		}
		return $values;
	}

	/**
	 * The calendar invitation of a message, see {@see invitation()}
	 *
	 * @return VCalendar|null Null when it has none or isn't on the server anymore
	 * @throws \Sabre\VObject\ParseException When it can't be read
	 */
	public function readInvitation(Email $email): ?VCalendar
	{
		$message = $this->findMessage($email);
		return self::invitation($message ? BodyParts::fromMessage($message) : null);
	}

	/**
	 * The VCALENDAR of the first iCalendar attachment of a message (text/calendar or a .ics file), when it has an event,
	 * like an invitation, a cancellation or a reply (iMIP, RFC 6047)
	 *
	 * @throws \Sabre\VObject\ParseException When it can't be read
	 */
	public static function invitation(?BodyParts $parts): ?VCalendar
	{
		foreach ($parts?->attachments ?? [] as $part) {
			if (strtolower($part->getContentType()) !== 'text/calendar' && !str_ends_with(strtolower($part->getFilename() ?? ''), '.ics')) {
				continue;
			}
			$vcalendar = Reader::read($part->getDataDecoded(), Reader::OPTION_FORGIVING);
			return $vcalendar instanceof VCalendar && isset($vcalendar->VEVENT) ? $vcalendar : null;
		}
		return null;
	}

	/**
	 * The body properties of Email/get for a message
	 *
	 * @param string[] $properties Of {@see BODY_PROPERTIES}
	 * @param array $params The arguments of Email/get: bodyProperties, fetchTextBodyValues, fetchHTMLBodyValues,
	 *   fetchAllBodyValues and maxBodyValueBytes
	 * @return array<string, mixed> The properties, null when the message isn't on the server
	 */
	public function read(Email $email, array $properties, array $params): array
	{
		$values = array_fill_keys($properties, null);

		try {
			$message = $this->findMessage($email);
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Reading the body of e-mail " . $email->id . " failed");
			$message = null;
		}
		$parts = $message ? BodyParts::fromMessage($message) : null;
		if (!$parts) {
			return $values;
		}

		return self::readParts($parts, fn(SinglePart $part) => self::partBlobId((string) $email->id, $part->partNumber), $properties, $params);
	}

	/**
	 * The body properties of the parts of a message, like {@see read()}, also for a message that isn't on the server,
	 * as Email/parse reads it
	 *
	 * @param \Closure(SinglePart): string $blobId The blob ID of a part
	 * @param string[] $properties Of {@see BODY_PROPERTIES}
	 * @param array $params The arguments of Email/get, see {@see read()}
	 * @return array<string, mixed>
	 */
	public static function readParts(BodyParts $parts, \Closure $blobId, array $properties, array $params): array
	{
		$values = array_fill_keys($properties, null);
		$bodyProperties = $params['bodyProperties'] ?? self::DEFAULT_BODY_PART_PROPERTIES;
		$format = function (array $list) use ($blobId, $bodyProperties) {
			return array_map(fn($part) => self::only(BodyParts::toJmap($part, $blobId), $bodyProperties), $list);
		};

		if (in_array('bodyStructure', $properties)) {
			$values['bodyStructure'] = self::onlyTree(BodyParts::toJmap($parts->root, $blobId, true), $bodyProperties);
		}
		if (in_array('textBody', $properties)) {
			$values['textBody'] = $format($parts->textBody);
		}
		if (in_array('htmlBody', $properties)) {
			$values['htmlBody'] = $format($parts->htmlBody);
		}
		if (in_array('attachments', $properties)) {
			$values['attachments'] = $format($parts->attachments);
		}
		if (in_array('bodyValues', $properties)) {
			$values['bodyValues'] = self::bodyValues($parts, $params);
		}

		return $values;
	}

	private static function only(array $jmap, array $properties): array
	{
		return array_intersect_key($jmap, array_flip($properties));
	}

	private static function onlyTree(array $jmap, array $properties): array
	{
		$subParts = $jmap['subParts'] ?? null;
		$jmap = self::only($jmap, $properties);
		// subParts is always there in bodyStructure
		$jmap['subParts'] = isset($subParts) ? array_map(fn($sub) => self::onlyTree($sub, $properties), $subParts) : null;
		return $jmap;
	}

	/**
	 * The text of the text parts that were asked for, by part ID
	 *
	 * @return array<string, array{value: string, isEncodingProblem: bool, isTruncated: bool}>|object
	 */
	private static function bodyValues(BodyParts $parts, array $params): array|object
	{
		$fetch = [];
		if (!empty($params['fetchAllBodyValues'])) {
			$fetch = self::allSingleParts($parts->root);
		} else {
			if (!empty($params['fetchTextBodyValues'])) {
				$fetch = array_merge($fetch, $parts->textBody);
			}
			if (!empty($params['fetchHTMLBodyValues'])) {
				$fetch = array_merge($fetch, $parts->htmlBody);
			}
		}

		$max = (int) ($params['maxBodyValueBytes'] ?? 0);
		$values = [];
		foreach ($fetch as $part) {
			if ($part->type !== 'text' || isset($values[$part->partNumber])) {
				continue;
			}
			$text = $part->getText();
			$isTruncated = $max > 0 && strlen($text) > $max;
			$values[$part->partNumber] = [
				// mb_strcut() doesn't cut a UTF-8 character in two
				'value' => $isTruncated ? mb_strcut($text, 0, $max, 'UTF-8') : $text,
				'isEncodingProblem' => false,
				'isTruncated' => $isTruncated,
			];
		}
		return $values ?: new \stdClass();
	}

	/**
	 * @return SinglePart[]
	 */
	private static function allSingleParts($part): array
	{
		if ($part instanceof SinglePart) {
			return [$part];
		}
		$parts = [];
		foreach ($part->parts ?? [] as $sub) {
			$parts = array_merge($parts, self::allSingleParts($sub));
		}
		return $parts;
	}
}
