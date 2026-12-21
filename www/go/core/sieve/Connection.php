<?php

namespace go\core\sieve;

use go\core\imap\ConnectionLostException;
use go\core\imap\LoginRefusedException;
use go\core\imap\NoResponseException;
use go\core\imap\ParseException;
use go\core\imap\StreamReader;
use go\core\imap\TimeLimitException;
use go\core\imap\Tokenizer;

/**
 * A ManageSieve client (RFC 5804), to manage the Sieve scripts that filter mail on the server
 *
 * ```
 * $sieve = new Connection();
 * $sieve->connect('mail.example.com', 4190, true);
 * $sieve->authenticate('john@example.com', 'secret');
 * $sieve->putScript('filters', 'require "fileinto"; if header :contains "subject" "invoice" { fileinto "Invoices"; }');
 * $sieve->setActive('filters');
 * $sieve->disconnect();
 * ```
 *
 * The protocol shares the strings, literals and lists of IMAP, so it reads with the {@see Tokenizer} of the IMAP
 * client. Unlike IMAP, the responses have no tags: every command ends with OK, NO or BYE.
 *
 * Commands that the server refuses throw a {@see SieveException}. A connection that breaks off throws a
 * {@see ConnectionLostException} and is closed.
 */
class Connection
{
	/**
	 * Log in with SASL PLAIN and a password
	 */
	const AUTH_PLAIN = 'PLAIN';

	/**
	 * Log in with SASL XOAUTH2 and an OAuth 2.0 access token
	 */
	const AUTH_XOAUTH2 = 'XOAUTH2';

	/**
	 * The longest script name that is accepted. RFC 5804 asks servers to allow at least 128 characters.
	 */
	const MAX_NAME_LENGTH = 1024;

	/**
	 * @var resource|null
	 */
	private mixed $handle = null;

	private ?StreamReader $reader = null;

	private ?Tokenizer $tokenizer = null;

	/**
	 * @var array<string, string|null> The capabilities by name in capitals, eg. ["SIEVE" => "fileinto vacation",
	 *   "STARTTLS" => null]
	 */
	private array $capabilities = [];

	private bool $authenticated = false;

	/**
	 * Seconds to wait for data from the server before the connection counts as lost
	 */
	private float $readTimeout = 30;

	/**
	 * The host name of the server, for messages
	 */
	private string $server = '';

	public ?string $connectError = null;

	/**
	 * Connect and read the capabilities
	 *
	 * @param bool $startTls Use STARTTLS right away, as ManageSieve servers expect before a login with a password
	 * @param bool $ignoreInvalidCertificates Accept self signed and other invalid certificates
	 * @return bool False when the server can't be reached, or doesn't speak ManageSieve: see {@see $connectError}
	 * @throws SieveException When STARTTLS fails
	 */
	public function connect(string $server, int $port = 4190, bool $startTls = true, int $timeout = 25, bool $ignoreInvalidCertificates = false): bool
	{
		$options = [];
		if ($ignoreInvalidCertificates) {
			$options['ssl'] = ['allow_self_signed' => true, 'verify_peer' => false, 'verify_peer_name' => false];
		}
		$this->server = $server;
		$this->connectError = null;
		$this->authenticated = false;
		$remote = 'tcp://' . $server . ':' . $port;

		$handle = null;
		$errorNo = 0;
		$error = '';
		try {
			$handle = stream_socket_client($remote, $errorNo, $error, $timeout, STREAM_CLIENT_CONNECT, stream_context_create($options));
		} catch (\ErrorException $e) {
			$error = $e->getMessage();
		}
		if (!is_resource($handle)) {
			$this->connectError = $error ?: "Could not connect";
			go()->debug("ManageSieve connection to " . $remote . " failed: " . $this->connectError);
			return false;
		}
		$this->handle = $handle;
		$this->reader = new StreamReader($handle, $this->readTimeout);
		$this->tokenizer = new Tokenizer($this->reader);

		$this->reader->setDeadline(microtime(true) + $timeout);
		try {
			$this->readCapabilities();
		} catch (ConnectionLostException|TimeLimitException|ParseException|SieveException $e) {
			// for example a server that accepts the connection but doesn't speak ManageSieve
			$this->connectError = $e->getMessage();
			$this->close();
			return false;
		} finally {
			$this->reader?->setDeadline(null);
		}

		if ($startTls) {
			$this->startTLS();
		}
		return true;
	}

	/**
	 * Set the seconds to wait for data from the server before the connection counts as lost. Use it before
	 * {@see connect()}.
	 */
	public function setReadTimeout(float $seconds): void
	{
		$this->readTimeout = $seconds;
	}

