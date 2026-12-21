<?php

namespace go\modules\community\email\body;

use go\core\fs\Blob;
use go\core\imap\BodyParts;
use go\core\imap\SinglePart;
use go\core\imap\SourceMessage;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\Address;
use go\core\util\DateTime;

/**
 * Email/parse (RFC 8621): a message in a blob as an Email, without the mail server
 *
 * For a message that is stored elsewhere, like a copy that is linked to an item, so it shows the same as a message
 * on the server. The parts are read with {@see SourceMessage} and formatted by {@see EmailBodyReader::readParts()}.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-4.9
 */
class EmailParser
{
	/**
	 * The most blobs of one call
	 */
	const MAX_BLOBS = 10;

	/**
	 * The largest message that is parsed: it's read into memory as a whole
	 */
	const MAX_SIZE = 20 * 1024 * 1024;

	/**
	 * The properties of an Email that Email/parse returns
	 */
	const PROPERTIES = ['id', 'blobId', 'threadId', 'mailboxIds', 'keywords', 'size', 'receivedAt', 'messageId', 'inReplyTo',
		'references', 'sender', 'from', 'to', 'cc', 'bcc', 'replyTo', 'subject', 'sentAt', 'hasAttachment', 'preview',
		'bodyStructure', 'textBody', 'htmlBody', 'attachments', 'bodyValues'];

	/**
	 * The properties without "properties" (RFC 8621)
	 */
	const DEFAULT_PROPERTIES = ['messageId', 'inReplyTo', 'references', 'sender', 'from', 'to', 'cc', 'bcc', 'replyTo',
		'subject', 'sentAt', 'hasAttachment', 'preview', 'bodyValues', 'textBody', 'htmlBody', 'attachments'];

	/**
	 * The blob ID of a part of a parsed message: a route to {@see \go\modules\community\email\Module::downloadParsed()}
	 *
	 * @param string $blobId The blob of the message
	 * @param string $section The IMAP section, eg. "2.1"
	 */
	public static function partBlobId(string $blobId, string $section): string
	{
		return 'community-email-parsed-' . $blobId . '-' . str_replace('.', '_', $section);
	}

	/**
	 * Read the message in a blob that the user may read
	 *
	 * @param string $blobId A blob ID, also a routed one, like "community-email-message-1"
	 * @return array{Blob, SourceMessage}|null Null when the user may not read it or it doesn't exist
	 * @throws NotParsable When it's too large or can't be read as a message
	 */
	public static function findMessage(string $blobId): ?array
	{
		$blob = Blob::findReadable($blobId);
		if (!$blob) {
			return null;
		}
		if ($blob->size > self::MAX_SIZE) {
			throw new NotParsable("The message is larger than " . self::MAX_SIZE . " bytes");
		}
		$source = file_get_contents($blob->path());
		if ($source === false) {
			return null;
		}
		try {
			return [$blob, new SourceMessage($source)];
		} catch (\Throwable $e) {
			throw new NotParsable($e->getMessage(), 0, $e);
		}
	}

