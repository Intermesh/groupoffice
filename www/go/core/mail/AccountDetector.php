<?php

namespace go\core\mail;

use go\core\http\Client;
use go\core\imap\Connection;

/**
 * Finds the IMAP and SMTP settings of an e-mail address, so a user only has to enter the address and password
 *
 * It tries, in this order, like Thunderbird:
 *
 * 1. The autoconfig file of the domain: https://autoconfig.<domain>/mail/config-v1.1.xml and
 *    https://<domain>/.well-known/autoconfig/mail/config-v1.1.xml. GroupOffice serves it with the autoconfig module.
 * 2. The SRV records of RFC 6186 and RFC 8314: _imaps._tcp, _imap._tcp, _submissions._tcp and _submission._tcp.
 * 3. A guess: imap.<domain>, mail.<domain>, the domain and its MX hosts, on port 993 with SSL and 143 with STARTTLS.
 *    SMTP on smtp.<domain>, mail.<domain> and the IMAP host, on port 465 with SSL and 587 with STARTTLS.
 *
 * Only encrypted connections are found. Thunderbird's ISPDB isn't asked, because it would tell a third party the domain
 * of the user. Autoconfig files are only read over HTTPS, so nobody on the way can send the password elsewhere.
 *
 * With a password it logs in to the IMAP and SMTP server, to check the settings and to find the user name: the
 * address or its part before the @. The servers are those the DNS of the domain names, like the host of an account
 * that someone enters, so call it only for users who may change the server settings of accounts.
 *
 * @link https://wiki.mozilla.org/Thunderbird:Autoconfiguration:ConfigFileFormat
 * @link https://www.rfc-editor.org/rfc/rfc6186
 * @link https://www.rfc-editor.org/rfc/rfc8314#section-5.1
 */
class AccountDetector
{
	/**
	 * Seconds to wait for a server or web server
	 */
	public int $timeout = 5;

	private string $localPart;

	private string $domain;

	/**
	 * @param string $email The e-mail address
	 * @throws \InvalidArgumentException When it isn't a valid address
	 */
	public function __construct(private readonly string $email)
	{
		if (!Util::validateEmail($email)) {
			throw new \InvalidArgumentException("Invalid e-mail address");
		}
		$at = strrpos($email, '@');
		$this->localPart = substr($email, 0, $at);
		$this->domain = strtolower(substr($email, $at + 1));
	}

