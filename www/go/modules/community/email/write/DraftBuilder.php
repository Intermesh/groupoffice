<?php

namespace go\modules\community\email\write;

use go\core\fs\Blob;
use go\core\mail\Address;
use go\core\mail\Attachment;
use go\core\mail\Mailer;
use go\core\mail\Message;
use go\core\util\DateTime;
use go\core\util\StringUtil;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * Builds the MIME source of a message from the properties of Email/set create (RFC 8621), like a draft
 *
 * It takes what a composer needs: addresses, subject, sentAt, Message-IDs of the thread, a text and/or HTML body from
 * bodyValues, and attachments by blob ID. Other properties, like bodyStructure and raw headers, are refused. The
 * message properties mailboxIds, keywords and receivedAt are the caller's.
 *
 * An attachment can be a blob of another e-mail ("community-email-part-1-2"), which checks the permission on its
 * account, so a message can be forwarded with its attachments.
 */
final class DraftBuilder
{
	/**
	 * The properties of the message itself. The caller handles mailboxIds, keywords and receivedAt.
	 */
	const PROPERTIES = ['from', 'sender', 'to', 'cc', 'bcc', 'replyTo', 'subject', 'sentAt', 'messageId', 'inReplyTo',
		'references', 'textBody', 'htmlBody', 'attachments', 'bodyValues', self::FORWARDED_MESSAGE_ID, 'autoLinks',
		self::PRIORITY, self::READ_NOTIFICATION];

	/**
	 * The priority, "1" for high, "3" for normal or "5" for low, in the header X-Priority. Exactly this form of the
	 * property is taken.
	 */
	const PRIORITY = 'header:X-Priority:asText';

	/**
	 * The address that a read notification goes to (RFC 8098). Only the from address of the message: a recipient's
	 * client sends the notification to it.
	 */
	const READ_NOTIFICATION = 'header:Disposition-Notification-To:asAddresses';

	/**
	 * The message that a forward forwards, as Thunderbird writes it, so that a draft of a forward still knows it.
	 * Exactly this form of the property is taken.
	 */
	const FORWARDED_MESSAGE_ID = 'header:X-Forwarded-Message-Id:asMessageIds';

	/**
	 * The most items that one message links to
	 */
	const MAX_AUTO_LINKS = 50;

	/**
	 * The MIME source of the message, stored as a blob
	 *
	 * "autoLinks" is a GroupOffice extension: the items that the message is linked to when it's sent, like
	 * [{"entity": "Contact", "entityId": "1"}]. They are kept as tags in the body, see {@see AutoLinkTags}, only for
	 * items the user may read. Without it, tags in the body stay as they are.
	 *
	 * @param array<string, mixed> $email The properties of {@see PROPERTIES}
	 * @param int|null $accountId The e-mail account of the message, needed for autoLinks
	 * @throws InvalidPatch When a property is invalid
	 * @throws \Exception
	 */
	public static function build(array $email, ?int $accountId = null): Blob
	{
		$invalid = array_values(array_diff(array_keys($email), self::PROPERTIES));
		if ($invalid) {
			throw new InvalidPatch("These properties can't be set", $invalid);
		}

		$message = (new Mailer())->compose();

		$from = self::addresses($email, 'from');
		if (count($from) !== 1) {
			throw new InvalidPatch("A message needs one from address", ['from']);
		}
		$message->setFrom($from[0]->getEmail(), $from[0]->getName());
		$sender = self::addresses($email, 'sender');
		if (count($sender) > 1) {
			throw new InvalidPatch("A message has at most one sender", ['sender']);
		}
		if ($sender) {
			$message->setSender($sender[0]->getEmail(), $sender[0]->getName());
		}
		$message->setTo(...self::addresses($email, 'to'));
		$message->setCc(...self::addresses($email, 'cc'));
		$message->setBcc(...self::addresses($email, 'bcc'));
		$message->setReplyTo(...self::addresses($email, 'replyTo'));

		if (isset($email['subject'])) {
			if (!is_string($email['subject'])) {
				throw new InvalidPatch("subject must be a string", ['subject']);
			}
			// PHPMailer leaves line breaks out of headers
			$message->setSubject($email['subject']);
		}

		if (isset($email['sentAt'])) {
			$message->setDate(self::date($email['sentAt'], 'sentAt'));
		}

		$messageIds = self::messageIds($email, 'messageId');
		if (count($messageIds) > 1) {
			throw new InvalidPatch("A message has one Message-ID", ['messageId']);
		}
		if ($messageIds) {
			$message->setId($messageIds[0]);
		}
		$inReplyTo = self::messageIds($email, 'inReplyTo');
		if (count($inReplyTo) > 1) {
			throw new InvalidPatch("Only one inReplyTo is supported", ['inReplyTo']);
		}
		if ($inReplyTo) {
			$message->setInReplyTo($inReplyTo[0]);
		}
		$references = self::messageIds($email, 'references');
		if ($references) {
			$message->setReferences(...$references);
		}
		$forwarded = self::messageIds($email, self::FORWARDED_MESSAGE_ID);
		if (count($forwarded) > 1) {
			throw new InvalidPatch("A message forwards one message", [self::FORWARDED_MESSAGE_ID]);
		}
		if ($forwarded) {
			$message->setHeader('X-Forwarded-Message-Id', '<' . $forwarded[0] . '>');
		}

		if (isset($email[self::PRIORITY])) {
			if (!in_array($email[self::PRIORITY], ['1', '3', '5'], true)) {
				throw new InvalidPatch("The priority is \"1\", \"3\" or \"5\"", [self::PRIORITY]);
			}
			// normal is the default, without the header
			if ($email[self::PRIORITY] !== '3') {
				$message->setPriority((int) $email[self::PRIORITY]);
			}
		}

		$notify = self::addresses($email, self::READ_NOTIFICATION);
		if ($notify) {
			if (count($notify) !== 1 || strcasecmp($notify[0]->getEmail(), $from[0]->getEmail()) !== 0) {
				throw new InvalidPatch("A read notification goes to the from address", [self::READ_NOTIFICATION]);
			}
			$message->setReadReceiptTo($notify[0]);
		}

		self::setBody($message, $email, self::autoLinks($email, $accountId), $accountId ?? 0);

		foreach (self::list($email, 'attachments') as $attachment) {
			$message->attach(self::attachment($attachment));
		}

		$blob = Blob::fromString($message->toString());
		$blob->name = 'message.eml';
		$blob->type = 'message/rfc822';
		if (!$blob->save()) {
			throw new \Exception("Couldn't store the message: " . $blob->getValidationErrorsAsString());
		}
		return $blob;
	}