	/**
	 * Handles Email/parse
	 *
	 * Arguments: blobIds, properties, and bodyProperties, fetchTextBodyValues, fetchHTMLBodyValues, fetchAllBodyValues
	 * and maxBodyValueBytes as in Email/get. A blob that the user may not read is in "notFound", like one that doesn't
	 * exist. id, threadId, mailboxIds, keywords and receivedAt are null, as the message isn't in the mail store.
	 *
	 * @return array{accountId: mixed, parsed: array<string, array>|object, notParsable: string[], notFound: string[]}
	 * @throws InvalidArguments
	 */
	public static function parse(array $params): array
	{
		$blobIds = $params['blobIds'] ?? null;
		if (!is_array($blobIds) || !array_is_list($blobIds) || count($blobIds) > self::MAX_BLOBS || array_filter($blobIds, fn($id) => !is_string($id))) {
			throw new InvalidArguments("blobIds must be a list of at most " . self::MAX_BLOBS . " blob IDs");
		}
		$properties = $params['properties'] ?? self::DEFAULT_PROPERTIES;
		if (!is_array($properties) || array_diff($properties, self::PROPERTIES)) {
			throw new InvalidArguments("Unknown properties, the supported properties are: " . implode(', ', self::PROPERTIES));
		}
		if (isset($params['bodyProperties']) && (!is_array($params['bodyProperties']) || array_diff($params['bodyProperties'], array_merge(EmailBodyReader::DEFAULT_BODY_PART_PROPERTIES, ['subParts'])))) {
			throw new InvalidArguments("Unknown bodyProperties");
		}

		$result = ['accountId' => $params['accountId'] ?? null, 'parsed' => [], 'notParsable' => [], 'notFound' => []];
		foreach (array_unique($blobIds) as $blobId) {
			try {
				$found = self::findMessage($blobId);
			} catch (NotParsable $e) {
				go()->debug("Blob " . $blobId . " can't be parsed: " . $e->getMessage());
				$result['notParsable'][] = $blobId;
				continue;
			}
			if (!$found) {
				$result['notFound'][] = $blobId;
				continue;
			}
			[$blob, $message] = $found;
			$partBlobId = fn(SinglePart $part) => self::partBlobId($blob->id, $part->partNumber);
			$result['parsed'][$blobId] = self::email($message, $properties, $params, $blob->id, $partBlobId);
		}
		if (!$result['parsed']) {
			$result['parsed'] = new \stdClass();
		}
		return $result;
	}

	/**
	 * A message as an Email of Email/parse, like a decrypted message that another module reads
	 *
	 * @param string[] $properties See {@see PROPERTIES}
	 * @param array<string, mixed> $params bodyProperties, fetchTextBodyValues, fetchHTMLBodyValues, fetchAllBodyValues
	 *   and maxBodyValueBytes as in Email/get
	 * @param string|null $blobId The blob of the whole message
	 * @param \Closure(SinglePart): string $partBlobId The blob ID of a part, which the module serves
	 * @return array<string, mixed>
	 */
	public static function email(SourceMessage $message, array $properties, array $params, ?string $blobId, \Closure $partBlobId): array
	{
		$email = [];
		foreach ($properties as $property) {
			$email[$property] = match ($property) {
				'blobId' => $blobId,
				'size' => $message->size,
				'messageId' => isset($message->messageId) ? [$message->messageId] : null,
				'inReplyTo' => isset($message->inReplyTo) ? [$message->inReplyTo] : null,
				'references' => $message->references ?: null,
				'from' => self::addresses(isset($message->from) ? [$message->from] : []),
				'to' => self::addresses($message->to),
				'cc' => self::addresses($message->cc),
				'bcc' => self::addresses($message->bcc),
				'replyTo' => self::addresses(isset($message->replyTo) ? [$message->replyTo] : []),
				'subject' => $message->subject ?? '',
				'sentAt' => isset($message->date) ? DateTime::createFromInterface($message->date) : null,
				'hasAttachment' => self::hasAttachment($message),
				// id, threadId, mailboxIds, keywords and receivedAt: not in the mail store. sender and preview: like Email/get.
				default => null,
			};
		}

		$bodyProperties = array_values(array_intersect(EmailBodyReader::BODY_PROPERTIES, $properties));
		$parts = $bodyProperties ? BodyParts::fromMessage($message) : null;
		if ($parts) {
			$email = array_merge($email, EmailBodyReader::readParts($parts, $partBlobId, $bodyProperties, $params));
		}
		return $email;
	}

	/**
	 * Addresses as in Email/get: [{name, email}], null when there are none
	 *
	 * @param Address[] $addresses
	 */
	private static function addresses(array $addresses): ?array
	{
		$list = [];
		foreach ($addresses as $address) {
			if ($address instanceof Address) {
				$name = $address->getName();
				$list[] = ['name' => isset($name) && $name !== '' ? $name : null, 'email' => $address->getEmail()];
			}
		}
		return $list ?: null;
	}

	/**
	 * Parts with a file name, as the index decides it
	 */
	private static function hasAttachment(SourceMessage $message): bool
	{
		try {
			return !empty($message->getAttachments());
		} catch (\Exception) {
			return false;
		}
	}
}
