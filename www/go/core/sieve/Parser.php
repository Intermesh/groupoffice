<?php

namespace go\core\sieve;

/**
 * Reads the text of a Sieve script (RFC 5228) into its commands, without knowing what they mean
 *
 * The result is a list of the top level comments and commands, in their order:
 *
 * ```
 * ['comment' => '# rule:[Spam]', 'start' => 40, 'end' => 53]
 * ['name' => 'if', 'args' => [], 'tests' => [['name' => 'header', 'args' => [...], 'tests' => []]],
 *   'block' => [...commands], 'start' => 54, 'end' => 120, 'comments' => 0]
 * ```
 *
 * An argument is ['tag' => 'contains'], ['number' => '10K'] or ['strings' => ['Subject'], 'list' => false]. Names
 * and tags are in lower case, as Sieve doesn't distinguish case in them. "start" and "end" are byte offsets in the
 * text, and "comments" counts the comments inside a command.
 *
 * @phpstan-type Argument array{tag?: string, number?: string, strings?: string[], list?: bool}
 * @phpstan-type Test array{name: string, args: list<Argument>, tests: list<array>}
 * @phpstan-type Command array{name: string, args: list<Argument>, tests: list<Test>, block: list<array>|null, start: int, end: int, comments: int}
 * @phpstan-type Comment array{comment: string, start: int, end: int}
 */
final class Parser
{
	/**
	 * @var list<array{type: string, value: string|string[], start: int, end: int}>
	 */
	private array $tokens = [];

	private int $position = 0;

	private int $comments = 0;

	private function __construct(private readonly string $text)
	{
	}

	/**
	 * Read a script
	 *
	 * @return list<array> The top level comments and commands, see the class
	 * @throws \UnexpectedValueException When the text isn't valid Sieve syntax
	 */
	public static function parse(string $text): array
	{
		$parser = new self($text);
		$parser->tokens = $parser->tokenize();
		$items = [];
		while ($parser->position < count($parser->tokens)) {
			$token = $parser->tokens[$parser->position];
			if ($token['type'] === 'comment') {
				$items[] = ['comment' => $token['value'], 'start' => $token['start'], 'end' => $token['end']];
				$parser->position++;
				continue;
			}
			$items[] = $parser->command();
		}
		return $items;
	}

	/**
	 * Split the text in tokens
	 *
	 * @return list<array{type: string, value: string|string[], start: int, end: int}>
	 * @throws \UnexpectedValueException
	 */
	private function tokenize(): array
	{
		$text = $this->text;
		$length = strlen($text);
		$tokens = [];
		$i = 0;
		while ($i < $length) {
			$char = $text[$i];
			$start = $i;
			if ($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") {
				$i++;
				continue;
			}
			if ($char === '#') {
				$end = strpos($text, "\n", $i);
				$end = $end === false ? $length : $end;
				$tokens[] = ['type' => 'comment', 'value' => rtrim(substr($text, $i, $end - $i), "\r"), 'start' => $start, 'end' => $end];
				$i = $end;
				continue;
			}
			if ($char === '/' && ($text[$i + 1] ?? '') === '*') {
				$end = strpos($text, '*/', $i + 2);
				if ($end === false) {
					throw self::error("Unterminated comment", $i);
				}
				$i = $end + 2;
				$tokens[] = ['type' => 'comment', 'value' => substr($text, $start, $i - $start), 'start' => $start, 'end' => $i];
				continue;
			}
			if (str_contains('[](){},;', $char)) {
				$tokens[] = ['type' => 'special', 'value' => $char, 'start' => $start, 'end' => ++$i];
				continue;
			}
			if ($char === '"') {
				$value = '';
				for ($i++; ; $i++) {
					if ($i >= $length) {
						throw self::error("Unterminated string", $start);
					}
					if ($text[$i] === '"') {
						break;
					}
					if ($text[$i] === '\\') {
						// an escaped character stands for itself (RFC 5228, section 2.4.2)
						$i++;
						if ($i >= $length) {
							throw self::error("Unterminated string", $start);
						}
					}
					$value .= $text[$i];
				}
				$tokens[] = ['type' => 'string', 'value' => $value, 'start' => $start, 'end' => ++$i];
				continue;
			}
			if (preg_match('/\G(:?)([a-z_][a-z0-9_]*)/Ai', $text, $m, 0, $i)) {
				$i += strlen($m[0]);
				if ($m[1] === '' && strtolower($m[2]) === 'text' && ($text[$i] ?? '') === ':') {
					[$value, $i] = $this->multiLine($i + 1, $start);
					$tokens[] = ['type' => 'string', 'value' => $value, 'start' => $start, 'end' => $i];
					continue;
				}
				$tokens[] = ['type' => $m[1] === ':' ? 'tag' : 'identifier', 'value' => strtolower($m[2]), 'start' => $start, 'end' => $i];
				continue;
			}
			if (preg_match('/\G[0-9]+[KMG]?/Ai', $text, $m, 0, $i)) {
				$i += strlen($m[0]);
				$tokens[] = ['type' => 'number', 'value' => strtoupper($m[0]), 'start' => $start, 'end' => $i];
				continue;
			}
			throw self::error("Unexpected character", $i);
		}
		return $tokens;
	}

