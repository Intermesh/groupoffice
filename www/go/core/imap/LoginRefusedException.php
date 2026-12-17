<?php

namespace go\core\imap;

use Exception;

/**
 * The IMAP server refused the login, see {@see ConnectionSettings::connect()}
 *
 * Unlike a {@see NoResponseException}, the server answered: usually the password or access token is wrong. Trying
 * again with the same credentials fails again, and many servers block the address after a few attempts.
 */
class LoginRefusedException extends Exception
{
	/**
	 * @param string $message
	 * @param string|null $responseCode The response code of the server (RFC 5530), eg. "AUTHENTICATIONFAILED", or null
	 *   when it gave none
	 */
	public function __construct(string $message, public readonly ?string $responseCode = null)
	{
		parent::__construct($message);
	}

	/**
	 * Whether the server says the login may succeed later with the same credentials: [UNAVAILABLE] (RFC 5530)
	 */
	public function isTemporary(): bool
	{
		return $this->responseCode === 'UNAVAILABLE';
	}
}
