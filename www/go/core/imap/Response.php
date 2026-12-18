<?php

namespace go\core\imap;

/**
 * One response of the IMAP server, read by {@see Tokenizer}
 *
 * The tokens of data are strings for atoms, numbers, quoted strings and literals, null for NIL, arrays for lists and
 * {@see StreamedLiteral} for a literal that was streamed. An atom with a section, like BODY[HEADER.FIELDS (SUBJECT)]<0>,
 * is one string.
 */
final readonly class Response
{
	/**
	 * @param ResponseType $type
	 * @param string|null $tag The tag of a tagged response, "*" for untagged and null for a continuation
	 * @param array<int, mixed> $tokens The data of an untagged response that isn't a status, like ["3", "EXISTS"]
	 * @param string|null $status OK, NO, BAD, BYE or PREAUTH, in capitals
	 * @param array<int, mixed>|null $code The tokens of the response code between [], like ["UIDNEXT", "4"]. The first is in capitals.
	 * @param string $text The human-readable text of a status or continuation, as the server sent it
	 */
	public function __construct(
		public ResponseType $type,
		public ?string $tag,
		public array $tokens = [],
		public ?string $status = null,
		public ?array $code = null,
		public string $text = ''
	) {
	}

	/**
	 * Whether this is a status response: OK, NO, BAD, BYE or PREAUTH
	 */
	public function isStatus(): bool
	{
		return isset($this->status);
	}

	/**
	 * Whether this is the OK that ends a command
	 */
	public function isOk(): bool
	{
		return $this->status === 'OK';
	}

	/**
	 * The kind of data: the first token, like "LIST" or "SEARCH", or the token after the number, like "FETCH" or
	 * "EXISTS", in capitals. Null for a status or continuation.
	 */
	public function getName(): ?string
	{
		if (isset($this->status) || $this->type === ResponseType::Continuation) {
			return null;
		}
		$name = isset($this->tokens[0]) && is_string($this->tokens[0]) && ctype_digit($this->tokens[0]) ? $this->tokens[1] ?? null : $this->tokens[0] ?? null;
		return is_string($name) ? strtoupper($name) : null;
	}

	/**
	 * The items of a FETCH response
	 *
	 * @return array<string, mixed> The items by their name in capitals, like ["UID" => "5", "FLAGS" => ["\\Seen"],
	 *   "BODY[1]" => "data"]
	 */
	public function getFetchItems(): array
	{
		if ($this->getName() !== 'FETCH' || !isset($this->tokens[2]) || !is_array($this->tokens[2])) {
			return [];
		}
		$items = [];
		$list = $this->tokens[2];
		for ($i = 0, $c = count($list); $i + 1 < $c; $i += 2) {
			if (is_string($list[$i])) {
				$items[strtoupper($list[$i])] = $list[$i + 1];
			}
		}
		return $items;
	}

	/**
	 * The name of the response code, like "UIDNEXT", or null without one
	 */
	public function getCodeName(): ?string
	{
		return isset($this->code[0]) && is_string($this->code[0]) ? $this->code[0] : null;
	}
}