	/**
	 * Encrypt the connection with STARTTLS. The server then announces its capabilities again.
	 *
	 * @throws SieveException When the server doesn't offer or refuses it, or the TLS handshake fails
	 */
	public function startTLS(): void
	{
		if (!$this->hasCapability('STARTTLS')) {
			throw new SieveException("ManageSieve server " . $this->server . " doesn't offer STARTTLS");
		}
		$this->execute('STARTTLS');
		try {
			$encrypted = stream_socket_enable_crypto($this->handle, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
		} catch (\ErrorException $e) {
			$encrypted = false;
		}
		if (!$encrypted) {
			$this->close();
			throw new SieveException("The TLS handshake with ManageSieve server " . $this->server . " failed");
		}
		$this->readCapabilities();
	}

	/**
	 * Log in
	 *
	 * @param string $secret The password, or the access token for {@see AUTH_XOAUTH2}
	 * @param string $method {@see AUTH_PLAIN} or {@see AUTH_XOAUTH2}
	 * @throws LoginRefusedException When the server refuses the login
	 * @throws NoResponseException When the server doesn't answer
	 * @throws SieveException When the server doesn't offer the method
	 */
	public function authenticate(string $username, #[\SensitiveParameter] string $secret, string $method = self::AUTH_PLAIN): void
	{
		$methods = array_map('strtoupper', preg_split('/\s+/', (string) ($this->capabilities['SASL'] ?? ''), -1, PREG_SPLIT_NO_EMPTY));
		if (!in_array($method, $methods, true)) {
			throw new SieveException("ManageSieve server " . $this->server . " doesn't offer login with " . $method);
		}
		$initial = $method === self::AUTH_XOAUTH2
			? "user=" . $username . "\x01auth=Bearer " . $secret . "\x01\x01"
			: "\0" . $username . "\0" . $secret;

		try {
			$this->send('AUTHENTICATE ' . self::quote($method) . ' ' . self::quote(base64_encode($initial)), 'AUTHENTICATE ' . $method . ' ***');
			while (true) {
				$response = $this->readResponse();
				if (isset($response)) {
					break;
				}
				// a challenge, like the error of a refused XOAUTH2 login: answer it with an empty response for the NO
				$this->send('""');
			}
		} catch (ConnectionLostException|TimeLimitException $e) {
			$this->close();
			throw new NoResponseException("ManageSieve server " . $this->server . " didn't answer the login: " . $e->getMessage());
		}

		[$status, $code, $text] = $response;
		if ($status !== 'OK') {
			if ($status === 'BYE') {
				$this->close();
			}
			throw new LoginRefusedException("ManageSieve server " . $this->server . " refused the login of " . $username . ": " . $text, $code);
		}
		$this->authenticated = true;
	}

	/**
	 * Whether a login succeeded on this connection
	 */
	public function isAuthenticated(): bool
	{
		return $this->authenticated;
	}

	public function isConnected(): bool
	{
		return is_resource($this->handle);
	}

	/**
	 * The capabilities by name in capitals, eg. ["IMPLEMENTATION" => "Dovecot Pigeonhole", "SIEVE" => "fileinto
	 * vacation", "VERSION" => "1.0"]. A capability without a value is null.
	 *
	 * @return array<string, string|null>
	 */
	public function getCapabilities(): array
	{
		return $this->capabilities;
	}

	public function hasCapability(string $name): bool
	{
		return array_key_exists(strtoupper($name), $this->capabilities);
	}

	/**
	 * The Sieve extensions the server supports, eg. ["fileinto", "vacation", "imap4flags"]
	 *
	 * @return string[]
	 */
	public function getExtensions(): array
	{
		return preg_split('/\s+/', (string) ($this->capabilities['SIEVE'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
	}

	/**
	 * The scripts on the server
	 *
	 * @return array<string, bool> Whether the script is the active one, by name
	 * @throws SieveException|ConnectionLostException
	 */
	public function listScripts(): array
	{
		$scripts = [];
		foreach ($this->execute('LISTSCRIPTS') as $tokens) {
			if (isset($tokens[0]) && is_string($tokens[0])) {
				$scripts[$tokens[0]] = isset($tokens[1]) && is_string($tokens[1]) && strcasecmp($tokens[1], 'ACTIVE') === 0;
			}
		}
		return $scripts;
	}

	/**
	 * The name of the active script, or null when no script is active
	 *
	 * @throws SieveException|ConnectionLostException
	 */
	public function getActive(): ?string
	{
		foreach ($this->listScripts() as $name => $active) {
			if ($active) {
				return $name;
			}
		}
		return null;
	}

	/**
	 * The content of a script
	 *
	 * @throws SieveException With code NONEXISTENT when there is no such script
	 * @throws ConnectionLostException
	 */
	public function getScript(string $name): string
	{
		$data = $this->execute('GETSCRIPT ' . self::quoteName($name));
		$script = $data[0][0] ?? null;
		if (!is_string($script)) {
			throw new SieveException("ManageSieve server " . $this->server . " returned no script " . $name);
		}
		return $script;
	}

	/**
	 * Store a script, replacing one with the same name. The server checks it first.
	 *
	 * @return string|null The warnings of the server about the script, or null
	 * @throws SieveException When the script isn't valid (no response code), or with code QUOTA when it doesn't fit
	 * @throws ConnectionLostException
	 */
	public function putScript(string $name, string $script): ?string
	{
		$this->execute('PUTSCRIPT ' . self::quoteName($name) . ' ' . self::literal($script), $warnings);
		return $warnings;
	}

	/**
	 * Check a script without storing it. Needs ManageSieve version 1.0.
	 *
	 * @return string|null The warnings of the server about the script, or null
	 * @throws SieveException With the errors of the script
	 * @throws ConnectionLostException
	 */
	public function checkScript(string $script): ?string
	{
		$this->execute('CHECKSCRIPT ' . self::literal($script), $warnings);
		return $warnings;
	}

	/**
	 * Make a script the active one, which filters the incoming mail
	 *
	 * @param string|null $name Null to make no script active
	 * @throws SieveException With code NONEXISTENT when there is no such script
	 * @throws ConnectionLostException
	 */
	public function setActive(?string $name): void
	{
		$this->execute('SETACTIVE ' . (isset($name) ? self::quoteName($name) : '""'));
	}

	/**
	 * Delete a script. The active script can't be deleted.
	 *
	 * @throws SieveException With code ACTIVE for the active script, or NONEXISTENT
	 * @throws ConnectionLostException
	 */
	public function deleteScript(string $name): void
	{
		$this->execute('DELETESCRIPT ' . self::quoteName($name));
	}

	/**
	 * Rename a script. Servers without ManageSieve version 1.0 get the script stored under the new name instead.
	 *
	 * @throws SieveException With code ALREADYEXISTS when the new name is taken, or NONEXISTENT
	 * @throws ConnectionLostException
	 */
	public function renameScript(string $oldName, string $newName): void
	{
		if ($this->hasCapability('VERSION')) {
			$this->execute('RENAMESCRIPT ' . self::quoteName($oldName) . ' ' . self::quoteName($newName));
			return;
		}

		$scripts = $this->listScripts();
		if (!isset($scripts[$oldName])) {
			throw new SieveException("There is no script " . $oldName, 'NONEXISTENT');
		}
		if (isset($scripts[$newName])) {
			throw new SieveException("There is a script " . $newName . " already", 'ALREADYEXISTS');
		}
		$this->putScript($newName, $this->getScript($oldName));
		if ($scripts[$oldName]) {
			$this->setActive($newName);
		}
		$this->deleteScript($oldName);
	}

	/**
	 * Whether a script of this size may be stored
	 *
	 * @throws SieveException When the server refuses the command for another reason than the quota
	 * @throws ConnectionLostException
	 */
	public function haveSpace(string $name, int $size): bool
	{
		try {
			$this->execute('HAVESPACE ' . self::quoteName($name) . ' ' . $size);
			return true;
		} catch (SieveException $e) {
			if ($e->hasCode('QUOTA')) {
				return false;
			}
			throw $e;
		}
	}

	/**
	 * Log out and close the connection
	 *
	 * @return bool False when there was no connection
	 */
	public function disconnect(): bool
	{
		if (!$this->isConnected()) {
			return false;
		}
		try {
			$this->execute('LOGOUT');
		} catch (ConnectionLostException|SieveException|TimeLimitException|ParseException) {
			// the server may close the connection right after its OK
		}
		$this->close();
		return true;
	}

	/**
	 * Close the connection without logging out
	 */
	public function close(): void
	{
		$this->reader?->close();
		$this->reader = null;
		$this->tokenizer = null;
		$this->handle = null;
		$this->authenticated = false;
	}

	/**
	 * Run a command and read its response
	 *
	 * @param string|null $warnings Set to the text of an OK with response code WARNINGS (RFC 5804, section 1.3), like
	 *   the warnings of PUTSCRIPT about a script, or null
	 * @return array<int, array<int, mixed>> The tokens of the data lines before the OK
	 * @throws SieveException When the server answers NO or BYE
	 * @throws ConnectionLostException When the connection breaks off
	 */
	private function execute(string $command, ?string &$warnings = null): array
	{
		$this->send($command);
		$data = [];
		try {
			while (($response = $this->readResponse($tokens)) === null) {
				$data[] = $tokens;
			}
		} catch (TimeLimitException|ParseException $e) {
			$this->close();
			throw new ConnectionLostException($e->getMessage(), 0, $e);
		}

		[$status, $code, $text] = $response;
		if ($status === 'BYE') {
			$this->close();
		}
		if ($status !== 'OK') {
			throw new SieveException($text !== '' ? $text : "ManageSieve server " . $this->server . " refused " . strtok($command, ' '), $code);
		}
		$warnings = $code === 'WARNINGS' && $text !== '' ? $text : null;
		return $data;
	}

	/**
	 * Send a command line, with its literals
	 *
	 * @param string $debug The command for the debug log, without secrets
	 * @throws ConnectionLostException
	 */
	private function send(string $command, ?string $debug = null): void
	{
		if (!is_resource($this->handle)) {
			// also when the tokenizer closed the socket of a broken connection
			$this->close();
			throw new ConnectionLostException("Not connected to a ManageSieve server");
		}
		go()->debug("ManageSieve > " . ($debug ?? (strlen($command) > 200 ? substr($command, 0, 200) . '...' : $command)));
		$data = $command . "\r\n";
		while ($data !== '') {
			try {
				$written = fwrite($this->handle, $data);
			} catch (\ErrorException) {
				$written = false;
			}
			if ($written === false || $written === 0) {
				$this->close();
				throw new ConnectionLostException("The connection to ManageSieve server " . $this->server . " broke off");
			}
			$data = substr($data, $written);
		}
	}

	/**
	 * Read one response
	 *
	 * @param array<int, mixed>|null $tokens Set to the tokens of the response
	 * @return array{0: string, 1: string|null, 2: string}|null The status (OK, NO or BYE), the response code and the
	 *   text, or null for a data line
	 * @throws ConnectionLostException|TimeLimitException|ParseException
	 */
	private function readResponse(?array &$tokens = null): ?array
	{
		if (!isset($this->tokenizer)) {
			throw new ConnectionLostException("Not connected to a ManageSieve server");
		}
		$tokens = $this->tokenizer->readTokens($line);
		// an atom, not a quoted string like the name "OK" of a script
		if (!preg_match('/^(OK|NO|BYE)(?=[ (]|$)/i', $line, $matches)) {
			return null;
		}
		$status = strtoupper($matches[1]);
		$code = null;
		$text = '';
		foreach (array_slice($tokens, 1) as $token) {
			if (is_array($token) && !isset($code)) {
				$code = isset($token[0]) && is_string($token[0]) ? strtoupper($token[0]) : null;
			} elseif (is_string($token)) {
				$text = $token;
			}
		}
		go()->debug("ManageSieve < " . $status . (isset($code) ? ' (' . $code . ')' : '') . ' ' . $text);
		return [$status, $code, $text];
	}

	/**
	 * Read the capabilities up to the OK, after connecting or STARTTLS
	 *
	 * @throws SieveException|ConnectionLostException|TimeLimitException|ParseException
	 */
	private function readCapabilities(): void
	{
		$this->capabilities = [];
		while (($response = $this->readResponse($tokens)) === null) {
			if (isset($tokens[0]) && is_string($tokens[0])) {
				$value = $tokens[1] ?? null;
				$this->capabilities[strtoupper($tokens[0])] = is_string($value) ? $value : null;
			}
		}
		if ($response[0] !== 'OK') {
			$this->close();
			throw new SieveException("ManageSieve server " . $this->server . " refused the connection: " . $response[2], $response[1]);
		}
	}

	/**
	 * A quoted string. ManageSieve strings are UTF-8 and may not contain line breaks or NUL.
	 */
	private static function quote(string $value): string
	{
		return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
	}

	/**
	 * The name of a script as a quoted string
	 *
	 * @throws \InvalidArgumentException When the name can't be a script name (RFC 5804, section 1.6)
	 */
	private static function quoteName(string $name): string
	{
		if ($name === '' || strlen($name) > self::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8')
			|| preg_match('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{2028}\x{2029}]/u', $name)) {
			throw new \InvalidArgumentException("Invalid Sieve script name");
		}
		return self::quote($name);
	}

	/**
	 * A literal that doesn't wait for the server (RFC 5804 literal-c2s)
	 */
	private static function literal(string $value): string
	{
		return '{' . strlen($value) . "+}\r\n" . $value;
	}
}
