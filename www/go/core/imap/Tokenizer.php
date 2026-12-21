<?php

namespace go\core\imap;

/**
 * Reads the responses of an IMAP server and splits them into tokens (RFC 3501, section 9)
 *
 * ```
 * $tokenizer = new Tokenizer(new StreamReader($socket));
 * $response = $tokenizer->readResponse();
 * // * 1 FETCH (UID 5 FLAGS (\Seen) BODY[HEADER.FIELDS (SUBJECT)] {20}...
 * // ["1", "FETCH", ["UID", "5", "FLAGS", ["\Seen"], "BODY[HEADER.FIELDS (SUBJECT)]", "Subject: ..."]]
 * ```
 *
 * See {@see Response} for the tokens. The text of a status response isn't split, so a quote or bracket in it does no
 * harm. A literal that the connection cuts off throws a {@see ConnectionLostException} and closes the reader.
 */
final class Tokenizer
{
	/**
	 * The line being parsed, without its line ending
	 */
	private string $line = '';

	private int $length = 0;

	/**
	 * @var (\Closure(int, string): ?\Closure(string): void)|null
	 */
	private ?\Closure $literalHandler = null;

	public function __construct(private readonly Reader $reader)
	{
	}

	/**
	 * Stream literals instead of keeping them in memory
	 *
	 * The handler is asked for a literal directly in the list of a FETCH response, not for one in an envelope or body
	 * structure. It gets the size of the literal and the attribute before it, like "BODY[2]", and returns a function
	 * that gets the data in parts, or null to keep this literal in memory. A streamed literal is a
	 * {@see StreamedLiteral} in the tokens.
	 *
	 * @param (\Closure(int, string): ?\Closure(string): void)|null $handler
	 */
	public function setLiteralHandler(?\Closure $handler): void
	{
		$this->literalHandler = $handler;
	}

	/**
	 * Read the next response
	 *
	 * A response that isn't valid closes the reader, because what follows it, like the data of a literal, can't be
	 * told apart from the next response.
	 *
	 * @throws ConnectionLostException|TimeLimitException|ParseException
	 */
	public function readResponse(): Response
	{
		try {
			return $this->parseResponse();
		} catch (ParseException $e) {
			$this->reader->close();
			throw $e;
		}
	}

	/**
	 * Read the next response as tokens only, without a tag, for protocols with IMAP's strings, literals and lists but
	 * untagged responses, like ManageSieve (RFC 5804)
	 *
	 * ```
	 * // NO (QUOTA/MAXSIZE) "Script too large"
	 * ["NO", ["QUOTA/MAXSIZE"], "Script too large"]
	 * ```
	 *
	 * An empty line is skipped. Literals are kept in memory.
	 *
	 * @param string|null $firstLine Set to the first line of the response, without its line ending: the tokens don't
	 *   tell an atom like OK from the quoted string "OK"
	 * @return array<int, mixed> The tokens: strings, null for NIL and arrays for lists
	 * @throws ConnectionLostException|TimeLimitException|ParseException
	 */
	public function readTokens(?string &$firstLine = null): array
	{
		try {
			do {
				$this->nextLine();
			} while ($this->length === 0);
			$firstLine = $this->line;
			return $this->parseTokens(0, false)[0];
		} catch (ParseException $e) {
			$this->reader->close();
			throw $e;
		}
	}

	/**
	 * @throws ConnectionLostException|TimeLimitException|ParseException
	 */
	private function parseResponse(): Response
	{
		do {
			$this->nextLine();
		} while ($this->length === 0);

		if ($this->line[0] === '+') {
			return new Response(ResponseType::Continuation, null, text: ltrim(substr($this->line, 1), ' '));
		}

		$pos = strpos($this->line, ' ');
		if ($pos === false) {
			throw new ParseException("Response without a tag: " . $this->line);
		}
		$tag = substr($this->line, 0, $pos);
		$type = $tag === '*' ? ResponseType::Untagged : ResponseType::Tagged;
		$pos++;

		if (preg_match('/(OK|NO|BAD|BYE|PREAUTH)(?: |$)/Ai', $this->line, $matches, 0, $pos)) {
			return $this->readStatus($type, $tag, strtoupper($matches[1]), $pos + strlen($matches[0]));
		}
		if ($type === ResponseType::Tagged) {
			throw new ParseException("A tagged response must be OK, NO or BAD: " . $this->line);
		}
		return new Response($type, $tag, $this->parseTokens($pos, false)[0]);
	}

	/**
	 * Read the response code and text after OK, NO, BAD, BYE or PREAUTH
	 */
	private function readStatus(ResponseType $type, string $tag, string $status, int $pos): Response
	{
		$code = null;
		if (($this->line[$pos] ?? '') === '[') {
			try {
				[$code, $pos] = $this->parseTokens($pos + 1, true);
				if (isset($code[0]) && is_string($code[0])) {
					$code[0] = strtoupper($code[0]);
				}
			} catch (ParseException) {
				// keep a code that can't be parsed in the text
				$code = null;
			}
		}
		return new Response($type, $tag, status: $status, code: $code, text: ltrim(substr($this->line, $pos), ' '));
	}