	/**
	 * The body from textBody and htmlBody, with the values in bodyValues
	 *
	 * Both give a multipart/alternative message. Each has at most one part: a composer doesn't make more. A message
	 * with only HTML gets a text part made from it, for spam filters and for readers that show only text.
	 *
	 * @param array<string, mixed> $email
	 * @param array|null $links The links of {@see autoLinks()}, or null to leave the tags as they are
	 * @throws InvalidPatch
	 */
	private static function setBody(Message $message, array $email, ?array $links, int $accountId): void
	{
		$values = $email['bodyValues'] ?? [];
		if (!is_array($values) && !is_object($values)) {
			throw new InvalidPatch("bodyValues must be an object", ['bodyValues']);
		}
		$values = (array) $values;

		$text = self::bodyPart($email, 'textBody', 'text/plain', $values);
		$html = self::bodyPart($email, 'htmlBody', 'text/html', $values);

		if (isset($links)) {
			$tags = array_map(fn($l) => ['toEntity' => $l['entity'], 'toId' => $l['entityId']], $links);
			if (isset($html)) {
				$html = AutoLinkTags::apply($html, true, $accountId, $tags);
				$text ??= StringUtil::htmlToText($html);
			}
			$text = AutoLinkTags::apply($text ?? '', false, $accountId, $tags);
		}

		if (isset($html)) {
			$message->setBody($html, 'text/html');
			$message->setAlternateBody($text ?? StringUtil::htmlToText($html));
		} else {
			$message->setBody($text ?? '', 'text/plain');
		}
	}

	/**
	 * The links of "autoLinks" to items the user may read, or null without the property
	 *
	 * @param array<string, mixed> $email
	 * @throws InvalidPatch
	 */
	private static function autoLinks(array $email, ?int $accountId): ?array
	{
		if (!array_key_exists('autoLinks', $email)) {
			return null;
		}
		if (!isset($accountId)) {
			throw new \LogicException("autoLinks need the account of the message");
		}
		$links = self::list($email, 'autoLinks');
		if (count($links) > self::MAX_AUTO_LINKS) {
			throw new InvalidPatch("A message links to at most " . self::MAX_AUTO_LINKS . " items", ['autoLinks']);
		}
		foreach ($links as $link) {
			$link = is_object($link) ? (array) $link : $link;
			if (!is_array($link) || !is_string($link['entity'] ?? null) || !(is_string($link['entityId'] ?? null) || is_int($link['entityId'] ?? null))) {
				throw new InvalidPatch("autoLinks must be a list of objects with entity and entityId", ['autoLinks']);
			}
		}
		return AutoLinkTags::readable($links);
	}

