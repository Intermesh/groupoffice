<?php

namespace go\core\imap;

use Closure;

/**
 * The body of a message as JMAP Mail (RFC 8621) sees it: the parts to show as text, as HTML, and the attachments
 *
 * It follows the algorithm of RFC 8621 section 4.1.4 on the body structure of IMAP, see {@see Structure}. A message
 * with only a text/plain part has it in {@see $htmlBody} too, so a client must look at the type of a part and never
 * assume HTML.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-4.1.4
 */
class BodyParts
{
	/**
	 * @var SinglePart[] The parts to show when showing text
	 */
	public array $textBody = [];

	/**
	 * @var SinglePart[] The parts to show when showing HTML
	 */
	public array $htmlBody = [];

	/**
	 * @var SinglePart[] The parts that aren't in the text or HTML body, and inline images when one of those is text only
	 */
	public array $attachments = [];

	/**
	 * @param Part $root The part of the message, the first of {@see Structure::getParts()}
	 */
	public function __construct(public readonly Part $root)
	{
		$html = new \ArrayObject();
		$text = new \ArrayObject();
		$attachments = new \ArrayObject();
		self::parse([$root], 'mixed', false, $html, $text, $attachments);

		$this->htmlBody = $html->getArrayCopy();
		$this->textBody = $text->getArrayCopy();
		$this->attachments = $attachments->getArrayCopy();
	}

	/**
	 * Find the parts of a message
	 *
	 * @return self|null Null when the server returned no body structure
	 */
	public static function fromMessage(Message $message): ?self
	{
		$structure = $message->getStructure();
		$root = $structure ? ($structure->getParts()[0] ?? null) : null;
		return $root ? new self($root) : null;
	}

	/**
	 * The parseStructure function of RFC 8621
	 *
	 * The lists are objects, so setting one to null here only stops adding to it in this part of the tree, as in the RFC.
	 *
	 * @param Part[] $parts
	 */
	private static function parse(array $parts, string $multipartType, bool $inAlternative, ?\ArrayObject $htmlBody, ?\ArrayObject $textBody, \ArrayObject $attachments): void
	{
		$textLength = $textBody ? count($textBody) : -1;
		$htmlLength = $htmlBody ? count($htmlBody) : -1;

		foreach (array_values($parts) as $i => $part) {
			$type = $part->getContentType();

			if ($part instanceof MultiPart) {
				$subType = (string) $part->subtype;
				self::parse($part->parts, $subType, $inAlternative || $subType === 'alternative', $htmlBody, $textBody, $attachments);
				continue;
			}

			$isInline = self::dispositionType($part) !== 'attachment'
				&& ($type === 'text/plain' || $type === 'text/html' || self::isInlineMediaType($type))
				&& ($i === 0 || ($multipartType !== 'related' && (self::isInlineMediaType($type) || $part->getFilename() === null)));

			if (!$isInline) {
				$attachments[] = $part;
				continue;
			}

			if ($multipartType === 'alternative') {
				switch ($type) {
					case 'text/plain':
						$textBody?->append($part);
						break;
					case 'text/html':
						$htmlBody?->append($part);
						break;
					default:
						$attachments[] = $part;
				}
				continue;
			}

			if ($inAlternative) {
				if ($type === 'text/plain') {
					$htmlBody = null;
				}
				if ($type === 'text/html') {
					$textBody = null;
				}
			}
			$textBody?->append($part);
			$htmlBody?->append($part);
			if ((!$textBody || !$htmlBody) && self::isInlineMediaType($type)) {
				$attachments[] = $part;
			}
		}

		if ($multipartType === 'alternative' && $textBody && $htmlBody) {
			// only an HTML part: show it as text too
			if ($textLength === count($textBody) && $htmlLength !== count($htmlBody)) {
				for ($i = $htmlLength; $i < count($htmlBody); $i++) {
					$textBody[] = $htmlBody[$i];
				}
			}
			// only a text part: show it as HTML too
			if ($htmlLength === count($htmlBody) && $textLength !== count($textBody)) {
				for ($i = $textLength; $i < count($textBody); $i++) {
					$htmlBody[] = $textBody[$i];
				}
			}
		}
	}

	private static function isInlineMediaType(string $type): bool
	{
		return str_starts_with($type, 'image/') || str_starts_with($type, 'audio/') || str_starts_with($type, 'video/');
	}

	/**
	 * eg. "inline" or "attachment", lower case, or null when the part has no Content-Disposition
	 */
	public static function dispositionType(Part $part): ?string
	{
		if (!is_array($part->disposition) || empty($part->disposition)) {
			return null;
		}
		$type = key($part->disposition);
		return is_string($type) ? strtolower($type) : null;
	}

	/**
	 * A part as an EmailBodyPart of JMAP Mail
	 *
	 * The size is the decoded size estimated from the encoded size in the body structure: IMAP doesn't tell the
	 * decoded size.
	 *
	 * @param Closure(SinglePart): string $blobId The blob ID of a part with data
	 * @param bool $withSubParts Include the parts of a multipart, for bodyStructure
	 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-4.1.4
	 */
	public static function toJmap(Part $part, Closure $blobId, bool $withSubParts = false): array
	{
		$type = $part->getContentType();
		$single = $part instanceof SinglePart;

		$charset = $part->params['charset'] ?? null;
		if (!isset($charset) && $single && $part->type === 'text') {
			// the default of RFC 2045
			$charset = 'us-ascii';
		}

		$language = $part->language;
		if (is_string($language)) {
			$language = [$language];
		}

		$jmap = [
			'partId' => $single ? $part->partNumber : null,
			'blobId' => $single ? $blobId($part) : null,
			'size' => $single ? self::decodedSize($part) : 0,
			'name' => $part->getFilename(),
			'type' => $type,
			'charset' => $single ? $charset : null,
			'disposition' => self::dispositionType($part),
			'cid' => $part->id,
			'language' => is_array($language) ? array_values(array_filter($language, 'is_string')) : null,
			'location' => $part->location,
		];

		if ($withSubParts) {
			$jmap['subParts'] = $part instanceof MultiPart
				? array_map(fn(Part $sub) => self::toJmap($sub, $blobId, true), $part->parts)
				: null;
		}

		return $jmap;
	}

	private static function decodedSize(SinglePart $part): int
	{
		$size = (int) $part->size;
		return match (strtolower((string) $part->encoding)) {
			// 4 characters for 3 bytes, and line breaks every 76 characters
			'base64' => (int) floor($size * 57 / 78),
			default => $size
		};
	}
}
