<?php

namespace GO\Base\Mail;

/**
 * Turns the BODYSTRUCTURE of a FETCH response into the array of {@see Imap::get_message_structure()}
 *
 * The rules are those of {@see ImapBodyStruct}, which reads the response as a flat list of words, applied to the
 * tokens of {@see \go\core\imap\Tokenizer}. Two cases differ on purpose:
 *
 * - The fields after the size of a message/rfc822 part are its envelope, body structure and lines, then md5,
 *   disposition, language and location. The old parser took the envelope for md5 and disposition.
 * - The filename is taken from all "filename" parameters of the disposition. The old parser stopped at the first other
 *   parameter, like "size" or "creation-date".
 *
 * Quoted strings are without the backslashes of their escapes.
 */
final class StructureArray
{
	/**
	 * The fields of a single part that are false when the server didn't send them or sent NIL, in the order in which
	 * they're added to the array
	 */
	private const FIELDS = ['name', 'type', 'subtype', 'charset', 'id', 'description', 'encoding', 'size', 'lines',
		'md5', 'disposition', 'language', 'location'];

	/**
	 * @param array $bodyStructure The value of BODYSTRUCTURE as tokens, eg. ["text", "plain", ["charset", "utf-8"], null,
	 *   null, "7bit", "5", "1"]
	 * @return array Parts by part number, like [1 => ['type' => 'text', ...], 'type' => 'message', 'subtype' => 'mixed']
	 *   for a multipart message, or [1 => ['type' => 'text', ...]] for one with a single part
	 */
	public static function fromTokens(array $bodyStructure): array
	{
		if (is_array($bodyStructure[0] ?? null)) {
			return self::multiPart($bodyStructure, '1');
		}
		return [1 => self::singlePart($bodyStructure)];
	}

	/**
	 * @param string $partNumber The number of the first part, eg. "1" or "2.1"
	 */
	private static function multiPart(array $tokens, string $partNumber): array
	{
		$struct = [];
		$i = 0;
		while (is_array($tokens[$i] ?? null)) {
			$part = $tokens[$i];
			$struct[$partNumber] = is_array($part[0] ?? null)
				? ['subs' => self::multiPart($part, $partNumber . '.1')]
				: self::singlePart($part);
			$partNumber = self::nextPartNumber($partNumber);
			$i++;
		}
		if (array_key_exists($i, $tokens)) {
			$struct['type'] = 'message';
			$struct['subtype'] = $tokens[$i] ?? 'NIL';
		}
		return $struct;
	}

	/**
	 * @param string $partNumber eg. "2" or "1.3"
	 * @return string eg. "3" or "1.4"
	 */
	private static function nextPartNumber(string $partNumber): string
	{
		$numbers = explode('.', $partNumber);
		$numbers[count($numbers) - 1]++;
		return implode('.', $numbers);
	}

	/**
	 * @param array $tokens eg. ["application", "pdf", ["name", "a.pdf"], null, null, "base64", "1200", null,
	 *   ["attachment", ["filename", "a.pdf"]], null, null]
	 */
	private static function singlePart(array $tokens): array
	{
		if (count($tokens) < 7) {
			return [];
		}

		$res = [];
		$res['type'] = strtolower(trim(self::text(array_shift($tokens))));
		$res['subtype'] = strtolower(trim(self::text(array_shift($tokens))));

		$params = array_shift($tokens);
		if (is_array($params)) {
			// After "name", the parameters split in parts (RFC 2231) like name*0 and name*1 aren't added to it
			$nameFound = false;
			for ($i = 0; $i + 1 < count($params); $i += 2) {
				$key = strtolower(self::text($params[$i]));
				$value = self::text($params[$i + 1]);
				if ($key === 'name') {
					$nameFound = true;
				}
				$star = strpos($key, '*');
				if ($star) {
					$key = substr($key, 0, $star);
					$res[$key] ??= '';
					if (!$nameFound) {
						$res[$key] .= $value;
					}
				} else {
					$res[$key] = $value;
				}
			}
		}

		$res['id'] = self::text(array_shift($tokens));
		$res['description'] = self::text(array_shift($tokens));
		$res['encoding'] = strtolower(self::text(array_shift($tokens)));
		$res['size'] = self::text(array_shift($tokens));

		if ($res['type'] === 'message' && $res['subtype'] === 'rfc822') {
			// the envelope, body structure and lines of the attached message
			array_splice($tokens, 0, 3);
		} else if ($res['type'] === 'text' && $tokens) {
			$res['lines'] = self::text(array_shift($tokens));
		}

		if ($tokens) {
			$res['md5'] = self::text(array_shift($tokens));
		}

		if ($tokens) {
			$disposition = array_shift($tokens);
			if (is_array($disposition)) {
				$res['disposition'] = self::text($disposition[0] ?? null);
				$dispositionParams = $disposition[1] ?? null;
				if (in_array(strtolower($res['disposition']), ['attachment', 'inline'], true) && is_array($dispositionParams)) {
					$res['filename'] = '';
					for ($i = 0; $i + 1 < count($dispositionParams); $i += 2) {
						if (str_starts_with(strtolower(self::text($dispositionParams[$i])), 'filename')) {
							$res['filename'] .= self::text($dispositionParams[$i + 1]);
						}
					}
				}
			} else {
				$res['disposition'] = self::text($disposition);
			}
		}

		if (empty($res['name']) && !empty($res['filename'])) {
			$res['name'] = $res['filename'];
		}

		if ($tokens) {
			$language = array_shift($tokens);
			$res['language'] = is_array($language) ? implode(' ', array_map([self::class, 'text'], $language)) : self::text($language);
		}
		if ($tokens) {
			$res['location'] = self::text(array_shift($tokens));
		}

		foreach (self::FIELDS as $field) {
			if (!isset($res[$field]) || strtoupper(trim($res[$field])) === 'NIL') {
				$res[$field] = false;
			} else if ($field === 'charset') {
				$res[$field] = strtolower(trim($res[$field]));
			} else {
				$res[$field] = trim($res[$field]);
			}
		}

		return $res;
	}

	/**
	 * A token as the old parser had it: NIL for null
	 */
	private static function text(mixed $token): string
	{
		return match (true) {
			$token === null => 'NIL',
			is_string($token) => $token,
			default => ''
		};
	}
}
