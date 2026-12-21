<?php

namespace go\core\imap;

/**
 * The SASL messages of a login, for the IMAP and ManageSieve clients
 *
 * The messages are not encoded: the protocols send them as base64.
 *
 * ```
 * $message = Sasl::xoauth2('john@example.com', $accessToken);
 * $connection->send('AUTHENTICATE XOAUTH2 ' . base64_encode($message));
 * ```
 */
final class Sasl
{
	/**
	 * The message of PLAIN (RFC 4616), without an authorization identity
	 *
	 * @throws \InvalidArgumentException When the username or password contains a NUL byte, which separates the fields
	 * @link https://www.rfc-editor.org/rfc/rfc4616.html
	 */
	public static function plain(string $username, #[\SensitiveParameter] string $password): string
	{
		if (str_contains($username . $password, "\0")) {
			throw new \InvalidArgumentException("The username or password contains a NUL byte");
		}
		return "\0" . $username . "\0" . $password;
	}

	/**
	 * The message of XOAUTH2, with an OAuth 2.0 access token, as Gmail and Microsoft 365 need
	 *
	 * @throws \InvalidArgumentException When the username or token contains control characters: \x01 separates the
	 *   fields, and the line breaks would be hidden from checks by base64
	 * @link https://developers.google.com/gmail/imap/xoauth2-protocol
	 */
	public static function xoauth2(string $username, #[\SensitiveParameter] string $accessToken): string
	{
		if (strpbrk($username . $accessToken, "\x01\r\n\0") !== false) {
			throw new \InvalidArgumentException("The username or token contains control characters");
		}
		return "user=" . $username . "\x01auth=Bearer " . $accessToken . "\x01\x01";
	}

	/**
	 * The text of a challenge of the server, for the log
	 *
	 * A refused XOAUTH2 login has the error in it, eg. {"status":"400","schemes":"Bearer","scope":"https://mail.google.com/"}
	 *
	 * @param string $challenge The challenge as the server sent it, in base64
	 */
	public static function decodeChallenge(string $challenge): string
	{
		$decoded = base64_decode($challenge, true);
		return $decoded === false || $decoded === '' ? $challenge : $decoded;
	}
}