	/**
	 * Read a multi-line string, after "text:"
	 *
	 * @return array{string, int} The value, with LF line breaks including the one of its last line, and the offset
	 *   after the "."
	 * @throws \UnexpectedValueException
	 */
	private function multiLine(int $i, int $start): array
	{
		// spaces and a comment may follow "text:" on its line
		if (!preg_match('/\G[ \t]*(#[^\r\n]*)?\r?\n/A', $this->text, $m, 0, $i)) {
			throw self::error("A multi-line string must start on a new line", $start);
		}
		$i += strlen($m[0]);
		$lines = [];
		while (true) {
			$end = strpos($this->text, "\n", $i);
			if ($end === false) {
				throw self::error("Unterminated multi-line string", $start);
			}
			$line = substr($this->text, $i, $end - $i + 1);
			$i = $end + 1;
			if (rtrim($line, "\r\n") === '.') {
				break;
			}
			// dot-stuffing; the line breaks become LF, also in a script with CRLF
			$lines[] = rtrim(str_starts_with($line, '..') ? substr($line, 1) : $line, "\r\n") . "\n";
		}
		return [implode('', $lines), $i];
	}

	/**
	 * command = identifier arguments (";" / block)
	 *
	 * @return array{name: string, args: list<array>, tests: list<array>, block: list<array>|null, start: int, end: int, comments: int}
	 * @throws \UnexpectedValueException
	 */
	private function command(): array
	{
		$comments = $this->comments;
		$name = $this->expect('identifier');
		[$args, $tests] = $this->arguments();
		$block = null;
		if ($this->is('special', '{')) {
			$this->next();
			$block = [];
			while (!$this->is('special', '}')) {
				if ($this->peek() === null) {
					throw self::error("Missing }", strlen($this->text));
				}
				$block[] = $this->command();
			}
			$end = $this->next();
		} else {
			$end = $this->expect('special', ';');
		}
		return [
			'name' => $name['value'],
			'args' => $args,
			'tests' => $tests,
			'block' => $block,
			'start' => $name['start'],
			'end' => $end['end'],
			'comments' => $this->comments - $comments,
		];
	}

	/**
	 * arguments = *argument [ test / test-list ]
	 *
	 * @return array{list<array>, list<array>}
	 * @throws \UnexpectedValueException
	 */
	private function arguments(): array
	{
		$args = [];
		while (($token = $this->peek()) !== null) {
			if ($token['type'] === 'tag') {
				$args[] = ['tag' => $this->next()['value']];
			} elseif ($token['type'] === 'number') {
				$args[] = ['number' => $this->next()['value']];
			} elseif ($token['type'] === 'string') {
				$args[] = ['strings' => [$this->next()['value']], 'list' => false];
			} elseif ($this->is('special', '[')) {
				$args[] = ['strings' => $this->stringList(), 'list' => true];
			} else {
				break;
			}
		}

		$tests = [];
		if ($this->is('identifier')) {
			$tests[] = $this->test();
		} elseif ($this->is('special', '(')) {
			$this->next();
			$tests[] = $this->test();
			while ($this->is('special', ',')) {
				$this->next();
				$tests[] = $this->test();
			}
			$this->expect('special', ')');
		}
		return [$args, $tests];
	}

	/**
	 * test = identifier arguments
	 *
	 * @return array{name: string, args: list<array>, tests: list<array>}
	 * @throws \UnexpectedValueException
	 */
	private function test(): array
	{
		$name = $this->expect('identifier');
		[$args, $tests] = $this->arguments();
		return ['name' => $name['value'], 'args' => $args, 'tests' => $tests];
	}

	/**
	 * string-list = "[" string *("," string) "]"
	 *
	 * @return string[]
	 * @throws \UnexpectedValueException
	 */
	private function stringList(): array
	{
		$this->expect('special', '[');
		$strings = [$this->expect('string')['value']];
		while ($this->is('special', ',')) {
			$this->next();
			$strings[] = $this->expect('string')['value'];
		}
		$this->expect('special', ']');
		return $strings;
	}

	/**
	 * The next token that isn't a comment, without taking it
	 *
	 * @return array{type: string, value: string|string[], start: int, end: int}|null
	 */
	private function peek(): ?array
	{
		while (isset($this->tokens[$this->position]) && $this->tokens[$this->position]['type'] === 'comment') {
			$this->comments++;
			$this->position++;
		}
		return $this->tokens[$this->position] ?? null;
	}

	/**
	 * @return array{type: string, value: string|string[], start: int, end: int}
	 * @throws \UnexpectedValueException
	 */
	private function next(): array
	{
		$token = $this->peek();
		if ($token === null) {
			throw self::error("Unexpected end of the script", strlen($this->text));
		}
		$this->position++;
		return $token;
	}

	private function is(string $type, ?string $value = null): bool
	{
		$token = $this->peek();
		return $token !== null && $token['type'] === $type && ($value === null || $token['value'] === $value);
	}

	/**
	 * @return array{type: string, value: string|string[], start: int, end: int}
	 * @throws \UnexpectedValueException
	 */
	private function expect(string $type, ?string $value = null): array
	{
		$token = $this->peek();
		if ($token === null || $token['type'] !== $type || ($value !== null && $token['value'] !== $value)) {
			throw self::error("Expected " . ($value ?? $type), $token['start'] ?? strlen($this->text));
		}
		$this->position++;
		return $token;
	}

	private static function error(string $message, int $offset): \UnexpectedValueException
	{
		return new \UnexpectedValueException($message . " at offset " . $offset);
	}
}
