<?php

namespace go\core\mail;

use go\core\imap\Connection;

/**
 * Checks the IMAP and SMTP settings of an e-mail account by connecting and logging in
 *
 * The encryption is "ssl", "tls" for STARTTLS, or "" for none, as in an e-mail account. Certificates must be valid
 * unless invalid ones are accepted, like in the account.
 *
 * The result has a status: "ok", "refused" when the server refused the login, or "failed" when the server couldn't be
 * reached or doesn't offer the encryption; and the reason in "error".
 */
class LoginCheck
{
	/**
	 * Connect to an IMAP server
	 *
	 * @return Connection|string The connection, or why it failed
	 */
	public static function connectImap(string $host, int $port, string $encryption, bool $ignoreInvalidCertificates = false, int $timeout = 10): Connection|string
	{
		$connection = new Connection();
		try {
			if (!$connection->connect($host, $port, $encryption === 'ssl', $timeout, $ignoreInvalidCertificates)) {
				return $connection->connectError ?: "Could not connect";
			}
			if ($encryption === 'tls' && (!$connection->hasCapability('STARTTLS') || !$connection->startTLS())) {
				$connection->disconnect();
				return "The server doesn't offer STARTTLS";
			}
		} catch (\Throwable $e) {
			return $e->getMessage();
		}
		return $connection;
	}

	/**
	 * Log in to an IMAP server
	 *
	 * @param string[] $usernames User names to try in this order, until the server accepts one
	 * @return array{status: string, error: string|null, username: string|null} The user name that was accepted
	 */
	public static function imap(string $host, int $port, string $encryption, bool $ignoreInvalidCertificates, array $usernames, #[\SensitiveParameter] string $password, int $timeout = 10): array
	{
		$connection = self::connectImap($host, $port, $encryption, $ignoreInvalidCertificates, $timeout);
		if (is_string($connection)) {
			return ['status' => 'failed', 'error' => $connection, 'username' => null];
		}
		$result = ['status' => 'refused', 'error' => null, 'username' => null];
		try {
			foreach (array_unique($usernames) as $username) {
				if ($connection->authenticate($username, $password)) {
					return ['status' => 'ok', 'error' => null, 'username' => $username];
				}
				$result['error'] = $connection->getLoginError();
				if (!$connection->isConnected()) {
					break;
				}
			}
		} catch (\Throwable $e) {
			return ['status' => 'failed', 'error' => $e->getMessage(), 'username' => null];
		} finally {
			try {
				$connection->disconnect();
			} catch (\Throwable) {
			}
		}
		return $result;
	}

	/**
	 * Connect to an SMTP server and greet it
	 *
	 * @return PHPMailerSMTP|string The connection, or why it failed
	 */
	public static function connectSmtp(string $host, int $port, string $encryption, bool $ignoreInvalidCertificates = false, int $timeout = 10): PHPMailerSMTP|string
	{
		$smtp = new PHPMailerSMTP();
		$smtp->Timeout = $timeout;
		$options = $ignoreInvalidCertificates ? ['ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true]] : [];
		$helo = gethostname() ?: 'localhost';
		try {
			if (!$smtp->connect(($encryption === 'ssl' ? 'ssl://' : '') . $host, $port, $timeout, $options) || !$smtp->hello($helo)) {
				$error = $smtp->getError()['error'] ?? '';
				$smtp->close();
				return $error ?: "Could not connect";
			}
			if ($encryption === 'tls' && (!$smtp->getServerExt('STARTTLS') || !$smtp->startTLS() || !$smtp->hello($helo))) {
				$smtp->close();
				return "The server doesn't offer STARTTLS";
			}
		} catch (\Throwable $e) {
			$smtp->close();
			return $e->getMessage();
		}
		return $smtp;
	}

	/**
	 * Log in to an SMTP server, or only connect when it needs no login
	 *
	 * @param string|null $username Null to send without a login
	 * @return array{status: string, error: string|null}
	 */
	public static function smtp(string $host, int $port, string $encryption, bool $ignoreInvalidCertificates, ?string $username, #[\SensitiveParameter] ?string $password, int $timeout = 10): array
	{
		$smtp = self::connectSmtp($host, $port, $encryption, $ignoreInvalidCertificates, $timeout);
		if (is_string($smtp)) {
			return ['status' => 'failed', 'error' => $smtp];
		}
		try {
			if (!isset($username) || $username === '') {
				return ['status' => 'ok', 'error' => null];
			}
			if ($smtp->authenticate($username, (string) $password)) {
				return ['status' => 'ok', 'error' => null];
			}
			return ['status' => 'refused', 'error' => $smtp->getError()['error'] ?: null];
		} catch (\Throwable $e) {
			// eg. the server offers no authentication, see PHPMailerSMTP::authenticate()
			return ['status' => 'refused', 'error' => $e->getMessage()];
		} finally {
			$smtp->quit();
		}
	}
}
