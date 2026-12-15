<?php

namespace go\core\imap;

/**
 * The source of the bytes that {@see Tokenizer} reads
 */
interface Reader
{
	/**
	 * Read up to and including the next line feed
	 *
	 * @return string|false The line, without a line feed when the stream ended before it, or false at the end
	 * @throws ConnectionLostException|TimeLimitException
	 */
	public function readLine(): string|false;

	/**
	 * Read at most $length bytes
	 *
	 * @return string|false Fewer bytes when there are no more yet, or an empty string or false at the end
	 * @throws ConnectionLostException|TimeLimitException
	 */
	public function read(int $length): string|false;

	/**
	 * Stop reading, because what follows can't be understood anymore
	 */
	public function close(): void;
}
