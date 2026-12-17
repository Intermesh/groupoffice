<?php
namespace go\core\imap;

use ErrorException;
use Exception;

/**
 * IMAP Connection
 * 
 * Connects and communicates with an IMAP server
 *
 * @link https://tools.ietf.org/html/rfc3501
 * 
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Connection {

	/**
	 * The socket, or null when there is no connection
	 *
	 * @var resource|null
	 */
	private mixed $handle = null;

	private ?StreamReader $reader = null;

	private ?Tokenizer $tokenizer = null;

	private bool $authenticated = false;
	
	const DEBUG_TYPE_IMAP = 'imap';

	/**
	 * Use start tls
	 */
	private bool $starttls = false;

	/**
	 * The capabilities in capitals, eg. ["IMAP4REV1", "SORT", "QUOTA"], or null when they aren't known yet
	 *
	 * @var string[]|null
	 */
	private ?array $capabilities = null;

	/**
	 * the selected mailbox name
	 */
	private ?string $selectedMailbox = null;

	public ?string $connectError = null;

	public ?int $connectErrorNo = null;

	private int $commandCount = 0;

	/**
	 * Seconds to wait for data from the server before the connection counts as lost
	 */
	private float $readTimeout = 30;

	/**
	 * Seconds a whole response may take, or null for no limit
	 */
	private ?float $responseTimeLimit = null;

	/**
	 * Seconds to wait for the answer to a login. A mail server can take a while to set up a new mailbox at its first
	 * login.
	 */
	private float $loginTimeout = 60;

	/**
	 * The host name of the server, for messages
	 */
	private string $server = '';

	/**
	 * Why the server refused the last login, eg. "NO [AUTHENTICATIONFAILED] Authentication failed."
	 */
	private ?string $loginError = null;

	/**
	 * The response code of a refused login, eg. "AUTHENTICATIONFAILED", see {@see getLoginErrorCode()}
	 */
	private ?string $loginErrorCode = null;

	/**
	 * The arguments of {@see connect()}, to connect again
	 */
	private ?array $connectArguments = null;

	/**
	 * Sort on the Date header instead of the arrival time when the server can't sort, see {@see setClientSortOnDate()}
	 */
	private bool $clientSortOnDate = false;

	/**
	 * Seconds to wait before a login is tried again, see {@see authenticateXOAuth2()}
	 */
	private float $retryDelay = 2;

	/**
	 * Answers a continuation request in the middle of a command, like the error of a failed XOAUTH2 login
	 *
	 * @var (\Closure(Response): void)|null
	 */
	private ?\Closure $continuationHandler = null;

	/**
	 * Untagged responses that came while {@see sendCommand()} waited to send a literal
	 *
	 * @var Response[]
	 */
	private array $pendingResponses = [];

	/**
	 * The tagged response when the server refused a command before its literal was sent
	 */
	private ?Response $pendingStatus = null;

	/**
	 * Gets the raw data of the responses, see {@see setTap()}
	 */
	private ?\Closure $tap = null;

	/**
	 * Whether the last command was LOGOUT, the only one the server answers with BYE
	 */
	private bool $byeExpected = false;

	/**
	 * Decides which capabilities the server has, see {@see setCapabilityCheck()}
	 */
	private ?\Closure $capabilityCheck = null;

	/**
	 * The response to the last command, see {@see getLastResponse()}
	 */
	private ?CommandResponse $lastResponse = null;

	/**
	 * The extensions the server enabled with ENABLE, in capitals, see {@see enable()}
	 *
	 * @var string[]
	 */
	private array $enabled = [];

	/**
	 * Connects to the IMAP server
	 * 
	 * @param string $server eg. imap.example.com
	 * @param int $port The port to connect to
	 * @param bool $ssl Use SSL encryption. Use {@see startTLS()} for TLS encryption
	 * @param int $timeout The connection timeout
	 * @return Response|false The greeting of the server, or false when the connection failed or the server refused it,
	 *   with the reason in {@see $connectError}
	 */
	public function connect(string $server, int $port = 143, bool $ssl = false, int $timeout = 25, bool $ignoreInvalidCertificates = false): Response|false
	{
		$contextOptions = [];
		if ($ignoreInvalidCertificates) {
			$contextOptions['ssl'] = [
				"allow_self_signed" => true,
				"verify_peer" => false,
				"verify_peer_name" => false
			];
		}
		$streamContext = stream_context_create($contextOptions);

		$this->server = $server;
		$this->connectArguments = func_get_args();
		$this->starttls = false;
		$remote = ($ssl ? 'ssl://' : '') . $server . ":" . $port;

		go()->debug("Connection to " . $remote);

		$handle = null;
		try {
			$handle = stream_socket_client($remote, $this->connectErrorNo, $this->connectError, $timeout, STREAM_CLIENT_CONNECT, $streamContext);
		} catch (ErrorException $e) {
			go()->debug($e->getMessage());
		}

		if (!is_resource($handle)) {
			go()->debug("Connection to " . $remote . " failed " . $this->connectError);
			return false;
		}

		$this->attach($handle);

		try {
			$greeting = $this->readGreeting($timeout);
		} catch (ConnectionLostException|TimeLimitException|ParseException $e) {
			// for example a server that accepts the connection but doesn't speak IMAP
			$this->connectError = $e->getMessage();
			go()->debug("Connection to " . $remote . " failed " . $this->connectError);
			return false;
		}
		$this->debugResponse($greeting);

		if ($greeting->status === 'BYE' || !$greeting->isStatus()) {
			$this->connectError = $greeting->text;
			$this->closeSocket();
			return false;
		}

		$this->authenticated = $greeting->status === 'PREAUTH';
		$this->captureCapabilities($greeting);

		return $greeting;
	}

	/**
	 * Read the greeting, which may not take longer than the connection timeout
	 *
	 * @throws ConnectionLostException|TimeLimitException|ParseException
	 */
	private function readGreeting(int $timeout): Response
	{
		$this->reader->setDeadline(microtime(true) + $timeout);
		try {
			return $this->tokenizer->readResponse();
		} catch (ConnectionLostException|TimeLimitException|ParseException $e) {
			$this->closeSocket();
			throw $e;
		} finally {
			$this->reader?->setDeadline(null);
		}
	}

	/**
	 * Use a connected socket
	 *
	 * @param resource $handle
	 */
	private function attach(mixed $handle): void
	{
		$this->handle = $handle;
		$this->reader = new StreamReader($handle, $this->readTimeout);
		$this->reader->setTap($this->tap);
		$this->tokenizer = new Tokenizer($this->reader);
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
	 * When the server can't sort (no SORT capability), messages are sorted by fetching the sort key. Sorting on DATE
	 * then uses the arrival time, because fetching the Date header of every message is slow. Enable this to fetch the
	 * Date header anyway.
	 */
	public function setClientSortOnDate(bool $enabled): void
	{
		$this->clientSortOnDate = $enabled;
	}

	/**
	 * See {@see setClientSortOnDate()}
	 */
	public function getClientSortOnDate(): bool
	{
		return $this->clientSortOnDate;
	}

	/**
	 * Set the seconds to wait for the answer to a login
	 */
	public function setLoginTimeout(float $seconds): void
	{
		$this->loginTimeout = $seconds;
	}

	/**
	 * Set the seconds a whole response may take, for example to stop a slow search, or null for no limit
	 *
	 * The connection is closed when a response takes longer, because the rest of it would arrive as the answer to the
	 * next command.
	 */
	public function setResponseTimeLimit(?float $seconds): void
	{
		$this->responseTimeLimit = $seconds;
	}

	/**
	 * Enable TLS encryption
	 *
	 * @throws Exception
	 */
	public function startTLS(): bool
	{
		if (!$this->execute("STARTTLS")->isOk()) {
			return false;
		}

		if (!stream_socket_enable_crypto($this->handle, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
			return false;
		}

		go()->debug("TLS Crypto enabled");

		// the server may announce other capabilities on the encrypted connection
		$this->capabilities = null;
		$this->starttls = true;
		
		return true;
	}

	/**
	 * Disconnect from the IMAP server
	 *
	 * @return bool False when there was no connection
	 * @throws Exception
	 */
	public function disconnect(): bool
	{
		if (!$this->isConnected()) {
			return false;
		}

		try {
			$this->execute("LOGOUT");
		} catch (ConnectionLostException) {
			// the server may close the connection right after its BYE
		}
		$this->closeSocket();
		return true;
	}

	/**
	 * Whether there is a connection to the server
	 */
	public function isConnected(): bool {
		return is_resource($this->handle);
	}

	/**
	 * Checks if authentication was made
	 */
	public function isAuthenticated(): bool {
		return $this->authenticated;
	}

	/**
	 * Authenticate to the IMAP server
	 * 
	 * Uses plain login
	 *
	 * @return bool False when the server refused the login, with the reason in {@see getLoginError()}
	 * @throws NoResponseException When the server didn't answer the login. The credentials may be right.
	 * @throws Exception
	 */
	public function authenticate(string $username, string $password): bool {

		// some servers take an empty password as an anonymous login
		if ($password === '') {
			$this->loginError = "Empty password";
			$this->loginErrorCode = null;
			return false;
		}

		return $this->login($username, fn() => $this->execute('LOGIN "' . Utils::escape($username) . '" "' . Utils::escape($password) . '"'));
	}

	/**
	 * Authenticate with an OAuth 2.0 access token, as Gmail and Microsoft 365 need
	 *
	 * @link https://developers.google.com/gmail/imap/xoauth2-protocol
	 * @return bool False when the server refused the login, with the reason in {@see getLoginError()}
	 * @throws NoResponseException When the server didn't answer the login
	 * @throws Exception
	 */
	public function authenticateXOAuth2(string $username, string $accessToken): bool {

		// \x01 separates the fields, and base64 would hide line breaks from the check in sendCommand()
		if (strpbrk($username . $accessToken, "\x01\r\n\0") !== false) {
			throw new Exception("INVALID IMAP INPUT DETECTED: username or token contains control characters");
		}

		$command = 'AUTHENTICATE XOAUTH2 ' . base64_encode("user=" . $username . "\x01auth=Bearer " . $accessToken . "\x01\x01");

		for ($attempt = 1; ; $attempt++) {
			$authenticated = $this->login($username, fn() => $this->executeAuthenticate($command));

			// Microsoft 365 sometimes refuses a login that succeeds a moment later:
			// https://techcommunity.microsoft.com/discussions/outlookgeneral/microsoft-exchange-server-error-user-is-authenticated-but-not-connected-/3747957
			if ($authenticated || $attempt > 1 || !str_contains((string) $this->loginError, 'User is authenticated but not connected')) {
				return $authenticated;
			}
			go()->debug("IMAP login of " . $username . " is tried again on a new connection");
			$this->disconnect();
			usleep((int) ($this->retryDelay * 1000000));
			if (!$this->reconnect()) {
				return false;
			}
		}
	}

	/**
	 * Send an AUTHENTICATE command
	 *
	 * When the server refuses it, it describes the error in a continuation request and waits for an empty line.
	 *
	 * @throws Exception
	 */
	private function executeAuthenticate(string $command): CommandResponse {
		$challenge = null;
		$this->continuationHandler = function (Response $response) use (&$challenge): void {
			// eg. {"status":"400","schemes":"Bearer","scope":"https://mail.google.com/"}
			$challenge = base64_decode($response->text, true) ?: $response->text;
			$this->fputs("\r\n");
		};
		try {
			$result = $this->execute($command);
		} finally {
			$this->continuationHandler = null;
		}
		if (isset($challenge)) {
			go()->debug("IMAP authentication error: " . $challenge);
		}
		return $result;
	}

	/**
	 * Connect again with the same arguments, and STARTTLS when it was used
	 *
	 * @throws Exception
	 */
	private function reconnect(): bool {
		$starttls = $this->starttls;
		if (!isset($this->connectArguments) || !$this->connect(...$this->connectArguments)) {
			return false;
		}
		return !$starttls || $this->startTLS();
	}

	/**
	 * Why the server refused the last login, eg. "NO [AUTHENTICATIONFAILED] Authentication failed.", or null when it
	 * succeeded
	 */
	public function getLoginError(): ?string {
		return $this->loginError;
	}

	/**
	 * The response code of the last refused login (RFC 5530), in capitals, eg. "AUTHENTICATIONFAILED" or
	 * "UNAVAILABLE", or null when the server gave none or the login succeeded
	 *
	 * @link https://www.rfc-editor.org/rfc/rfc5530.html
	 */
	public function getLoginErrorCode(): ?string {
		return isset($this->loginErrorCode) ? strtoupper($this->loginErrorCode) : null;
	}

	/**
	 * Run a login command with the login timeout
	 *
	 * @param \Closure(): CommandResponse $command
	 * @throws NoResponseException|Exception
	 */
	private function login(string $username, \Closure $command): bool {
		$this->reader?->setTimeout($this->loginTimeout);
		try {
			$result = $command();
		} catch (NoResponseException $e) {
			throw $e;
		} catch (ReadTimeoutException $e) {
			throw new NoResponseException(strtr(
				go()->t("The IMAP server {server} didn't answer the login of {username} within {seconds} seconds. Please try again later."),
				['{server}' => $this->server, '{username}' => $username, '{seconds}' => $this->loginTimeout]
			), 0, $e);
		} catch (ConnectionLostException $e) {
			throw new NoResponseException(strtr(
				go()->t("The IMAP server {server} closed the connection during the login of {username}. Please try again later."),
				['{server}' => $this->server, '{username}' => $username]
			), 0, $e);
		} finally {
			$this->reader?->setTimeout($this->readTimeout);
		}

		$this->authenticated = $result->isOk();
		$this->loginError = $this->authenticated ? null : $result->getStatusText();
		$this->loginErrorCode = $this->authenticated ? null : $result->status->getCodeName();

		if ($this->authenticated) {
			// eg. A1 OK [CAPABILITY IMAP4rev1 SORT] Logged in. Without it, they're asked again when needed.
			$this->capabilities = null;
			$this->captureCapabilities($result->status, ...$result->responses);
		} else {
			go()->debug("IMAP login of " . $username . " refused: " . $this->loginError);
		}

		return $this->authenticated;
	}

	/**
	 * Take the capabilities from a CAPABILITY response or response code
	 */
	private function captureCapabilities(Response ...$responses): void {
		foreach ($responses as $response) {
			if ($response->getName() === 'CAPABILITY') {
				$tokens = $response->tokens;
			} else if ($response->getCodeName() === 'CAPABILITY') {
				$tokens = $response->code;
			} else {
				continue;
			}
			$this->capabilities = array_values(array_map('strtoupper', array_filter(array_slice($tokens, 1), 'is_string')));
		}
	}
	
	/**
	 * Get the capabilities of the IMAP server
	 *
	 * @return string[] In capitals, eg. ["IMAP4REV1", "SORT", "QUOTA", "AUTH=PLAIN"]
	 * @throws Exception
	 */
	public function getCapabilities(): array {
		if (!isset($this->capabilities)) {
			$this->captureCapabilities(...$this->execute("CAPABILITY")->responses);
		}
		
		return $this->capabilities ?? [];
	}

	/**
	 * Check if the IMAP server has a particular capability.
	 * eg. QUOTA, ACL, THREAD=REFERENCES
	 *
	 * @throws Exception
	 */
	public function hasCapability(string $str): bool {
		if (isset($this->capabilityCheck)) {
			return ($this->capabilityCheck)($str);
		}
		return in_array(strtoupper($str), $this->getCapabilities(), true);
	}

	/**
	 * Let a function decide which capabilities the server has, eg. for a client that knows them already or turns
	 * some off
	 *
	 * @param \Closure(string): bool|null $check Gets the capability, like "SORT". Null to use the capabilities of the
	 *   server.
	 */
	public function setCapabilityCheck(?\Closure $check): void {
		$this->capabilityCheck = $check;
	}
	
	/**
	 * Send command to IMAP
	 * 
	 * Read the answer with {@see getResponse()}, or use {@see execute()} to do both.
	 *
	 * A quoted string with 8-bit characters, like "Grüße", is sent as a literal, because quoted strings may only
	 * contain 7-bit characters.
	 * 
	 * @param string $command The command without tag and CRLF, eg. STATUS "INBOX" (MESSAGES)
	 * @param string|resource|null $literal Data to send as a literal after the command, like the message of an APPEND.
	 *   A stream is sent from its current position to its end, without reading it into memory. It must be seekable.
	 * @return string The tag of the command, eg. "A3"
	 * @throws Exception
	 */
	public function sendCommand(string $command, mixed $literal = null): string {

		// Values like the username, password and mailbox names are put into commands. A CR, LF or NUL in such a
		// value would end the command and start a new one (IMAP command injection).
		if (strpbrk($command, "\r\n\0") !== false) {
			throw new Exception("INVALID IMAP INPUT DETECTED: command contains line breaks");
		}
		if (is_string($literal) && str_contains($literal, "\0")) {
			throw new Exception("INVALID IMAP INPUT DETECTED: literal contains a NUL byte");
		}
		if (isset($literal) && !is_string($literal) && !is_resource($literal)) {
			throw new \InvalidArgumentException("A literal is a string or a stream");
		}

		$tag = 'A' . $this->commandNumber();
		$this->byeExpected = strcasecmp($command, 'LOGOUT') === 0;

		go()->debug('> ' . $tag . ' ' . self::maskCommand($command) . (isset($literal) ? ' {' . self::literalSize($literal) . ' bytes}' : ''));

		$this->pendingResponses = [];
		$this->pendingStatus = null;

		[$texts, $literals] = self::splitLiterals($command);
		if (isset($literal)) {
			$texts[count($texts) - 1] .= ' ';
			$texts[] = '';
			$literals[] = $literal;
		}

		$data = $tag . ' ' . $texts[0];
		foreach ($literals as $i => $value) {
			$this->fputs($data . '{' . self::literalSize($value) . "}\r\n");
			if (!$this->waitForContinuation($tag)) {
				// the server refused the command, see getResponse()
				return $tag;
			}
			if (is_string($value)) {
				$data = $value . $texts[$i + 1];
			} else {
				$this->writeStream($value);
				$data = $texts[$i + 1];
			}
		}
		$this->fputs($data . "\r\n");

		return $tag;
	}

	/**
	 * The number of bytes of a literal: of a stream from its position to its end
	 *
	 * @param string|resource $literal
	 * @throws \InvalidArgumentException When the size of the stream isn't known
	 */
	private static function literalSize(mixed $literal): int {
		if (is_string($literal)) {
			return strlen($literal);
		}
		// the size of a pipe or socket isn't known before it's read
		$size = stream_get_meta_data($literal)['seekable'] ? fstat($literal)['size'] ?? null : null;
		$position = ftell($literal);
		if (!isset($size) || $position === false) {
			throw new \InvalidArgumentException("The size of the stream isn't known, use a stream that can seek, like a file");
		}
		return max(0, $size - $position);
	}

	/**
	 * Send the data of a stream as the literal announced by {@see literalSize()}
	 *
	 * The server waits for exactly that number of bytes, so a stream that turns out to be shorter or to contain a NUL
	 * byte leaves the connection unusable. It is closed then.
	 *
	 * @param resource $stream
	 * @throws ConnectionLostException When the stream couldn't be sent. The socket is closed.
	 */
	private function writeStream(mixed $stream): void {
		$left = self::literalSize($stream);
		while ($left > 0) {
			$data = fread($stream, min(8192, $left));
			if ($data === false || $data === '' || str_contains($data, "\0")) {
				$this->closeSocket();
				throw new ConnectionLostException($data === false || $data === '' ? "The literal stream ended before its size" : "INVALID IMAP INPUT DETECTED: literal contains a NUL byte");
			}
			$this->fputs($data);
			$left -= strlen($data);
		}
	}

	/**
	 * Split a command at the quoted strings with 8-bit characters
	 *
	 * @return array{0: string[], 1: string[]} The parts of the command around these strings, and the strings without
	 *   quotes and escapes
	 */
	private static function splitLiterals(string $command): array {
		$texts = [];
		$literals = [];
		$text = '';
		$pos = 0;
		$length = strlen($command);
		while (($start = strpos($command, '"', $pos)) !== false) {
			$value = '';
			for ($end = $start + 1; $end < $length && $command[$end] !== '"'; $end++) {
				if ($command[$end] === '\\' && $end + 1 < $length) {
					$end++;
				}
				$value .= $command[$end];
			}
			if ($end >= $length) {
				// no closing quote
				break;
			}
			if (preg_match('/[\x80-\xff]/', $value)) {
				$texts[] = $text . substr($command, $pos, $start - $pos);
				$literals[] = $value;
				$text = '';
			} else {
				$text .= substr($command, $pos, $end + 1 - $pos);
			}
			$pos = $end + 1;
		}
		$texts[] = $text . substr($command, $pos);
		return [$texts, $literals];
	}

	/**
	 * Send a command and read the answer
	 *
	 * @param string $command The command without tag and CRLF, eg. STATUS "INBOX" (MESSAGES)
	 * @param Streamer|null $streamer Stream the body parts of a FETCH response to this, instead of keeping them in memory
	 * @throws Exception
	 */
	public function execute(string $command, ?Streamer $streamer = null): CommandResponse {
		$this->sendCommand($command);
		return $this->getResponse($streamer);
	}

	/**
	 * Hide the password of a LOGIN command, so it's not written to the debug log
	 *
	 * @param string $command eg. LOGIN "user" "password" or AUTHENTICATE XOAUTH2 dXNlcj1...
	 * @return string eg. LOGIN "user" "***" or AUTHENTICATE XOAUTH2 ***
	 */
	public static function maskCommand(string $command): string
	{
		$command = preg_replace('/^(AUTHENTICATE\s+\S+\s+)\S+/i', '$1***', $command);
		return preg_replace('/^(LOGIN\s+"(?:[^"\\\\]|\\\\.)*"\s+)"(?:[^"\\\\]|\\\\.)*"/i', '$1"***"', $command);
	}
	
	/**
	 * Write data to the IMAP stream
	 * 
	 * @throws ConnectionLostException When the connection is lost
	 */
	public function fputs(string $str): bool {
		if (!is_resource($this->handle) || !@fputs($this->handle, $str)) {
			$this->closeSocket();
			throw new ConnectionLostException("Lost the connection to the IMAP server");
		}		
		return true;
	}

	/**
	 * Wait until the server is ready for the data of a literal
	 *
	 * @return bool False when the server refused the command. Its answer is kept for getResponse().
	 * @throws Exception
	 */
	private function waitForContinuation(string $tag): bool {
		while (true) {
			$response = $this->readResponse();
			if ($response->type === ResponseType::Continuation) {
				return true;
			}
			if ($response->type === ResponseType::Tagged && $response->tag === $tag) {
				$this->pendingStatus = $response;
				return false;
			}
			if ($response->type === ResponseType::Untagged) {
				$this->pendingResponses[] = $response;
			}
		}
	}

	/**
	 * Read the answer to the last command
	 * 
	 * @param Streamer|null $streamer Stream the body parts of a FETCH response to this, instead of keeping them in memory
	 * @throws ConnectionLostException When the connection broke off or the server ended the session. The socket is closed.
	 * @throws TimeLimitException When the response took longer than {@see setResponseTimeLimit()}. The socket is closed.
	 * @throws ParseException When the response isn't valid IMAP. The socket is closed.
	 */
	public function getResponse(?Streamer $streamer = null): CommandResponse {

		$tag = 'A' . $this->commandCount;
		$responses = $this->pendingResponses;
		$this->pendingResponses = [];
		$bye = null;

		if (isset($this->pendingStatus)) {
			// the server refused the command before its literal was sent
			$status = $this->pendingStatus;
			$this->pendingStatus = null;
			return $this->lastResponse = new CommandResponse($responses, $status);
		}

		if (isset($streamer)) {
			$this->tokenizer?->setLiteralHandler(function (int $size, string $attribute) use ($streamer): ?\Closure {
				if (!preg_match('/^(BODY|BINARY)\[/i', $attribute)) {
					return null;
				}
				return function (string $data) use ($streamer): void {
					$streamer->put($data);
				};
			});
		}
		$this->reader?->setDeadline(isset($this->responseTimeLimit) ? microtime(true) + $this->responseTimeLimit : null);

		try {
			while (true) {
				$response = $this->readResponse();
				if ($response->type === ResponseType::Tagged && $response->tag === $tag) {
					break;
				}
				if ($response->type === ResponseType::Continuation && isset($this->continuationHandler)) {
					($this->continuationHandler)($response);
					continue;
				}
				if ($response->type !== ResponseType::Untagged) {
					go()->debug("Unexpected IMAP response while waiting for " . $tag);
					continue;
				}
				if ($response->status === 'BYE') {
					if (!$this->byeExpected) {
						// the server closes the connection after BYE, so don't wait for the rest of the response
						$this->closeSocket();
						throw new ConnectionLostException("The IMAP server ended the session: " . $response->text);
					}
					$bye = $response;
				}
				$responses[] = $response;
			}
		} catch (ConnectionLostException $e) {
			if (isset($bye)) {
				throw new ConnectionLostException("The IMAP server ended the session: " . $bye->text, 0, $e);
			}
			throw $e;
		} finally {
			$this->tokenizer?->setLiteralHandler(null);
			$this->reader?->setDeadline(null);
		}

		if (isset($streamer)) {
			// some servers send a part as a quoted string instead of a literal
			foreach ($responses as $fetch) {
				foreach ($fetch->getFetchItems() as $name => $value) {
					if (is_string($value) && preg_match('/^(BODY|BINARY)\[/', $name)) {
						$streamer->put($value);
					}
				}
			}
			$streamer->finish();
		}

		return $this->lastResponse = new CommandResponse($responses, $response);
	}

	/**
	 * Read one response
	 *
	 * @throws ConnectionLostException|TimeLimitException|ParseException The socket is closed
	 */
	private function readResponse(): Response {
		if (!isset($this->tokenizer)) {
			throw new ConnectionLostException("There is no connection to the IMAP server");
		}
		try {
			$response = $this->tokenizer->readResponse();
		} catch (ConnectionLostException|TimeLimitException|ParseException $e) {
			$this->closeSocket();
			throw $e;
		}
		$this->debugResponse($response);
		return $response;
	}

	private function debugResponse(Response $response): void {
		if (!go()->getDebugger()->enabled) {
			return;
		}
		$line = $response->type === ResponseType::Continuation ? '+' : $response->tag;
		if ($response->isStatus()) {
			$line .= ' ' . $response->status . (isset($response->code) ? ' [' . self::formatTokens($response->code) . ']' : '');
		} else if ($response->tokens) {
			$line .= ' ' . self::formatTokens($response->tokens);
		}
		go()->debug('< ' . $line . ($response->text !== '' ? ' ' . $response->text : ''));
	}

	/**
	 * Show tokens for the debug log, without the data of literals
	 */
	private static function formatTokens(array $tokens): string {
		return implode(' ', array_map(fn(mixed $token) => match (true) {
			is_array($token) => '(' . self::formatTokens($token) . ')',
			$token === null => 'NIL',
			$token instanceof StreamedLiteral => '{' . $token->size . ' bytes streamed}',
			strlen($token) > 200 || str_contains($token, "\n") => '{' . strlen($token) . ' bytes}',
			default => $token
		}, $tokens));
	}

	/**
	 * Close the socket without the LOGOUT exchange
	 */
	private function closeSocket(): void
	{
		$this->reader?->close();
		if (is_resource($this->handle)) {
			@fclose($this->handle);
		}
		$this->handle = null;
		$this->reader = null;
		$this->tokenizer = null;
		$this->authenticated = false;
		$this->selectedMailbox = null;
		$this->enabled = [];
	}

	private function commandNumber(): int {
		return ++$this->commandCount;
	}

	/**
	 * Get the number of the last command, which is in its tag: 3 for "A3"
	 */
	public function getCommandCount(): int {
		return $this->commandCount;
	}

	/**
	 * Continue numbering the commands after this number, for a client that numbers commands itself as well
	 */
	public function setCommandCount(int $count): void {
		$this->commandCount = $count;
	}

	/**
	 * Pass the raw data of everything the server sends to this function, as it's read
	 *
	 * The tokenizer reads ahead no further than the end of a response, so the data of a response is complete when
	 * {@see getResponse()} returns.
	 *
	 * @param \Closure(string): void|null $tap Null to stop
	 */
	public function setTap(?\Closure $tap): void {
		$this->tap = $tap;
		$this->reader?->setTap($tap);
	}

	/**
	 * Close the socket without logging out, eg. after a response that can't be used
	 */
	public function close(): void {
		$this->closeSocket();
	}

	/**
	 * Get the quota of the INBOX in KiB
	 *
	 * @return array{usage: int, limit: int}|false example ['usage' => 1024, 'limit' => 2048], false when the server has
	 *   no quota
	 * @throws Exception
	 */
	public function getQuota(): array|false {

		if (!$this->hasCapability("QUOTA")) {
			return false;
		}

		$result = $this->execute('GETQUOTAROOT "INBOX"');
		if (!$result->isOk()) {
			return false;
		}

		foreach ($result->find('QUOTA') as $response) {
			// eg. * QUOTA "" (STORAGE 10 512)
			$resources = $response->tokens[2] ?? null;
			if (!is_array($resources)) {
				continue;
			}
			for ($i = 0, $c = count($resources); $i + 2 < $c; $i += 3) {
				if (is_string($resources[$i]) && strtoupper($resources[$i]) === 'STORAGE') {
					return [
						'usage' => (int) $resources[$i + 1],
						'limit' => (int) $resources[$i + 2]
					];
				}
			}
		}
		return false;
	}

	/**
	 * Turn on extensions that change how the server answers for the rest of the session, like QRESYNC
	 *
	 * Only a client that understands the changed responses may turn them on. After QRESYNC, the server reports
	 * expunged messages with VANISHED instead of EXPUNGE, for example.
	 *
	 * @link https://tools.ietf.org/html/rfc5161
	 * @param string ...$extensions eg. "QRESYNC" or "CONDSTORE"
	 * @return string[] The extensions the server turned on, in capitals. Those it doesn't have are left out.
	 * @throws Exception
	 */
	public function enable(string ...$extensions): array {
		$wanted = [];
		foreach ($extensions as $extension) {
			if (!preg_match('/^[A-Z0-9=+\-]+$/i', $extension)) {
				throw new \InvalidArgumentException("Invalid IMAP extension: " . json_encode($extension));
			}
			if ($this->hasCapability($extension)) {
				$wanted[] = strtoupper($extension);
			}
		}
		if (!$wanted || !$this->hasCapability('ENABLE')) {
			return [];
		}

		$result = $this->execute('ENABLE ' . implode(' ', $wanted));
		$enabled = [];
		foreach ($result->find('ENABLED') as $response) {
			// eg. * ENABLED CONDSTORE QRESYNC
			foreach (array_slice($response->tokens, 1) as $token) {
				if (is_string($token)) {
					$enabled[] = strtoupper($token);
				}
			}
		}
		$this->enabled = array_values(array_unique(array_merge($this->enabled, $enabled)));
		return $enabled;
	}

	/**
	 * Whether {@see enable()} turned this extension on. QRESYNC turns on CONDSTORE too.
	 */
	public function isEnabled(string $extension): bool {
		$extension = strtoupper($extension);
		return in_array($extension, $this->enabled, true) || ($extension === 'CONDSTORE' && in_array('QRESYNC', $this->enabled, true));
	}

	/**
	 * Wait for the server to report changes in the selected mailbox, like new messages (IDLE)
	 *
	 * The function gets every response the server sends, like "* 4 EXISTS" or "* 2 EXPUNGE", and returns false to stop
	 * waiting. Servers end an IDLE after 30 minutes, so wait at most 29 minutes and call this again.
	 *
	 * ```
	 * $connection->selectMailbox('INBOX');
	 * $connection->idle(function (Response $response): bool {
	 *   return $response->getName() !== 'EXISTS'; // stop at new mail
	 * }, 25 * 60);
	 * ```
	 *
	 * @link https://tools.ietf.org/html/rfc2177
	 * @param \Closure(Response): (bool|null) $onResponse Return false to stop
	 * @param float $timeout Seconds to wait
	 * @return bool False when the server refused to IDLE
	 * @throws Exception When the server has no IDLE
	 * @throws ConnectionLostException When the connection broke off or the server ended the session. The socket is closed.
	 */
	public function idle(\Closure $onResponse, float $timeout): bool {
		if (!$this->hasCapability('IDLE')) {
			throw new Exception("The IMAP server has no IDLE");
		}

		$tag = $this->sendCommand('IDLE');
		while (true) {
			$response = $this->readResponse();
			if ($response->type === ResponseType::Continuation) {
				break;
			}
			if ($response->type === ResponseType::Tagged && $response->tag === $tag) {
				$this->lastResponse = new CommandResponse([], $response);
				return false;
			}
			$this->handleIdleResponse($response, $onResponse);
		}

		$end = microtime(true) + $timeout;
		while (($left = $end - microtime(true)) > 0 && $this->reader?->waitForData($left)) {
			$response = $this->readResponse();
			if ($response->type === ResponseType::Tagged && $response->tag === $tag) {
				// the server ended the IDLE itself
				$this->lastResponse = new CommandResponse([], $response);
				return $response->isOk();
			}
			if ($this->handleIdleResponse($response, $onResponse) === false) {
				break;
			}
		}

		// DONE ends the IDLE command, it has no tag of its own
		$this->fputs("DONE\r\n");
		$result = $this->getResponse();
		foreach ($result->responses as $response) {
			$this->handleIdleResponse($response, $onResponse);
		}
		return $result->isOk();
	}

	/**
	 * Pass an untagged response during IDLE to the function of the caller
	 *
	 * @return bool|null False when the caller wants to stop
	 * @throws ConnectionLostException When the server ended the session
	 */
	private function handleIdleResponse(Response $response, \Closure $onResponse): ?bool {
		if ($response->type !== ResponseType::Untagged) {
			return null;
		}
		if ($response->status === 'BYE') {
			$this->closeSocket();
			throw new ConnectionLostException("The IMAP server ended the session: " . $response->text);
		}
		return $onResponse($response);
	}

	/**
	 * Select a mailbox on the server
	 *
	 * @param string $parameters Select parameters without the parentheses, eg. "CONDSTORE" or "QRESYNC (67890007 20050715194045000)"
	 * @throws Exception
	 */
	public function selectMailbox(string $name, string $parameters = ''): CommandResponse {
		$result = $this->execute('SELECT "' . Utils::escape(Utils::utf7Encode($name)) . '"' . ($parameters !== '' ? ' (' . $parameters . ')' : ''));

		// a failed SELECT closes the mailbox that was selected
		$this->selectedMailbox = $result->isOk() ? $name : null;

		if ($result->isOk() && preg_match('/^(CONDSTORE|QRESYNC)\b/i', $parameters) && !in_array('CONDSTORE', $this->enabled, true)) {
			// a CONDSTORE enabling command: the server sends the mod sequences for the rest of the session (RFC 7162)
			$this->enabled[] = 'CONDSTORE';
		}
		
		return $result;
	}

	/**
	 * Close the selected mailbox without expunging it
	 *
	 * @throws Exception
	 */
	public function unselectMailbox(): bool {
		$result = $this->execute('UNSELECT');

		if ($result->isOk()) {
			$this->selectedMailbox = null;
		}

		return $result->isOk();
	}

	/**
	 * The response to the last command, eg. for the reason the server refused it
	 */
	public function getLastResponse(): ?CommandResponse {
		return $this->lastResponse;
	}

	/**
	 * Set the selected mailbox, for a client that selects mailboxes with {@see sendCommand()}
	 *
	 * @param string|null $name The name of the mailbox, null when none is selected
	 */
	public function setSelectedMailbox(?string $name): void {
		$this->selectedMailbox = $name;
	}

	/**
	 * Get the name of the selected mailbox
	 */
	public function getSelectedMailbox(): ?string {
		return $this->selectedMailbox;
	}

	/**
	 * Get the root mailboxes
	 * 
	 * {@see Mailbox::getChildren()}
	 * 
	 * @return Mailbox[]
	 * @throws Exception
	 */
	public function getMailboxes(bool $subscribedOnly = true): array {
		return (new Mailbox($this))->getChildren($subscribedOnly);
	}

	/**
	 * Get the namespaces: where the personal mailboxes, the mailboxes of other users and the shared mailboxes are
	 *
	 * eg. * NAMESPACE (("" "/")) (("Other Users/" "/")) (("Shared/" "/"))
	 *
	 * @link https://tools.ietf.org/html/rfc2342
	 * @return array{personal: array{prefix: string, delimiter: string|null}[], other: array{prefix: string, delimiter: string|null}[], shared: array{prefix: string, delimiter: string|null}[]}|false
	 *   False when the server has no NAMESPACE, then all mailboxes are personal
	 * @throws Exception
	 */
	public function getNamespaces(): array|false {
		if (!$this->hasCapability('NAMESPACE')) {
			return false;
		}

		$result = $this->execute('NAMESPACE');
		$response = $result->find('NAMESPACE')[0] ?? null;
		if (!$result->isOk() || !isset($response)) {
			return false;
		}

		$namespaces = [];
		foreach (['personal', 'other', 'shared'] as $i => $kind) {
			$namespaces[$kind] = [];
			// NIL when there are none
			$group = $response->tokens[$i + 1] ?? null;
			foreach (is_array($group) ? $group : [] as $namespace) {
				if (is_array($namespace) && is_string($namespace[0] ?? null)) {
					$namespaces[$kind][] = [
						'prefix' => Utils::utf7Decode($namespace[0]),
						'delimiter' => is_string($namespace[1] ?? null) ? $namespace[1] : null
					];
				}
			}
		}
		return $namespaces;
	}

	/**
	 * Get all mailboxes, of every level, with their roles and whether they are subscribed
	 *
	 * @see Mailbox::listAll()
	 * @param string[] $status Status items to get too, eg. ['messages', 'unseen']
	 * @return Mailbox[]
	 * @throws Exception
	 */
	public function getAllMailboxes(array $status = []): array {
		return Mailbox::listAll($this, $status);
	}

	/**
	 * Create a new mailbox
	 *
	 * @throws Exception
	 */
	public function createMailbox(string $name, bool $subscribe = true): Mailbox {
	
		$result = $this->execute('CREATE "' . Utils::escape(Utils::utf7Encode($name)) . '"');
		
		if (!$result->isOk()) {
			throw new Exception($result->getStatusText());
		}
		
		$mailbox = Mailbox::findByName($this, $name);
		if (!$mailbox) {
			throw new Exception("Error finding mailbox after create !?");
		}
		
		if ($subscribe) {
			$mailbox->subscribe();
		}
		
		return $mailbox;
	}

}
