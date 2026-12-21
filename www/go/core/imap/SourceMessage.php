<?php

namespace go\core\imap;

use go\core\mail\MimeDecode;
use stdClass;

/**
 * A message read from its MIME source instead of from an IMAP server, like a linked copy of a message
 *
 * The new stack's counterpart of the legacy GO\Email\Model\SavedMessage, which goes when the old e-mail module is
 * retired.
 *
 * It has the same body structure and part numbers as the message on an IMAP server, so {@see Structure},
 * {@see BodyParts} and the parts' data work the same. A message/rfc822 part is one part with the attached message as
 * its data, as {@see SinglePart} treats it. The parts are read with {@see MimeDecode}, which splits the multipart types
 * it knows (mixed, alternative, related, signed, report, digest and a few others): another multipart type, like
 * multipart/encrypted, is one part.
 *
 * It never connects: the mailbox isn't set.
 */
class SourceMessage extends Message
{
	/**
	 * @var array<string, string> The encoded data of the parts by part number, "" for the whole source
	 */
	private array $data = [];

	/**
	 * @param string $source The MIME source, eg. the contents of an .eml file
	 * @throws \Exception When the source can't be read, like a multipart part without a boundary
	 */
	public function __construct(string $source)
	{
		// no parent constructor: there's no mailbox
		$this->uid = 0;
		$this->size = strlen($source);
		$this->data[''] = $source;

		[$headers, $body] = self::splitHeaders($source);
		$this->data['HEADER'] = $headers;
		$this->data['TEXT'] = $body;
		Mailbox::applyHeaders($this, $headers);

		$decoder = new MimeDecode($source);
		$decoder->decodeBodies = false;
		$decoder->decodeHeaders = false;
		$root = $decoder->decodeToArray();

		$this->setBodyStructure(empty($root->parts) ? $this->singlePart($root, '1') : $this->multiPart($root, ''));
	}

	/**
	 * @return array{string, string} The header block and the body
	 */
	private static function splitHeaders(string $source): array
	{
		if (preg_match("/^(.*?)\r?\n\r?\n(.*)\z/s", $source, $match)) {
			return [$match[1], $match[2]];
		}
		return [$source, ''];
	}

	/**
	 * The body structure of a multipart part, as an IMAP server gives it: the sub parts, the subtype and the parameters
	 */
	private function multiPart(stdClass $node, string $partNumber): array
	{
		$struct = [];
		foreach ($node->parts as $i => $sub) {
			$subNumber = ($partNumber === '' ? '' : $partNumber . '.') . ($i + 1);
			$struct[] = empty($sub->parts) ? $this->singlePart($sub, $subNumber) : $this->multiPart($sub, $subNumber);
		}
		$struct[] = $node->ctype_secondary ?? 'mixed';
		$struct[] = self::paramList($node->ctype_parameters ?? []);
		return $struct;
	}

	/**
	 * The body structure of a part that isn't multipart, in the field order of {@see SinglePart}
	 */
	private function singlePart(stdClass $node, string $partNumber): array
	{
		$data = (string) ($node->body ?? '');
		$this->data[$partNumber] = $data;

		$type = $node->ctype_primary ?? 'text';
		$struct = [
			$type,
			$node->ctype_secondary ?? 'plain',
			self::paramList($node->ctype_parameters ?? []),
			self::header($node, 'content-id'),
			self::header($node, 'content-description'),
			self::header($node, 'content-transfer-encoding') ?? '7bit',
			(string) strlen($data),
		];
		if ($type === 'text') {
			$struct[] = (string) substr_count($data, "\n");
		}
		$struct[] = null; // md5
		$struct[] = isset($node->disposition) ? [$node->disposition, self::paramList($node->d_parameters ?? [])] : null;
		// language and location: SinglePart reads up to one field less than it gets for a part that isn't text
		$struct[] = self::header($node, 'content-language');
		$struct[] = self::header($node, 'content-location');
		return $struct;
	}

	/**
	 * The first value of a header of a part
	 */
	private static function header(stdClass $node, string $name): ?string
	{
		$value = $node->headers[$name] ?? null;
		if (is_array($value)) {
			$value = $value[0] ?? null;
		}
		return is_string($value) ? trim($value) : null;
	}

	/**
	 * Parameters as an IMAP list: ["charset", "utf-8", "name", "a.pdf"]
	 *
	 * @param array<string, string> $params
	 */
	private static function paramList(array $params): ?array
	{
		$list = [];
		foreach ($params as $name => $value) {
			// MimeDecode has every parameter in its own case and lower case
			if ($name !== strtolower($name) && isset($params[strtolower($name)])) {
				continue;
			}
			$list[] = (string) $name;
			$list[] = (string) $value;
		}
		return $list ?: null;
	}

	/**
	 * The data of a part, still encoded with its transfer encoding, as an IMAP server gives it
	 *
	 * @param string $partNumber eg. "1.2", "" for the whole source, "HEADER" or "TEXT"
	 * @return string|bool|null The data, true if a streamer is given, or null when there's no such part
	 */
	public function fetchPartData(string $partNumber, bool $peek = true, ?Streamer $streamer = null): string|bool|null
	{
		$data = $this->data[$partNumber] ?? null;
		if (!isset($streamer) || !isset($data)) {
			return $data;
		}
		$streamer->put($data);
		$streamer->finish();
		return true;
	}
}
