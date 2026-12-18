<?php

namespace go\modules\community\email\write;

/**
 * Autolink tags in the body of a message that is composed.
 *
 * A tag "[link:base64(server,accountId,entity,id)]" in a sent message links it, and replies that quote it, to the item
 * (see GO\Savemailas\SavemailasModule::findAutoLinkTags()). The composer adds a tag for every link of the message and
 * keeps them in drafts. Tags of the quoted message, in a blockquote or on a line starting with ">", are never changed.
 */
class AutoLinkTags
{
	private const HTML_WRAPPER = '<div style="width:1px;height:1px;padding-left:1px;overflow:hidden">';

	/**
	 * Create the tag for a link
	 *
	 * @param int $accountId The e-mail account
	 * @param string $entity Entity name, like "Contact"
	 * @param int|string $id Entity ID
	 * @return string
	 */
	public static function create(int $accountId, string $entity, int|string $id): string
	{
		return "[link:" . base64_encode(self::serverName() . ',' . $accountId . ',' . $entity . ',' . $id) . "]";
	}

	/**
	 * Make the tags in the body match the links: add missing tags and remove the tags of links that were removed
	 *
	 * @param string $body HTML or plain text body
	 * @param bool $html True when the body is HTML
	 * @param int $accountId The e-mail account
	 * @param array $links Links like the composer sends them: [['toEntity' => 'Contact', 'toId' => 1], ...]
	 * @return string The new body
	 */
	public static function apply(string $body, bool $html, int $accountId, array $links): string
	{
		$wanted = [];
		foreach ($links as $link) {
			if (is_array($link) && !empty($link['toEntity']) && isset($link['toId']) && $link['toId'] !== '') {
				$wanted[$link['toEntity'] . ',' . $link['toId']] = self::create($accountId, (string)$link['toEntity'], $link['toId']);
			}
		}

		$present = [];
		$removed = false;
		$body = self::replaceOwn($body, $html, $accountId, function (array $tag) use ($wanted, &$present, &$removed) {
			$key = $tag['entity'] . ',' . $tag['id'];
			if (isset($wanted[$key]) && !isset($present[$key])) {
				$present[$key] = true;
				return null; // keep
			}
			$removed = true;
			return '';
		});

		$add = array_diff_key($wanted, $present);
		if (empty($add)) {
			return $removed && !$html ? rtrim($body) . "\n" : $body;
		}

		if ($html) {
			$tags = '';
			foreach ($add as $tag) {
				$tags .= self::HTML_WRAPPER . $tag . '</div>';
			}
			// Inside the body of a whole document, where a parser keeps it
			$end = strripos($body, '</body>');
			$body = $end === false ? $body . $tags : substr($body, 0, $end) . $tags . substr($body, $end);
		} else {
			$body = rtrim($body) . "\n\n" . implode("\n", $add) . "\n";
		}

		return $body;
	}

	/**
	 * Find the tags of this server and account that the composer added, not those of a quoted message
	 *
	 * @param string $body HTML or plain text body
	 * @param bool $html True when the body is HTML
	 * @param int $accountId The e-mail account
	 * @return array [['entity' => 'Contact', 'entityId' => 1], ...]
	 */
	public static function find(string $body, bool $html, int $accountId): array
	{
		$found = [];
		self::replaceOwn($body, $html, $accountId, function (array $tag) use (&$found) {
			$id = ctype_digit($tag['id']) ? (int)$tag['id'] : $tag['id'];
			$found[$tag['entity'] . ',' . $tag['id']] = ['entity' => $tag['entity'], 'entityId' => $id];
			return null;
		});
		return array_values($found);
	}

	/**
	 * Call $fn for every tag of this server and account outside quoted text. $fn returns null to keep the tag or a
	 * replacement for the tag and its wrapper.
	 */
	private static function replaceOwn(string $body, bool $html, int $accountId, callable $fn): string
	{
		if ($html) {
			// The tag with the div around it that only holds the tag, or the tag alone when the editor changed the div
			$pattern = '~<div\b[^>]*>\s*\[link:([^\]]{1,1000})\]\s*</div>|\[link:([^\]]{1,1000})\]~i';
		} else {
			// Only a line that is just the tag. Quoted lines start with ">".
			$pattern = '~^[ \t]*\[link:([^\]\r\n]{1,1000})\][ \t]*(?:\r?\n|$)~m';
		}

		$result = preg_replace_callback($pattern, function (array $m) use ($body, $html, $accountId, $fn) {
			$encoded = $m[1][0] !== '' ? $m[1][0] : ($m[2][0] ?? '');
			$tag = self::decode($encoded);
			if (!$tag || $tag['server'] !== self::serverName() || $tag['accountId'] !== (string)$accountId) {
				return $m[0][0];
			}
			if ($html && self::inBlockquote($body, $m[0][1])) {
				return $m[0][0];
			}
			$replacement = $fn($tag);
			return $replacement ?? $m[0][0];
		}, $body, -1, $count, PREG_OFFSET_CAPTURE);

		return $result ?? $body;
	}

	private static function inBlockquote(string $html, int $offset): bool
	{
		$before = substr($html, 0, $offset);
		return preg_match_all('~<blockquote\b~i', $before) > preg_match_all('~</blockquote\s*>~i', $before);
	}

	private static function decode(string $encoded): ?array
	{
		// The same clean up as SavemailasModule::findAutoLinkTags() for tags that an editor changed
		$encoded = strip_tags($encoded);
		$encoded = preg_replace('/\s+/', '', $encoded);
		$encoded = preg_replace('/&.+;/', '', $encoded);

		$decoded = base64_decode($encoded, true);
		if ($decoded === false) {
			return null;
		}
		$props = explode(',', $decoded);
		if (count($props) !== 4) {
			return null;
		}
		return ['server' => $props[0], 'accountId' => $props[1], 'entity' => $props[2], 'id' => $props[3]];
	}

	private static function serverName(): string
	{
		return $_SERVER['SERVER_NAME'] ?? '';
	}
}
