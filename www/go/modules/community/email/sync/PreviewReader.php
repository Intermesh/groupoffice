<?php

namespace go\modules\community\email\sync;

use go\core\imap\BodyParts;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\imap\SinglePart;
use go\core\util\StringUtil;

/**
 * Reads the preview of messages (RFC 8621 Email.preview): the start of their text
 *
 * Only the first bytes of the first part of the text body are fetched, for many messages at once: one FETCH per part
 * number. An HTML part gets more bytes, as it often starts with a head and styles. A message without a text part, like
 * an encrypted S/MIME message, gets an empty preview: decrypted text never goes into the index.
 */
final class PreviewReader
{
	/**
	 * The most characters of a preview, as in RFC 8621
	 */
	const LENGTH = 256;

	/**
	 * Bytes fetched of a text/plain part
	 */
	const TEXT_BYTES = 2048;

	/**
	 * Bytes fetched of a text/html part
	 */
	const HTML_BYTES = 16384;

	/**
	 * Read the previews of messages of one mailbox
	 *
	 * @param Message[] $messages Fetched with BODYSTRUCTURE
	 * @return array<int, string> The preview by UID, "" for a message without text. A message whose part the server
	 *   didn't return is left out, so it can be tried again.
	 * @throws \Exception When the connection failed
	 */
	public static function read(ImapMailbox $imap, array $messages): array
	{
		$previews = [];
		/** @var array<string, array{uids: int[]}> $groups UIDs by part number and size */
		$groups = [];
		$parts = [];
		foreach ($messages as $message) {
			$part = self::textPart($message);
			if (!$part) {
				$previews[$message->uid] = '';
				continue;
			}
			$parts[$message->uid] = $part;
			$bytes = $part->subtype === 'html' ? self::HTML_BYTES : self::TEXT_BYTES;
			$groups[$part->partNumber . '/' . $bytes]['uids'][] = $message->uid;
		}

		foreach ($groups as $key => $group) {
			[$partNumber, $bytes] = explode('/', $key);
			$data = $imap->fetchPartialParts($group['uids'], $partNumber, (int) $bytes);
			if ($data === false) {
				go()->debug("Previews of part " . $partNumber . " could not be fetched");
				continue;
			}
			foreach ($data as $uid => $raw) {
				if (isset($parts[$uid])) {
					$previews[$uid] = self::preview($raw, $parts[$uid]);
				}
			}
		}
		return $previews;
	}

	/**
	 * The first part of the text body: text/plain, or text/html when the message has no plain text
	 */
	private static function textPart(Message $message): ?SinglePart
	{
		try {
			$body = BodyParts::fromMessage($message);
		} catch (\Exception $e) {
			// a body structure that can't be read shouldn't stop the sync
			return null;
		}
		$part = $body?->textBody[0] ?? null;
		return $part instanceof SinglePart && $part->type === 'text' && in_array($part->subtype, ['plain', 'html'], true)
			? $part
			: null;
	}

	/**
	 * The preview of the start of a part: decoded, as text, on one line
	 *
	 * @param string $raw The first bytes of the part, still encoded
	 */
	public static function preview(string $raw, SinglePart $part): string
	{
		$data = match (strtolower((string) $part->encoding)) {
			'base64' => self::decodeBase64($raw),
			// without an escape that was cut off at the end
			'quoted-printable' => quoted_printable_decode(preg_replace('/=[0-9A-Fa-f]?$/', '', $raw)),
			default => $raw
		};
		$charset = $part->params['charset'] ?? null;
		if (!isset($charset) || in_array(strtolower($charset), ['utf-8', 'utf8', 'us-ascii'], true)) {
			$data = self::cutIncompleteUtf8($data);
		}
		$text = StringUtil::cleanUtf8($data, $charset);

		if ($part->subtype === 'html') {
			// what isn't text, also when the end of the element was cut off
			$text = preg_replace('#<(head|style|script|title)\b.*?(</\1\s*>|$)#is', ' ', $text);
			// a tag that was cut off
			$text = preg_replace('/<[^>]*$/', '', $text);
			// blocks and line breaks are spaces on one line
			$text = preg_replace('#<(br|/?p|/?div|/?li|/?tr|/?td|/?h[1-6]|/?blockquote)\b[^>]*>#i', ' ', $text);
			$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
		}

		// the hidden tags of GroupOffice that link a sent message, see AutoLinkTags
		$text = preg_replace('/\[link:[A-Za-z0-9+\/=]{1,1000}\]/', ' ', $text);
		$text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
		return mb_substr($text, 0, self::LENGTH);
	}

	/**
	 * Without a UTF-8 character at the end that was cut off
	 */
	private static function cutIncompleteUtf8(string $data): string
	{
		$length = strlen($data);
		for ($i = 1; $i <= min(4, $length); $i++) {
			$byte = ord($data[$length - $i]);
			if (($byte & 0xC0) === 0x80) {
				// a continuation byte: the first byte of the character is before it
				continue;
			}
			$needed = $byte >= 0xF0 ? 4 : ($byte >= 0xE0 ? 3 : ($byte >= 0xC0 ? 2 : 1));
			return $needed > $i ? substr($data, 0, $length - $i) : $data;
		}
		return $data;
	}

	private static function decodeBase64(string $raw): string
	{
		$raw = preg_replace('/[^A-Za-z0-9+\/=]/', '', $raw);
		// whole groups of 4 characters only
		return (string) base64_decode(substr($raw, 0, strlen($raw) - strlen($raw) % 4));
	}
}
