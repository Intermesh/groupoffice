<?php

namespace go\core\imap;

use DateTime;
use Exception;
use go\core\data\Model;
use go\core\mail\Address;


/**
 * Message object
 *
 * Represents an IMAP message
 *
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Message extends Model {

	const XPRIORITY_HIGH = 1;
	const XPRIORITY_NORMAL = 3;
	const XPRIORITY_LOW = 5;

	/**
	 * UID on IMAP server
	 */
	public int $uid;

	/**
	 * Flags
	 *
	 * eg. \Seen \Recent $Forwarded
	 *
	 * @var string[]
	 */
	public array $flags = [];

	/**
	 * The date it arrived on the server
	 */
	public ?DateTime $internaldate = null;

	/**
	 * Size in bytes
	 */
	public ?int $size = null;

	/**
	 * The ID of the message that stays the same when it is moved, or null when the server has none
	 *
	 * The EMAILID of OBJECTID (RFC 8474), on Gmail its X-GM-MSGID.
	 */
	public ?string $emailId = null;

	/**
	 * The ID of the thread of the message, or null when the server has none
	 *
	 * The THREADID of OBJECTID (RFC 8474), on Gmail its X-GM-THRID.
	 */
	public ?string $threadId = null;

	/**
	 * The mod sequence of the last change, when CONDSTORE is turned on, see {@see Connection::enable()}
	 */
	public ?int $modSeq = null;

	/**
	 * The time from the Date header field.
	 */
	public ?DateTime $date = null;

	/**
	 * The from address
	 */
	public ?Address $from = null;

	/**
	 * The Subject
	 */
	public ?string $subject = null;

	/**
	 * The to recipients
	 *
	 * @var Address[]
	 */
	public array $to = [];

	/**
	 * The cc recipients
	 *
	 * @var Address[]
	 */
	public array $cc = [];

	/**
	 * The bcc recipients
	 *
	 * @var Address[]
	 */
	public array $bcc = [];

	/**
	 * The address for replies
	 */
	public ?Address $replyTo = null;

	/**
	 * Content type header
	 *
	 * eg. text/plain; charset=utf-8
	 */
	public ?string $contentType = null;

	/**
	 * Message-ID header
	 *
	 * eg. "8f803852b52b786691c667ed2976e62e@intermesh.group-office.com"
	 *
	 * Note: The angle bracket pair (<>) is stripped off
	 */
	public ?string $messageId = null;

	/**
	 * List of message ID's
	 *
	 * eg.
	 * ``````````````````````````````````````````````````````````````
	 * [
	 *	"8f803852b52b786691c667ed2976e62e@intermesh.group-office.com",
	 *	"8f803852b52b786691c667ed2976e62e@intermesh.group-office.com"
	 * ]
	 * ```````````````````````````````````````````````````````````````````````````
	 *
	 * Note: The angle bracket pair (<>) is stripped off
	 *
	 * @var string[]
	 */
	public array $references = [];

	/**
	 * In-Reply-To header
	 *
	 * eg. "8f803852b52b786691c667ed2976e62e@intermesh.group-office.com"
	 *
	 * Note: The angle bracket pair (<>) is stripped off
	 */
	public ?string $inReplyTo = null;

	/**
	 * X-Forwarded-Message-Id header: the message that this one forwards, without <>. Only fetched when it's asked for.
	 */
	public ?string $xForwardedMessageId = null;

	/**
	 * X Priority header, see the XPRIORITY constants
	 */
	public int $xPriority = self::XPRIORITY_NORMAL;

	/**
	 * Array of thread UIDs
	 */
	public ?array $thread = null;

	/**
	 * Send a notification to this address
	 */
	public ?Address $dispositionNotificationTo = null;

	private Structure|false|null $structure = null;
	private string|false|null $body = null;

	/**
	 * The BODYSTRUCTURE as tokens, see {@see Structure}
	 */
	private ?array $bodyStructure = null;

	public function __construct(public Mailbox $mailbox, int|string $uid) {
		$this->uid = (int) $uid;
	}

	/**
	 * Find a message by uid
	 */
	public static function findByUid(Connection $connection, string $mailboxName, int $uid): Message|false {
		$mailbox = Mailbox::findByName($connection, $mailboxName);
		return $mailbox ? $mailbox->getMessage($uid) : false;
	}

	/**
	 * Set the BODYSTRUCTURE of a FETCH response, so it doesn't have to be fetched again
	 */
	public function setBodyStructure(array $bodyStructure): void {
		$this->bodyStructure = $bodyStructure;
	}

	/**
	 * @return array|false The BODYSTRUCTURE as tokens, or false when the server didn't return it
	 * @throws Exception
	 */
	private function getBodyStructure(): array|false {

		// may also have been set by Mailbox when it fetched the message
		if (!isset($this->bodyStructure)) {
			$this->mailbox->select();

			$result = $this->mailbox->getConnection()->execute("UID FETCH " . $this->uid . " BODYSTRUCTURE");
			foreach ($result->find('FETCH') as $response) {
				$items = $response->getFetchItems();
				if (isset($items['BODYSTRUCTURE']) && is_array($items['BODYSTRUCTURE']) && (int) ($items['UID'] ?? $this->uid) === $this->uid) {
					$this->bodyStructure = $items['BODYSTRUCTURE'];
				}
			}

			if (!isset($this->bodyStructure)) {
				return false;
			}
		}

		return $this->bodyStructure;
	}

	/**
	 * Get the message structure object
	 *
	 * @return Structure|false False when the server returned no structure
	 */
	public function getStructure(): Structure|false {
		if (!isset($this->structure)) {
			$struct = $this->getBodyStructure();
			$this->structure = $struct ? new Structure($this, $struct) : false;
		}

		return $this->structure;
	}

	/**
	 * Get the full MIME source
	 *
	 * @param resource|null $filePointer Stream to write the source to
	 * @return string The source, or an empty string when it was written to the file pointer
	 * @throws Exception
	 */
	public function getSource($filePointer = null): string {
		if (isset($filePointer) && !is_resource($filePointer)) {
			throw new Exception("Invalid file pointer given");
		}

		// BODY[] and not BODY[HEADER] + BODY[TEXT]: Gmail unfolds the header lines of BODY[HEADER], which changes the
		// source and breaks signatures like DKIM
		if (!isset($filePointer)) {
			return (string) $this->fetchPartData("");
		}

		$this->fetchPartData("", true, new Streamer($filePointer));
		return "";
	}

	/**
	 * Get the body
	 *
	 * As HTML it also appends all inline attachments that are not found in the body by content-id.
	 *
	 * @see https://msdn.microsoft.com/en-us/library/gg672007%28v=exchg.80%29.aspx
	 * @param Part[] $parts
	 */
	private function findBody(array $parts, bool $asHtml = true): string {

		$part = array_shift($parts);

		if (!$part) {
			return "";
		}

		switch ($part->getContentType()) {

			case 'text/html':
			case 'text/plain':
				if (!$part instanceof SinglePart) {
					throw new Exception("MultiPart with text??? " . var_export($part, true));
				}

				if (!$asHtml) {
					return (string) $part->toText();
				}

				$body = (string) $part->toHtml();

				//append all inline attachments that do not occur in the body
				foreach ($parts as $inline) {
					if ($inline instanceof SinglePart && $inline->disposition != 'attachment' && (empty($inline->id) || !str_contains($body, $inline->id))) {
						$body .= (string) $inline->toHtml();
					}
				}
				return $body;

			case 'multipart/alternative':
				if (!$part instanceof MultiPart) {
					return "";
				}
				//filter out alternative body we don't want
				$discard = $asHtml ? 'text/plain' : 'text/html';
				$filteredParts = [];
				$found = false;
				foreach ($part->parts as $alternative) {
					if ($found || $alternative->getContentType() != $discard) {
						$filteredParts[] = $alternative;
					} else {
						$found = true;
					}
				}

				return $this->findBody($filteredParts, $asHtml);

			default:
				// multipart/related, multipart/mixed
				if ($part instanceof MultiPart && !empty($part->parts)) {
					return $this->findBody($part->parts, $asHtml);
				}
				return "";
		}
	}

	/**
	 * Get the body
	 *
	 * @param bool $asHtml Get the HTML body, or the text body
	 * @return string|false False when the message has no parts
	 */
	public function getBody(bool $asHtml = true): string|false {

		if (!isset($this->body)) {
			$structure = $this->getStructure();
			if (!$structure || empty($structure->getParts())) {
				go()->debug("No body parts found in message!");
				return false;
			}

			$this->body = $this->findBody($structure->getParts(), $asHtml);
		}

		return $this->body;
	}

	/**
	 * Get attachment parts
	 *
	 * @return Part[]
	 */
	public function getAttachments(): array {
		$structure = $this->getStructure();
		if (!$structure) {
			return [];
		}
		return $structure->findPartsBy(fn(Part $part) => !empty($part->getFilename()));
	}

	/**
	 * True if message is answered
	 */
	public function getAnswered(): bool {
		return in_array('\\Answered', $this->flags);
	}

	/**
	 * Set this message as answered
	 */
	public function setAnswered(bool $value): void {
		$this->mailbox->setFlags($this->uid, ['\\Answered'], !$value);
	}

	/**
	 * True if message is forwarded
	 */
	public function getForwarded(): bool {
		return in_array('$Forwarded', $this->flags);
	}

	/**
	 * Set forwarded flag
	 */
	public function setForwarded(bool $value): void {
		$this->mailbox->setFlags($this->uid, ['$Forwarded'], !$value);
	}

	/**
	 * True if message is viewed
	 */
	public function getSeen(): bool {
		return in_array('\\Seen', $this->flags);
	}

	/**
	 * Set the seen flag
	 */
	public function setSeen(bool $value): void {
		$this->mailbox->setFlags($this->uid, ['\\Seen'], !$value);
	}

	/**
	 * True if message is flagged
	 */
	public function getFlagged(): bool {
		return in_array('\\Flagged', $this->flags);
	}

	/**
	 * Set the "\Flagged" flag
	 */
	public function setFlagged(bool $value): void {
		$this->mailbox->setFlags($this->uid, ['\\Flagged'], !$value);
	}

	/**
	 * True if message is marked deleted
	 */
	public function getDeleted(): bool {
		return in_array('\\Deleted', $this->flags);
	}


	/**
	 * The header fields read by {@see getHeaders()}, by section
	 *
	 * @var array<string, array{name: string, value: string}[]>
	 */
	private array $headers = [];

	/**
	 * Get all header fields, in their order and with the fields that occur more than once
	 *
	 * The values are raw, as in the message: not decoded and with the line breaks of folded lines, like the "Raw" form
	 * of JMAP (RFC 8621). Decode them with {@see \go\core\mail\Util::mimeHeaderDecode()} or parse addresses with
	 * {@see \go\core\mail\AddressList}.
	 *
	 * @param string $section "HEADER" for the message, "1.2.MIME" for the headers of a part, "2.HEADER" for those of
	 *   an attached message
	 * @return array{name: string, value: string}[] eg. [['name' => 'Received', 'value' => ' from mx.example.com'], ...]
	 * @throws \InvalidArgumentException When the section isn't a header section
	 * @throws Exception
	 */
	public function getHeaders(string $section = 'HEADER'): array {
		$section = strtoupper($section);
		if (!preg_match('/^(\d+(\.\d+)*\.MIME|(\d+(\.\d+)*\.)?HEADER)$/', $section)) {
			throw new \InvalidArgumentException("Invalid header section: " . json_encode($section));
		}
		if (!isset($this->headers[$section])) {
			$this->headers[$section] = self::parseHeaderFields((string) $this->fetchPartData($section));
		}
		return $this->headers[$section];
	}

	/**
	 * The raw values of a header field, see {@see getHeaders()}
	 *
	 * @param string $name eg. "List-Unsubscribe", not case sensitive
	 * @return string[] Empty when the message doesn't have it
	 * @throws Exception
	 */
	public function getHeaderValues(string $name, string $section = 'HEADER'): array {
		$values = [];
		foreach ($this->getHeaders($section) as $field) {
			if (strcasecmp($field['name'], $name) === 0) {
				$values[] = $field['value'];
			}
		}
		return $values;
	}

	/**
	 * Split a header block into its fields
	 *
	 * @param string $block eg. "Subject: Hello\r\n world\r\nFrom: alice@example.com\r\n\r\n"
	 * @return array{name: string, value: string}[]
	 */
	public static function parseHeaderFields(string $block): array {
		$fields = [];
		foreach (preg_split('/\r?\n/', $block) as $line) {
			if ($line === '') {
				// the end of the header
				break;
			}
			if (($line[0] === ' ' || $line[0] === "\t") && $fields) {
				// a folded line continues the field before it
				$fields[count($fields) - 1]['value'] .= "\r\n" . $line;
				continue;
			}
			$colon = strpos($line, ':');
			if ($colon === false || $colon === 0) {
				// not a header field
				continue;
			}
			$fields[] = ['name' => rtrim(substr($line, 0, $colon)), 'value' => substr($line, $colon + 1)];
		}
		return $fields;
	}

	/**
	 * Get the data of a body part
	 *
	 * @param string $partNumber eg. "1.2", "HEADER" or "TEXT"
	 * @param bool $peek Don't mark message as read
	 * @return string|bool|null The data, true if a streamer is given, or null when the server returned no data
	 * @throws Exception
	 */
	public function fetchPartData(string $partNumber, bool $peek = true, ?Streamer $streamer = null): string|bool|null {

		$command = "UID FETCH " . $this->uid . " BODY" . ($peek ? '.PEEK' : '') . "[" . $partNumber . "]";

		$result = $this->mailbox->getConnection()->execute($command, $streamer);

		if (!$result->isOk()) {
			throw new Exception("Could not fetch data: " . $result->getStatusText());
		}

		if (isset($streamer)) {
			return true;
		}

		// eg. * 1 FETCH (UID 1 BODY[1.2] {312}
		foreach ($result->find('FETCH') as $response) {
			foreach ($response->getFetchItems() as $name => $value) {
				if (str_starts_with($name, 'BODY[')) {
					return is_string($value) ? $value : null;
				}
			}
		}
		return null;
	}
}
