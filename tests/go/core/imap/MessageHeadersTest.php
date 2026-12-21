<?php

namespace go\core\imap;

use GO\Base\Mail\EmailRecipients;
use GO\Base\Mail\Imap;
use go\core\mail\Address;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * {@see Mailbox} and {@see Message} read the headers of the message list like {@see Imap::get_message_headers()}
 *
 * Both clients read the same FETCH response: the responses of the recorded sessions, and cases written by hand.
 * They don't fetch the same, but they read the same.
 *
 * Differences in the way they return a value are removed before the comparison, see {@see legacy()} and
 * {@see core()}:
 * - addresses: the old client returns the decoded header, {@see EmailRecipients} parses it like the email module
 * - dates: the old client returns strings and timestamps, {@see Message} DateTime objects
 * - Message-ID, In-Reply-To and References are lists of ID's without the angle brackets, like the email module reads
 *   them
 * - the content type is compared as type/subtype
 *
 * Not compared, because {@see Message} doesn't have them: "charset", "content_type_attributes", "has_attachments"
 * (a guess from the content type, {@see Message::getStructure()} knows better), "auto_submitted",
 * "content_transfer_encoding" and the extra headers that a caller asks for. The labels of Gmail (X-GM-LABELS) aren't
 * compared either: {@see Message} doesn't read them. The other flags are the labels of the old client.
 */
class MessageHeadersTest extends TestCase
{
	const INTERNALDATE = '02-Jan-2026 10:00:00 +0000';

	/**
	 * The header responses of the recorded sessions, and cases written by hand
	 *
	 * @return array<string, array{string, int[], bool}> The response, the UIDs and whether it is from Gmail
	 */
	public static function responses(): array
	{
		$responses = [];
		foreach (['dovecot', 'gmail'] as $name) {
			$command = null;
			$data = '';
			foreach (file(__DIR__ . '/../../base/mail/imap/recordings/' . $name . '/transcript.jsonl') as $i => $line) {
				$entry = json_decode($line, true);
				$text = $entry['t'] ?? base64_decode($entry['b64']);
				if ($entry['d'] === 'C') {
					// the headers of the message list, not the single fields of a client side sort
					$command = preg_match('/^A\d+ UID FETCH ([\d,]+) \(.*INTERNALDATE.*HEADER\.FIELDS/', $text, $matches) ? $matches[1] : null;
					$data = '';
					continue;
				}
				if (!isset($command)) {
					continue;
				}
				$data .= $text;
				if (preg_match('/^A\d+ (OK|NO|BAD)[^\r\n]*\r\n\z/m', $data)) {
					$response = preg_replace('/^A\d+ (OK|NO|BAD)/m', 'A1 $1', $data);
					$responses[$name . ' ' . $i] = [$response, array_map('intval', explode(',', $command)), $name === 'gmail'];
					$command = null;
				}
			}
		}

		foreach (self::cases() as $name => [$headers, $flags]) {
			$responses[$name] = [self::fetch($headers, $flags), [1], str_contains($flags, 'X-GM-LABELS')];
		}
		return $responses;
	}

