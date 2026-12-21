<?php

namespace go\core\sieve;

/**
 * The ManageSieve server answered NO or BYE to a command, see {@see Connection}
 */
class SieveException extends \Exception
{
	/**
	 * @param string $message The text of the server, eg. "line 3: unknown command 'fileinot'"
	 * @param string|null $responseCode The response code (RFC 5804, section 1.3) in capitals, eg. "NONEXISTENT" or
	 *   "QUOTA/MAXSIZE", or null when the server gave none
	 */
	public function __construct(string $message, public readonly ?string $responseCode = null)
	{
		parent::__construct($message);
	}

	/**
	 * Whether the response code is the given one or one below it: "QUOTA" matches "QUOTA/MAXSIZE"
	 */
	public function hasCode(string $code): bool
	{
		return isset($this->responseCode) && ($this->responseCode === $code || str_starts_with($this->responseCode, $code . '/'));
	}
}