	/**
	 * Find the settings
	 *
	 * @param string|null $password Log in with it to check the settings. Without it the user name is the address.
	 * @return array{
	 *     source: string,
	 *     host: string, port: int, imapEncryption: string, username: string,
	 *     smtpHost: string|null, smtpPort: int|null, smtpEncryption: string|null, smtpUsername: string|null,
	 *     imapLogin: string|null, imapError: string|null, smtpLogin: string|null, smtpError: string|null
	 *   }|null Null when no IMAP server was found. The source is "autoconfig", "dns" or "guess". The encryption is "ssl"
	 *   or "tls" for STARTTLS. A null smtpUsername means sending without a login. imapLogin and smtpLogin are "ok",
	 *   "refused", "failed" when the server couldn't be reached, or null when no login was tried.
	 */
	public function detect(#[\SensitiveParameter] ?string $password = null): ?array
	{
		$found = $this->fromAutoconfig() ?? $this->fromSrv() ?? $this->guess();
		if (!isset($found)) {
			return null;
		}

		$result = $found + ['imapLogin' => null, 'imapError' => null, 'smtpLogin' => null, 'smtpError' => null];

		if (isset($password) && $password !== '') {
			$this->checkImap($result, $password);
			if (isset($result['smtpHost'])) {
				$this->checkSmtp($result, $password);
			}
		}

		return $result;
	}

	/**
	 * The settings from the autoconfig file of the domain
	 */
	private function fromAutoconfig(): ?array
	{
		$query = '?emailaddress=' . rawurlencode($this->email);
		foreach ([
			'https://autoconfig.' . $this->domain . '/mail/config-v1.1.xml' . $query,
			'https://' . $this->domain . '/.well-known/autoconfig/mail/config-v1.1.xml' . $query
		] as $url) {
			$xml = $this->fetch($url);
			if (isset($xml) && ($settings = self::parseAutoconfig($xml, $this->email))) {
				return ['source' => 'autoconfig'] + $settings;
			}
		}
		return null;
	}

	/**
	 * Get a URL
	 *
	 * @return string|null The body, or null when the request failed or didn't return 200
	 */
	protected function fetch(string $url): ?string
	{
		try {
			$client = new Client();
			$client->maxResponseSize = 256 * 1024;
			$client->setOption(CURLOPT_CONNECTTIMEOUT, $this->timeout);
			$client->setOption(CURLOPT_TIMEOUT, $this->timeout * 2);
			// only HTTPS, also after a redirect
			$client->setOption(CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
			$client->setOption(CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
			$response = $client->get($url);
			$client->close();
			return $response['status'] == 200 ? (string) $response['body'] : null;
		} catch (\Throwable $e) {
			go()->debug("Autoconfig " . $url . " failed: " . $e->getMessage());
			return null;
		}
	}

	/**
	 * Read the IMAP and SMTP server from an autoconfig file
	 *
	 * Only servers with SSL or STARTTLS count. The first IMAP server that logs in with a password is used, or else the
	 * first one, eg. one with OAuth 2.0. The placeholders %EMAILADDRESS%, %EMAILLOCALPART% and %EMAILDOMAIN% are
	 * replaced.
	 *
	 * @return array{host: string, port: int, imapEncryption: string, username: string, smtpHost: string|null,
	 *   smtpPort: int|null, smtpEncryption: string|null, smtpUsername: string|null}|null Null without an IMAP server
	 */
	public static function parseAutoconfig(string $xml, string $email): ?array
	{
		$previous = libxml_use_internal_errors(true);
		try {
			$doc = simplexml_load_string($xml, \SimpleXMLElement::class, LIBXML_NONET);
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
		if ($doc === false || !isset($doc->emailProvider)) {
			return null;
		}

		$at = strrpos($email, '@');
		$replace = [
			'%EMAILADDRESS%' => $email,
			'%EMAILLOCALPART%' => substr($email, 0, $at),
			'%EMAILDOMAIN%' => substr($email, $at + 1)
		];

		$imap = self::pickServer($doc->emailProvider->incomingServer, 'imap', $replace);
		if (!isset($imap)) {
			return null;
		}
		$smtp = self::pickServer($doc->emailProvider->outgoingServer, 'smtp', $replace);

		return [
			'host' => $imap['host'],
			'port' => $imap['port'],
			'imapEncryption' => $imap['encryption'],
			'username' => $imap['username'] ?? $email,
			'smtpHost' => $smtp['host'] ?? null,
			'smtpPort' => $smtp['port'] ?? null,
			'smtpEncryption' => $smtp['encryption'] ?? null,
			// no authentication: send without a login
			'smtpUsername' => isset($smtp) && !$smtp['noAuth'] ? ($smtp['username'] ?? $email) : null
		];
	}

	/**
	 * @return array{host: string, port: int, encryption: string, username: string|null, noAuth: bool}|null
	 */
	private static function pickServer(?\SimpleXMLElement $servers, string $type, array $replace): ?array
	{
		$first = null;
		foreach ($servers ?? [] as $server) {
			if (strtolower((string) $server['type']) !== $type) {
				continue;
			}
			$encryption = match (strtoupper(trim((string) $server->socketType))) {
				'SSL' => 'ssl',
				'STARTTLS' => 'tls',
				default => null
			};
			$host = strtolower(strtr(trim((string) $server->hostname), $replace));
			$port = (int) $server->port;
			if (!isset($encryption) || !self::isHostName($host) || $port < 1 || $port > 65535) {
				continue;
			}

			$methods = [];
			foreach ($server->authentication as $authentication) {
				$methods[] = strtolower(trim((string) $authentication));
			}
			$username = trim((string) $server->username);
			$candidate = [
				'host' => $host,
				'port' => $port,
				'encryption' => $encryption,
				'username' => $username === '' ? null : strtr($username, $replace),
				'noAuth' => $methods === ['none']
			];
			if (empty($methods) || array_intersect($methods, ['password-cleartext', 'plain', 'none'])) {
				return $candidate;
			}
			$first ??= $candidate;
		}
		return $first;
	}

	private static function isHostName(string $host): bool
	{
		return $host !== '' && filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
	}

	/**
	 * The settings from the SRV records of the domain. A target "." means the service isn't offered.
	 */
	private function fromSrv(): ?array
	{
		$imaps = $this->srv('_imaps._tcp.' . $this->domain);
		$imap = isset($imaps) ? null : $this->srv('_imap._tcp.' . $this->domain);
		if (!isset($imaps) && !isset($imap)) {
			return null;
		}
		$submissions = $this->srv('_submissions._tcp.' . $this->domain);
		$submission = isset($submissions) ? null : $this->srv('_submission._tcp.' . $this->domain);

		$smtp = $submissions ?? $submission;
		return [
			'source' => 'dns',
			'host' => ($imaps ?? $imap)['host'],
			'port' => ($imaps ?? $imap)['port'],
			// an IMAP server without SSL is used with STARTTLS (RFC 6186)
			'imapEncryption' => isset($imaps) ? 'ssl' : 'tls',
			'username' => $this->email,
			'smtpHost' => $smtp['host'] ?? null,
			'smtpPort' => $smtp['port'] ?? null,
			'smtpEncryption' => isset($smtp) ? (isset($submissions) ? 'ssl' : 'tls') : null,
			'smtpUsername' => isset($smtp) ? $this->email : null
		];
	}

	/**
	 * The SRV record with the lowest priority and the highest weight
	 *
	 * @return array{host: string, port: int}|null Null when there's none or it says the service isn't offered
	 */
	private function srv(string $name): ?array
	{
		$records = $this->dnsRecords($name, DNS_SRV);
		usort($records, fn($a, $b) => [$a['pri'] ?? 0, -($a['weight'] ?? 0)] <=> [$b['pri'] ?? 0, -($b['weight'] ?? 0)]);
		foreach ($records as $record) {
			$host = strtolower(rtrim((string) ($record['target'] ?? ''), '.'));
			$port = (int) ($record['port'] ?? 0);
			// "." is no service, RFC 2782
			if ($host === '' || $port === 0) {
				return null;
			}
			if (self::isHostName($host)) {
				return ['host' => $host, 'port' => $port];
			}
		}
		return null;
	}

	/**
	 * Look up DNS records
	 *
	 * @return array[] As dns_get_record() returns them, or empty when there are none
	 */
	protected function dnsRecords(string $name, int $type): array
	{
		$records = @dns_get_record($name, $type);
		return is_array($records) ? $records : [];
	}

	/**
	 * Whether the host name has an address
	 */
	protected function resolves(string $host): bool
	{
		return !empty($this->dnsRecords($host, DNS_A)) || !empty($this->dnsRecords($host, DNS_AAAA));
	}

	/**
	 * The servers that the common names of the domain point to
	 */
	private function guess(): ?array
	{
		$mx = [];
		foreach ($this->dnsRecords($this->domain, DNS_MX) as $record) {
			if (isset($record['target'])) {
				$mx[(int) ($record['pri'] ?? 0) . ' ' . $record['target']] = strtolower(rtrim($record['target'], '.'));
			}
		}
		ksort($mx, SORT_NATURAL);

		$imapHosts = array_unique(array_merge(['imap.' . $this->domain, 'mail.' . $this->domain, $this->domain], array_values($mx)));
		$imap = $this->findServer($imapHosts, [[993, 'ssl'], [143, 'tls']], fn($host, $port, $encryption) => $this->probeImap($host, $port, $encryption));
		if (!isset($imap)) {
			return null;
		}

		$smtpHosts = array_unique(['smtp.' . $this->domain, 'mail.' . $this->domain, $imap['host']]);
		$smtp = $this->findServer($smtpHosts, [[465, 'ssl'], [587, 'tls']], fn($host, $port, $encryption) => $this->probeSmtp($host, $port, $encryption));

		return [
			'source' => 'guess',
			'host' => $imap['host'],
			'port' => $imap['port'],
			'imapEncryption' => $imap['encryption'],
			'username' => $this->email,
			'smtpHost' => $smtp['host'] ?? null,
			'smtpPort' => $smtp['port'] ?? null,
			'smtpEncryption' => $smtp['encryption'] ?? null,
			'smtpUsername' => isset($smtp) ? $this->email : null
		];
	}

	/**
	 * @param string[] $hosts
	 * @param array{int, string}[] $ports
	 * @param \Closure(string, int, string): bool $probe
	 * @return array{host: string, port: int, encryption: string}|null
	 */
	private function findServer(array $hosts, array $ports, \Closure $probe): ?array
	{
		foreach ($hosts as $host) {
			if (!self::isHostName($host) || !$this->resolves($host)) {
				continue;
			}
			foreach ($ports as [$port, $encryption]) {
				if ($probe($host, $port, $encryption)) {
					return ['host' => $host, 'port' => $port, 'encryption' => $encryption];
				}
			}
		}
		return null;
	}

	/**
	 * Connect to an IMAP server with a valid certificate
	 *
	 * @return Connection|string The connection, or why it failed
	 */
	protected function connectImap(string $host, int $port, string $encryption): Connection|string
	{
		$connection = new Connection();
		if (!$connection->connect($host, $port, $encryption === 'ssl', $this->timeout)) {
			return (string) $connection->connectError;
		}
		if ($encryption === 'tls' && (!$connection->hasCapability('STARTTLS') || !$connection->startTLS())) {
			$connection->disconnect();
			return "The server doesn't offer STARTTLS";
		}
		return $connection;
	}

	/**
	 * Whether an IMAP server answers with encryption
	 */
	protected function probeImap(string $host, int $port, string $encryption): bool
	{
		try {
			$connection = $this->connectImap($host, $port, $encryption);
		} catch (\Throwable) {
			return false;
		}
		if (is_string($connection)) {
			return false;
		}
		$connection->disconnect();
		return true;
	}

	/**
	 * Log in to the IMAP server. When the server refuses the user name of the settings, the part of the address before
	 * the @ is tried, as some servers use that.
	 */
	private function checkImap(array &$result, #[\SensitiveParameter] string $password): void
	{
		$usernames = array_unique([$result['username'], $this->localPart]);
		try {
			$connection = $this->connectImap($result['host'], $result['port'], $result['imapEncryption']);
			if (is_string($connection)) {
				$result['imapLogin'] = 'failed';
				$result['imapError'] = $connection;
				return;
			}
			try {
				foreach ($usernames as $username) {
					if ($connection->authenticate($username, $password)) {
						$result['imapLogin'] = 'ok';
						$result['imapError'] = null;
						if ($result['smtpUsername'] === $result['username']) {
							$result['smtpUsername'] = $username;
						}
						$result['username'] = $username;
						return;
					}
					$result['imapLogin'] = 'refused';
					$result['imapError'] = $connection->getLoginError();
					if (!$connection->isConnected()) {
						return;
					}
				}
			} finally {
				$connection->disconnect();
			}
		} catch (\Throwable $e) {
			$result['imapLogin'] = 'failed';
			$result['imapError'] = $e->getMessage();
		}
	}

	/**
	 * Connect to an SMTP server with a valid certificate and greet it
	 *
	 * @return PHPMailerSMTP|string The connection, or why it failed
	 */
	protected function connectSmtp(string $host, int $port, string $encryption): PHPMailerSMTP|string
	{
		$smtp = new PHPMailerSMTP();
		$smtp->Timeout = $this->timeout;
		$helo = gethostname() ?: 'localhost';
		if (!$smtp->connect(($encryption === 'ssl' ? 'ssl://' : '') . $host, $port, $this->timeout) || !$smtp->hello($helo)) {
			$error = $smtp->getError()['error'] ?? '';
			$smtp->close();
			return $error ?: "Could not connect";
		}
		if ($encryption === 'tls' && (!$smtp->getServerExt('STARTTLS') || !$smtp->startTLS() || !$smtp->hello($helo))) {
			$smtp->close();
			return "The server doesn't offer STARTTLS";
		}
		return $smtp;
	}

	/**
	 * Whether an SMTP server answers with encryption
	 */
	protected function probeSmtp(string $host, int $port, string $encryption): bool
	{
		try {
			$smtp = $this->connectSmtp($host, $port, $encryption);
		} catch (\Throwable) {
			return false;
		}
		if (is_string($smtp)) {
			return false;
		}
		$smtp->quit();
		return true;
	}

	/**
	 * Log in to the SMTP server with its user name, or check that it accepts connections when it needs no login
	 */
	private function checkSmtp(array &$result, #[\SensitiveParameter] string $password): void
	{
		try {
			$smtp = $this->connectSmtp($result['smtpHost'], $result['smtpPort'], $result['smtpEncryption']);
			if (is_string($smtp)) {
				$result['smtpLogin'] = 'failed';
				$result['smtpError'] = $smtp;
				return;
			}
			try {
				if (!isset($result['smtpUsername'])) {
					return;
				}
				if ($smtp->authenticate($result['smtpUsername'], $password)) {
					$result['smtpLogin'] = 'ok';
				} else {
					$result['smtpLogin'] = 'refused';
					$result['smtpError'] = $smtp->getError()['error'] ?? null;
				}
			} finally {
				$smtp->quit();
			}
		} catch (\Throwable $e) {
			$result['smtpLogin'] = 'refused';
			$result['smtpError'] = $e->getMessage();
		}
	}
}