	/**
	 * Header fields that the old client learned to read
	 *
	 * @return array<string, array{string, string}> The header fields and the items before them
	 */
	private static function cases(): array
	{
		$date = "Date: Fri, 02 Jan 2026 11:00:00 +0100\r\n";
		$from = "From: Alice <alice@example.com>\r\n";
		return [
			'folded subject' => ["Subject: A long\r\n subject\r\n" . $from . $date, 'FLAGS (\Seen)'],
			'folded with a tab' => ["Subject: A long\r\n\tsubject\r\n" . $from . $date, 'FLAGS ()'],
			'encoded subject' => ["Subject: =?UTF-8?B?R3LDvMOfZQ==?= =?UTF-8?Q?_aus_K=C3=B6ln?=\r\n" . $from . $date, 'FLAGS ()'],
			'latin1 subject' => ["Subject: =?ISO-8859-1?Q?Caf=E9?=\r\n" . $from . $date, 'FLAGS ()'],
			'colon in the subject' => ["Subject: Re: Agenda: 10:00\r\n" . $from . $date, 'FLAGS ()'],
			'encoded name with a comma' => ["Subject: x\r\nFrom: =?UTF-8?Q?Doe=2C_J=C3=B6hn?= <john@example.com>\r\n" . $date, 'FLAGS ()'],
			'quoted name with a comma' => ["Subject: x\r\nFrom: \"Doe, John\" <john@example.com>\r\n" . $date, 'FLAGS ()'],
			'address without name' => ["Subject: x\r\nFrom: alice@example.com\r\n" . $date, 'FLAGS ()'],
			'several recipients' => ["Subject: x\r\n" . $from . "To: Bob <bob@example.com>, carol@example.com,\r\n \"Dave, D.\" <dave@example.com>\r\nCc: =?UTF-8?Q?Ev=C3=A9?= <eve@example.com>\r\nBcc: frank@example.com\r\n" . $date, 'FLAGS ()'],
			'reply to' => ["Subject: x\r\n" . $from . "Reply-To: List <list@example.com>\r\nDisposition-Notification-To: Alice <alice@example.com>\r\n" . $date, 'FLAGS ()'],
			'date with a comment' => ["Subject: x\r\n" . $from . "Date: Fri, 02 Jan 2026 11:00:00 +0100 (CET)\r\n", 'FLAGS ()'],
			'date without a time zone' => ["Subject: x\r\n" . $from . "Date: Fri, 02 Jan 2026 11:00:00\r\n", 'FLAGS ()'],
			'date that is not a date' => ["Subject: x\r\n" . $from . "Date: someday\r\n", 'FLAGS ()'],
			'no date' => ["Subject: x\r\n" . $from, 'FLAGS ()'],
			'no headers' => ["", 'FLAGS ()'],
			'message id with other bytes' => ["Subject: x\r\n" . $from . $date . "Message-ID: <abc\x01\xe9@example.com>\r\nIn-Reply-To: <parent@example.com>\r\n", 'FLAGS ()'],
			'references' => ["Subject: x\r\n" . $from . $date . "References: <a@example.com>\r\n <,<b@example.com> <>> <c@example.com>,<d@example.com>\r\n", 'FLAGS ()'],
			'priority' => ["Subject: x\r\n" . $from . $date . "X-Priority: 1 (Highest)\r\n", 'FLAGS ()'],
			'content type' => ["Subject: x\r\n" . $from . $date . "Content-Type: Multipart/Mixed;\r\n boundary=\"b\"\r\n", 'FLAGS ()'],
			'all flags' => ["Subject: x\r\n" . $from . $date, 'FLAGS (\Seen \Answered \Flagged \Deleted $Forwarded $label1 Junk)'],
			// the old client made a flag "$labels" a label, not the list of labels
			'flag named labels' => ["Subject: x\r\n" . $from . $date, 'FLAGS (\Seen $labels)'],
		];
	}

	/**
	 * A FETCH response with the header fields as a literal
	 */
	private static function fetch(string $headers, string $items): string
	{
		$headers .= "\r\n";
		return '* 1 FETCH (UID 1 ' . $items . ' INTERNALDATE "' . self::INTERNALDATE . '" RFC822.SIZE 1234 ' .
			'BODY[HEADER.FIELDS (SUBJECT FROM DATE CONTENT-TYPE X-PRIORITY TO CC BCC REPLY-TO DISPOSITION-NOTIFICATION-TO MESSAGE-ID REFERENCES IN-REPLY-TO)] {' .
			strlen($headers) . "}\r\n" . $headers . ")\r\nA1 OK Fetch completed\r\n";
	}

	/**
	 * @param int[] $uids
	 */
	#[DataProvider('responses')]
	public function testSameAsOldClient(string $response, array $uids, bool $gmail): void
	{
		$this->assertSame(self::legacy($response, $uids, $gmail), self::core($response, $uids));
	}

	/**
	 * Connected sockets, of which the first has received the response already. What the client sends to the second
	 * isn't read.
	 *
	 * @return resource[]
	 */
	private static function sockets(string $response): array
	{
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		fwrite($pair[1], $response);
		return $pair;
	}

