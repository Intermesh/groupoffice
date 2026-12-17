<?php

namespace go\core\imap;

use Exception;

/**
 * What is needed to connect and log in to an IMAP server
 *
 * Build it from the settings of an account, like {@see \go\modules\community\email\model\EmailAccount::getImapConnectionSettings()},
 * and use {@see connect()} for a logged in {@see Connection}.
 *
 * The password or access token is left out of var_dump() and print_r(), so it doesn't end up in a log.
 */
final class ConnectionSettings
{
	/**
	 * Log in with LOGIN and a password
	 */
	const AUTH_PLAIN = 'plain';

	/**
	 * Log in with AUTHENTICATE XOAUTH2 and an OAuth 2.0 access token, as Gmail and Microsoft 365 need
	 */
	const AUTH_XOAUTH2 = 'xoauth2';

	/**
	 * @param string $host eg. imap.example.com
	 * @param int $port eg. 143 or 993
	 * @param bool $ssl Connect with SSL/TLS right away, usually on port 993
	 * @param bool $startTls Use STARTTLS after connecting, usually on port 143
	 * @param bool $ignoreInvalidCertificates Accept self signed and other invalid certificates
	 * @param string $username
	 * @param string $authMethod {@see AUTH_PLAIN} or {@see AUTH_XOAUTH2}
	 * @param string $secret The password, or the access token for {@see AUTH_XOAUTH2}
	 */
	public function __construct(
		public readonly string $host,
		public readonly int $port,
		public readonly bool $ssl,
		public readonly bool $startTls,
		public readonly bool $ignoreInvalidCertificates,
		public readonly string $username,
		public readonly string $authMethod,
		#[\SensitiveParameter] private readonly string $secret
	)
	{
		if ($authMethod !== self::AUTH_PLAIN && $authMethod !== self::AUTH_XOAUTH2) {
			throw new \InvalidArgumentException("Unknown IMAP authentication method " . $authMethod);
		}
	}

	/**
	 * The password, or the access token for {@see AUTH_XOAUTH2}
	 */
	public function getSecret(): string
	{
		return $this->secret;
	}

	public function __debugInfo(): array
	{
		return [
			'host' => $this->host,
			'port' => $this->port,
			'ssl' => $this->ssl,
			'startTls' => $this->startTls,
			'ignoreInvalidCertificates' => $this->ignoreInvalidCertificates,
			'username' => $this->username,
			'authMethod' => $this->authMethod,
			'secret' => '***'
		];
	}

	/**
	 * Connect and log in
	 *
	 * @param int $timeout Seconds to wait for the connection
	 * @return Connection A logged in connection
	 * @throws LoginRefusedException When the server refuses the login
	 * @throws NoResponseException When the server doesn't answer the login
	 * @throws Exception When the server can't be reached or STARTTLS fails
	 */
	public function connect(int $timeout = 25): Connection
	{
		$connection = new Connection();
		if (!$connection->connect($this->host, $this->port, $this->ssl, $timeout, $this->ignoreInvalidCertificates)) {
			throw new Exception("Could not connect to IMAP server " . $this->host . ":" . $this->port . ". " . $connection->connectError);
		}

		try {
			if ($this->startTls && !$connection->startTLS()) {
				throw new Exception("Failed to enable TLS on IMAP server " . $this->host);
			}

			$authenticated = $this->authMethod === self::AUTH_XOAUTH2
				? $connection->authenticateXOAuth2($this->username, $this->secret)
				: $connection->authenticate($this->username, $this->secret);

			if (!$authenticated) {
				throw new LoginRefusedException("Authentication failed for user " . $this->username . " on IMAP server " . $this->host . ": " . $connection->getLoginError(), $connection->getLoginErrorCode());
			}
		} catch (\Throwable $e) {
			$connection->close();
			throw $e;
		}

		return $connection;
	}
}
