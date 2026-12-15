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
	 * The name of the response code, like "UIDNEXT", or null without one
	 */
	public function getCodeName(): ?string
	{
		return isset($this->code[0]) && is_string($this->code[0]) ? $this->code[0] : null;
	}
}