	/**
	 * Parse tokens up to the end of the response, or of the response code
	 *
	 * A literal continues the response on the next line, so this may read more lines.
	 *
	 * @param bool $code Stop at the "]" that ends a response code
	 * @return array{0: array<int, mixed>, 1: int} The tokens and the position after them
	 * @throws ConnectionLostException|TimeLimitException|ParseException
	 */
	private function parseTokens(int $pos, bool $code): array
	{
		$tokens = [];
		$stack = [];
		$afterLiteral = false;
		while (true) {
			$pos += strspn($this->line, ' ', $pos);
			if ($pos >= $this->length) {
				if ($afterLiteral && $this->length === 0 && $stack) {
					// some servers put a line break after a literal and continue the list on the next line
					$this->nextLine();
					$pos = 0;
					$afterLiteral = false;
					continue;
				}
				if ($code) {
					throw new ParseException("Response code without \"]\": " . $this->line);
				}
				// some servers forget the last ")"
				while ($stack) {
					$list = $tokens;
					$tokens = array_pop($stack);
					$tokens[] = $list;
				}
				return [$tokens, $pos];
			}

			switch ($this->line[$pos]) {
				case '(':
					$stack[] = $tokens;
					$tokens = [];
					$pos++;
					break;

				case ')':
					if (!$stack) {
						throw new ParseException("Unexpected \")\": " . $this->line);
					}
					$list = $tokens;
					$tokens = array_pop($stack);
					$tokens[] = $list;
					$pos++;
					break;

				case '"':
					$tokens[] = $this->parseQuoted($pos);
					break;

				case ']':
					if ($code && !$stack) {
						return [$tokens, $pos + 1];
					}
					$tokens[] = $this->parseAtom($pos, $code);
					break;

				case '{':
				case '~':
					if (!$code && preg_match('/~?\{(\d+)\+?}$/A', $this->line, $matches, 0, $pos)) {
						// only offer to stream the value of a FETCH attribute, not a string in an envelope that
						// follows a header value like "BODY[2]"
						$attribute = count($stack) === 1 ? end($tokens) : null;
						$tokens[] = $this->readLiteral((int) $matches[1], is_string($attribute) ? $attribute : null);
						// the response goes on after the literal
						$this->nextLine();
						$pos = 0;
						$afterLiteral = true;
						continue 2;
					}
					$tokens[] = $this->parseAtom($pos, $code);
					break;

				default:
					$tokens[] = $this->parseAtom($pos, $code);
			}
			$afterLiteral = false;
		}
	}

	/**
	 * Parse an atom, a number or NIL
	 *
	 * A section in brackets belongs to the atom, with any spaces or lists in it: BODY[HEADER.FIELDS (FROM TO)]<0>.
	 *
	 * @param int $pos The start, which is moved to the end
	 * @return string|null Null for NIL
	 * @throws ParseException
	 */
	private function parseAtom(int &$pos, bool $code): ?string
	{
		$start = $pos;
		while (true) {
			$pos += strcspn($this->line, $code ? " ()[]" : " ()[", $pos);
			if ($pos >= $this->length || $this->line[$pos] !== '[') {
				break;
			}
			$end = strpos($this->line, ']', $pos);
			if ($end === false) {
				throw new ParseException("\"[\" without \"]\": " . $this->line);
			}
			$pos = $end + 1;
		}
		if ($pos === $start) {
			// a "]" outside a response code
			$pos++;
		}
		$atom = substr($this->line, $start, $pos - $start);
		return strcasecmp($atom, 'NIL') === 0 ? null : $atom;
	}

	/**
	 * Parse a quoted string. Only \\ and \" are escapes; another backslash is kept.
	 *
	 * @param int $pos The position of the opening quote, which is moved after the closing quote
	 * @throws ParseException
	 */
	private function parseQuoted(int &$pos): string
	{
		$pos++;
		$value = '';
		while (true) {
			$n = strcspn($this->line, "\"\\", $pos);
			$value .= substr($this->line, $pos, $n);
			$pos += $n;
			if ($pos >= $this->length) {
				throw new ParseException("Quoted string without closing quote: " . $this->line);
			}
			if ($this->line[$pos] === '"') {
				$pos++;
				return $value;
			}
			$next = $this->line[$pos + 1] ?? '';
			if ($next === '"' || $next === '\\') {
				$value .= $next;
				$pos += 2;
			} else {
				$value .= '\\';
				$pos++;
			}
		}
	}

	/**
	 * Read the data of a literal
	 *
	 * @param string|null $attribute The FETCH attribute of the literal, or null when it may not be streamed
	 * @throws ConnectionLostException|TimeLimitException
	 */
	private function readLiteral(int $size, ?string $attribute): string|StreamedLiteral
	{
		$sink = isset($attribute, $this->literalHandler) ? ($this->literalHandler)($size, $attribute) : null;
		$data = '';
		$left = $size;
		while ($left > 0) {
			$chunk = $this->reader->read(min($left, 65536));
			if ($chunk === false || $chunk === '') {
				$this->reader->close();
				throw new ConnectionLostException("The connection broke off after " . ($size - $left) . " of " . $size . " bytes of a literal");
			}
			$left -= strlen($chunk);
			if (isset($sink)) {
				$sink($chunk);
			} else {
				$data .= $chunk;
			}
		}
		return isset($sink) ? new StreamedLiteral($size) : $data;
	}

	/**
	 * Read the next line into $this->line, without its line ending
	 *
	 * @throws ConnectionLostException|TimeLimitException
	 */
	private function nextLine(): void
	{
		$line = $this->reader->readLine();
		if ($line === false || $line === '') {
			$this->reader->close();
			throw new ConnectionLostException("The connection to the server broke off");
		}
		if (!str_ends_with($line, "\n")) {
			$this->reader->close();
			throw new ConnectionLostException("The connection broke off in the middle of a line: " . $line);
		}
		$this->line = substr($line, 0, str_ends_with($line, "\r\n") ? -2 : -1);
		$this->length = strlen($this->line);
	}
}