	/**
	 * The headers like the old client returns them, comparable
	 *
	 * @param int[] $uids
	 */
	private static function legacy(string $response, array $uids, bool $gmail): array
	{
		$sockets = self::sockets($response);
		$imap = new Imap();
		$imap->handle = $sockets[0];
		// the old client recognises Gmail by its host name
		$imap->server = $gmail ? 'imap.gmail.com' : '127.0.0.1';
		try {
			$headers = $imap->get_message_headers($uids, true);
		} finally {
			// prevent LOGOUT on destruct
			$imap->handle = null;
			array_map('fclose', $sockets);
		}

		$result = [];
		foreach ($headers as $uid => $message) {
			$result[(int) $uid] = [
				'subject' => $message['subject'],
				'from' => self::legacyAddresses($message['from']),
				'to' => self::legacyAddresses($message['to']),
				'cc' => self::legacyAddresses($message['cc']),
				'bcc' => self::legacyAddresses($message['bcc']),
				'reply_to' => self::legacyAddresses($message['reply_to']),
				'disposition_notification_to' => self::legacyAddresses($message['disposition_notification_to']),
				'date' => (int) $message['udate'],
				'internal_date' => (int) $message['internal_udate'],
				'size' => (int) $message['size'],
				'seen' => (bool) $message['seen'],
				'answered' => (bool) $message['answered'],
				'flagged' => (bool) $message['flagged'],
				'deleted' => (bool) $message['deleted'],
				'forwarded' => (bool) $message['forwarded'],
				'labels' => self::sorted($message['labels']),
				'x_priority' => (int) $message['x_priority'],
				'content_type' => $message['content_type'],
				'message_id' => self::messageIds($message['message_id'])[0] ?? '',
				'in_reply_to' => self::messageIds($message['in_reply_to'])[0] ?? '',
				'references' => self::messageIds($message['references']),
			];
		}
		ksort($result);
		return $result;
	}

	/**
	 * The message ID's of a header, like the email module reads them in {@see \GO\Email\Model\Message::parseMessageIds()}
	 *
	 * @return string[]
	 */
	private static function messageIds(string $header): array
	{
		$ids = preg_split('/[\s,]+/', preg_replace('/[[:^print:]]/', '', $header));
		return array_values(array_filter(array_unique(array_map(fn($id) => trim($id, " <>"), $ids))));
	}

	/**
	 * @return array{string, string}[] The e-mail address and name, like the email module reads a header
	 */
	private static function legacyAddresses(string $header): array
	{
		$addresses = [];
		foreach ((new EmailRecipients($header))->getAddresses() as $email => $name) {
			$addresses[] = [(string) $email, (string) $name];
		}
		return $addresses;
	}

	/**
	 * The headers like {@see Message} has them, comparable
	 *
	 * @param int[] $uids
	 */
	private static function core(string $response, array $uids): array
	{
		$connection = new Connection();
		$sockets = self::sockets($response);
		(fn() => $this->attach(Socket::fromStream($sockets[0], 'test')))->call($connection);
		$connection->setSelectedMailbox('INBOX');
		// the socket has only the response to the FETCH, so no CAPABILITY command
		$connection->setCapabilityCheck(fn(string $capability) => false);
		try {
			$messages = Mailbox::forName($connection, 'INBOX')->getMessagesUnsorted($uids);
		} finally {
			array_map('fclose', $sockets);
		}

		$result = [];
		foreach ($messages as $message) {
			$result[$message->uid] = [
				'subject' => (string) $message->subject,
				'from' => self::coreAddresses(array_filter([$message->from])),
				'to' => self::coreAddresses($message->to),
				'cc' => self::coreAddresses($message->cc),
				'bcc' => self::coreAddresses($message->bcc),
				'reply_to' => self::coreAddresses(array_filter([$message->replyTo])),
				'disposition_notification_to' => self::coreAddresses(array_filter([$message->dispositionNotificationTo ?? null])),
				'date' => $message->date?->getTimestamp() ?? 0,
				'internal_date' => $message->internaldate?->getTimestamp() ?? 0,
				'size' => (int) $message->size,
				'seen' => $message->getSeen(),
				'answered' => $message->getAnswered(),
				'flagged' => $message->getFlagged(),
				'deleted' => $message->getDeleted(),
				'forwarded' => $message->getForwarded(),
				'labels' => self::sorted(self::labels($message)),
				'x_priority' => $message->xPriority,
				'content_type' => strtolower(trim(explode(';', (string) $message->contentType)[0])),
				'message_id' => (string) $message->messageId,
				'in_reply_to' => (string) $message->inReplyTo,
				'references' => $message->references,
			];
		}
		ksort($result);
		return $result;
	}

	/**
	 * The flags that aren't a property of the message, lower case, like the old client returns them as labels
	 *
	 * @return string[]
	 */
	private static function labels(Message $message): array
	{
		$properties = ['\\seen', '\\answered', '\\flagged', '\\deleted', '$forwarded'];
		return array_values(array_diff(array_map('strtolower', $message->flags), $properties));
	}

	/**
	 * @param Address[] $addresses
	 * @return array{string, string}[]
	 */
	private static function coreAddresses(array $addresses): array
	{
		return array_map(fn(Address $address) => [$address->getEmail(), (string) $address->getName()], array_values($addresses));
	}

	private static function sorted(array $values): array
	{
		sort($values);
		return $values;
	}
}