	/**
	 * @param array<string, mixed> $email
	 * @param array<string, mixed> $values bodyValues
	 * @return string|null The value of the part
	 * @throws InvalidPatch
	 */
	private static function bodyPart(array $email, string $property, string $type, array $values): ?string
	{
		$parts = self::list($email, $property);
		if (count($parts) > 1) {
			throw new InvalidPatch($property . " can have one part", [$property]);
		}
		if (!$parts) {
			return null;
		}
		$part = (array) $parts[0];
		$partId = $part['partId'] ?? null;
		$value = is_string($partId) ? (array) ($values[$partId] ?? []) : [];
		if (($part['type'] ?? $type) !== $type || !isset($value['value']) || !is_string($value['value'])
			|| array_diff(array_keys($part), ['partId', 'type'])) {
			throw new InvalidPatch($property . " must be a " . $type . " part with its value in bodyValues", [$property]);
		}
		return $value['value'];
	}

	/**
	 * An attachment by blob ID
	 *
	 * @param mixed $attachment An EmailBodyPart with blobId and optionally type, name, disposition and cid
	 * @throws InvalidPatch
	 * @throws \Exception
	 */
	private static function attachment(mixed $attachment): Attachment
	{
		$attachment = is_array($attachment) || is_object($attachment) ? (array) $attachment : [];
		$blobId = $attachment['blobId'] ?? null;
		$blob = is_string($blobId) ? Blob::findReadable($blobId) : null;
		if (!$blob instanceof Blob || array_diff(array_keys($attachment), ['blobId', 'type', 'name', 'disposition', 'cid', 'size'])) {
			throw new InvalidPatch("Unknown blob, or an attachment property that can't be set", ['attachments']);
		}

		$result = Attachment::fromBlob($blob);
		if (isset($attachment['name']) && is_string($attachment['name'])) {
			$result->setFilename($attachment['name']);
		}
		if (isset($attachment['type']) && is_string($attachment['type']) && preg_match('/^[\w.+-]+\/[\w.+-]+$/', $attachment['type'])) {
			$result->setContentType(strtolower($attachment['type']));
		}
		if (($attachment['disposition'] ?? null) === 'inline' && isset($attachment['cid'])) {
			if (!is_string($attachment['cid']) || !preg_match('/^[^\s<>"]+$/', $attachment['cid'])) {
				throw new InvalidPatch("Invalid cid", ['attachments']);
			}
			$result->setInline(true)->setId($attachment['cid']);
		}
		return $result;
	}

	/**
	 * The addresses of an address property, like "to"
	 *
	 * @param array<string, mixed> $email
	 * @return Address[]
	 * @throws InvalidPatch
	 */
	private static function addresses(array $email, string $property): array
	{
		$addresses = [];
		foreach (self::list($email, $property) as $address) {
			$address = is_array($address) || is_object($address) ? (array) $address : [];
			$name = $address['name'] ?? null;
			// the check PHPMailer does, which otherwise leaves an invalid address out without an error
			if (!is_string($address['email'] ?? null) || !PHPMailer::validateAddress($address['email'])
				|| (isset($name) && !is_string($name))) {
				throw new InvalidPatch("Invalid address in " . $property, [$property]);
			}
			$addresses[] = new Address($address['email'], isset($name) ? str_replace(["\r", "\n"], ' ', $name) : null);
		}
		return $addresses;
	}

	/**
	 * Message-IDs without angle brackets, like messageId and references
	 *
	 * @param array<string, mixed> $email
	 * @return string[]
	 * @throws InvalidPatch
	 */
	private static function messageIds(array $email, string $property): array
	{
		$ids = self::list($email, $property);
		foreach ($ids as $id) {
			if (!is_string($id) || !preg_match('/^[^\s<>@]+@[^\s<>@]+$/', $id)) {
				throw new InvalidPatch("Invalid Message-ID in " . $property, [$property]);
			}
		}
		return array_values($ids);
	}

	/**
	 * A property that is a list or null
	 *
	 * @param array<string, mixed> $email
	 * @return array<int, mixed>
	 * @throws InvalidPatch
	 */
	private static function list(array $email, string $property): array
	{
		$value = $email[$property] ?? [];
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidPatch($property . " must be a list", [$property]);
		}
		return $value;
	}

	/**
	 * @throws InvalidPatch
	 */
	private static function date(mixed $value, string $property): DateTime
	{
		// a Date (RFC 8620) with a time zone offset, or a UTCDate, also with fractions of a second
		if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})\z/', $value)) {
			throw new InvalidPatch($property . " must be a date like 2026-12-17T10:00:00+01:00", [$property]);
		}
		try {
			return new DateTime($value);
		} catch (\Exception $e) {
			throw new InvalidPatch($property . " must be a date like 2026-12-17T10:00:00+01:00", [$property]);
		}
	}
}
