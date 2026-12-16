<?php

namespace GO\Base\Mail;

use GO\Base\Fs\File;
use GO\Base\Mail\Exception\ImapAuthenticationFailedException;
use GO\Base\Mail\Exception\ImapConnectionLostException;
use GO\Base\Mail\Exception\ImapNoResponseException;
use GO\Base\Mail\Exception\ImapTimeLimitException;
use go\core\ErrorHandler;
use go\core\imap\Connection;
use go\core\imap\ConnectionLostException;
use go\core\imap\Mailbox;
use go\core\imap\NoResponseException;
use go\core\imap\ParseException;
use go\core\imap\Streamer;
use go\core\imap\TimeLimitException;

/**
 * The IMAP client of GroupOffice, talking to the server through {@see Connection}
 *
 * The connection sends the commands, logs in and reads the responses: it handles literals, timeouts, the end of the
 * session and XOAUTH2. The methods of {@see Imap} still parse the responses, from the raw data the connection read,
 * so they return exactly what they did before.
 */
class CoreImap extends Imap
{
	private ?Connection $connection = null;

	private ?string $accessToken = null;

	/**
	 * The raw data of a message part, read by {@see get_message_part_line()}
	 *
	 * @var resource|null
	 */
	private mixed $messagePart = null;

	/**
	 * The authentication methods this client supports
	 */
	const AUTH_METHODS = ['plain', 'googleoauth2', 'azure'];

	/**
	 * Whether this client supports the authentication method
	 *
	 * @param string $auth eg. "plain" or "azure", see {@see connect()}
	 */
	public static function supports(string $auth): bool
	{
		return in_array(strtolower($auth), self::AUTH_METHODS, true);
	}

	public function connect(string $server, int $port, string $username, string $password, bool $ssl = false, bool $starttls = false, string $auth = 'plain', ?string $token = null): bool
	{
		$auth = strtolower($auth);
		if (!self::supports($auth)) {
			throw new \LogicException("The IMAP authentication method " . $auth . " isn't supported by " . self::class);
		}
		if ($this->connection?->isConnected()) {
			$this->closeSocket();
		}

		$this->server = $server;
		$this->port = $port;
		$this->username = $username;
		$this->password = $password;
		$this->ssl = $ssl;
		$this->starttls = $starttls;
		$this->auth = $auth;
		if (isset($token)) {
			$this->accessToken = $token;
		}

		$connection = new Connection();
		$connection->setLoginTimeout($this->loginTimeout);
		if (!$connection->connect($server, $port, $ssl, 10, (bool) $this->ignoreInvalidCertificates)) {
			throw new \Exception('Failed to open socket #' . $connection->connectErrorNo . '. ' . $connection->connectError);
		}
		$this->connection = $connection;
		$this->command_count = 0;

		try {
			if ($starttls && !$connection->startTLS()) {
				throw new \Exception("Failed to enable TLS");
			}
			$authed = $auth === 'plain'
				? $connection->authenticate($username, $password)
				: $connection->authenticateXOAuth2($username, (string) $this->accessToken);
		} catch (NoResponseException $e) {
			$this->closeSocket();
			throw new ImapNoResponseException($e->getMessage(), 0, $e);
		} catch (ConnectionLostException|TimeLimitException|ParseException $e) {
			$this->closeSocket();
			throw new ImapConnectionLostException($e->getMessage(), 0, $e);
		} catch (\Throwable $e) {
			$this->closeSocket();
			throw $e;
		}
		$this->command_count = $connection->getCommandCount();
		// the capabilities as this client sees them, with the ones turned off in the config
		$connection->setCapabilityCheck(fn(string $capability): bool => $this->has_capability($capability));

		if (!$authed) {
			$this->errors[] = (string) $connection->getLoginError();
			ErrorHandler::log("IMAP AUTHENTICATION FAILED: " . $connection->getLoginError());
			$this->closeSocket();
			throw new ImapAuthenticationFailedException('Authentication failed for user ' . $username . ' on IMAP server ' . $this->server);
		}
		return true;
	}

	public function checkConnection(): bool
	{
		if ($this->connection?->isAuthenticated()) {
			return true;
		}
		$this->closeSocket();
		return $this->connect($this->server, $this->port, $this->username, $this->password, $this->ssl, $this->starttls, $this->auth);
	}

	public function disconnect(): bool
	{
		if (!$this->connection?->isConnected()) {
			return false;
		}
		try {
			$this->connection->disconnect();
		} finally {
			$this->closeSocket();
		}
		foreach ($this->errors as $error) {
			error_log("IMAP error " . $this->username . '@' . $this->server . ': ' . (is_array($error) ? json_encode($error) : $error));
		}
		return true;
	}

	protected function closeSocket(): void
	{
		$this->connection?->close();
		$this->closeMessagePart();
		parent::closeSocket();
	}

	/**
	 * Send a command
	 *
	 * @param string $command The command with CRLF and without tag
	 * @param bool|null $piped Not supported
	 * @throws \Exception
	 */
	public function send_command(string $command, ?bool $piped = false)
	{
		if ($piped) {
			throw new \LogicException("Piped commands aren't supported");
		}
		$this->assertSingleLineCommand($command);
		$this->sendCommand(substr($command, 0, -2));
	}

	/**
	 * Send a command through the connection, keeping the tags of both clients the same
	 *
	 * @param string $command Without tag and CRLF
	 * @param string|resource|null $literal Data to send as a literal after the command, see {@see Connection::sendCommand()}
	 * @throws ImapConnectionLostException
	 */
	private function sendCommand(string $command, mixed $literal = null): void
	{
		if (!$this->connection?->isConnected()) {
			throw new ImapConnectionLostException("Lost connection to " . $this->server);
		}
		$this->connection->setCommandCount(max($this->command_count, $this->connection->getCommandCount()));
		$this->connection->setResponseTimeLimit($this->responseTimeLimit);
		try {
			$tag = $this->connection->sendCommand($command, $literal);
		} catch (ConnectionLostException $e) {
			$this->closeSocket();
			throw new ImapConnectionLostException("Lost connection to " . $this->server, 0, $e);
		} finally {
			$this->command_count = $this->connection?->getCommandCount() ?? $this->command_count + 1;
		}
		$this->lastCommand = $tag . ' ' . $command . "\r\n";
	}

	/**
	 * Run a function with the connection, eg. a method of {@see Mailbox}, keeping the tags of both clients the same
	 *
	 * @template T
	 * @param \Closure(): T $fn
	 * @return T
	 * @throws ImapConnectionLostException|ImapTimeLimitException
	 */
	private function useConnection(\Closure $fn): mixed
	{
		if (!$this->connection?->isConnected()) {
			throw new ImapConnectionLostException("Lost connection to " . $this->server);
		}
		$this->connection->setCommandCount(max($this->command_count, $this->connection->getCommandCount()));
		$this->connection->setResponseTimeLimit($this->responseTimeLimit);
		try {
			return $fn();
		} catch (TimeLimitException $e) {
			$this->closeSocket();
			throw new ImapTimeLimitException("The IMAP server didn't complete its response within " . $this->responseTimeLimit . " seconds", 0, $e);
		} catch (ConnectionLostException|ParseException $e) {
			$this->closeSocket();
			throw new ImapConnectionLostException($e->getMessage(), 0, $e);
		} finally {
			$this->command_count = max($this->command_count, $this->connection?->getCommandCount() ?? 0);
		}
	}

	/**
	 * Keep the reason the server refused the last command, for {@see last_error()}
	 */
	private function addLastError(): void
	{
		$response = $this->connection?->getLastResponse();
		if (isset($response) && !$response->isOk()) {
			$this->errors[] = $response->getStatusText();
		}
	}

	/**
	 * The selected mailbox
	 *
	 * @return Mailbox|null Null when no mailbox is selected
	 */
	private function getSelectedMailbox(): ?Mailbox
	{
		if (!$this->selected_mailbox || !isset($this->connection)) {
			return null;
		}
		// not the number of messages: it isn't updated when the mailbox was selected already
		return Mailbox::forName($this->connection, $this->selected_mailbox['name']);
	}

	public function select_mailbox(string $mailbox_name = 'INBOX')
	{
		$result = parent::select_mailbox($mailbox_name);
		if ($mailbox_name !== '') {
			// a failed SELECT closes the mailbox that was selected
			$this->connection?->setSelectedMailbox($result ? $mailbox_name : null);
			if (!$result) {
				$this->selected_mailbox = false;
			}
		}
		return $result;
	}

	/**
	 * Move messages from the selected mailbox to another mailbox
	 *
	 * Uses MOVE when the server has it, otherwise the messages are copied and deleted.
	 *
	 * @param array $uids
	 * @param string $mailbox
	 * @param bool $expunge Without expunge the messages are copied and keep the \Deleted flag
	 * @return bool
	 * @throws \Exception
	 */
	public function move(array $uids, $mailbox = 'INBOX', $expunge = true)
	{
		$selected = $this->getSelectedMailbox();
		if (!isset($selected)) {
			return parent::move($uids, $mailbox, $expunge);
		}
		$this->clean($mailbox, 'mailbox');
		if ($this->useConnection(fn() => $selected->moveMessages($uids, $mailbox, (bool) $expunge)) === false) {
			$this->addLastError();
			return false;
		}
		return true;
	}

	/**
	 * Copy messages from the selected mailbox to another mailbox
	 *
	 * @param array $uids
	 * @param string $mailbox
	 * @return bool
	 * @throws \Exception
	 */
	public function copy(array $uids, $mailbox = 'INBOX'): bool
	{
		$selected = $this->getSelectedMailbox();
		if (!isset($selected)) {
			return parent::copy($uids, $mailbox);
		}
		$this->clean($mailbox, 'mailbox');
		if ($this->useConnection(fn() => $selected->copyMessages($uids, $mailbox)) === false) {
			$this->addLastError();
			return false;
		}
		return true;
	}

	/**
	 * Set or clear flags of messages in the selected mailbox, see {@see Imap::set_message_flag()}
	 *
	 * @param array $uids
	 * @param string $flags eg. "\Seen" or "\Deleted \Seen"
	 * @param bool $clear
	 * @return bool
	 * @throws \InvalidArgumentException When a flag isn't a valid IMAP flag
	 * @throws \Exception
	 */
	public function set_message_flag(array $uids, string $flags, $clear = false): bool
	{
		$selected = $this->getSelectedMailbox();
		if (!isset($selected)) {
			return parent::set_message_flag($uids, $flags, $clear);
		}
		$flagList = preg_split('/\s+/', trim($flags), -1, PREG_SPLIT_NO_EMPTY);
		// like the old client, a refused STORE isn't kept for last_error()
		return $this->useConnection(fn() => $selected->setFlags($uids, $flagList, (bool) $clear));
	}

	/**
	 * Delete messages from the selected mailbox
	 *
	 * @param array $uids
	 * @param bool $expunge
	 * @return bool
	 * @throws \Exception
	 */
	public function delete(array $uids, $expunge = true)
	{
		$selected = $this->getSelectedMailbox();
		if (!isset($selected)) {
			return parent::delete($uids, $expunge);
		}
		if (!$this->useConnection(fn() => $selected->deleteMessages($uids, (bool) $expunge))) {
			$this->addLastError();
			return false;
		}
		return true;
	}

	/**
	 * Sort the selected mailbox
	 *
	 * The server sorts when it can. Otherwise the client fetches the sort keys, see {@see Mailbox::sort()}.
	 *
	 * @param string $sort eg. "ARRIVAL", "SUBJECT" or "THREAD_R"
	 * @param bool $reverse
	 * @param string|null $filter IMAP search criteria, "ALL" when empty
	 * @return array The UIDs, for threads see {@see Imap::sort_mailbox()}
	 * @throws \Exception
	 */
	public function sort_mailbox($sort = 'ARRIVAL', $reverse = false, $filter = 'ALL')
	{
		if (empty($filter)) {
			$filter = 'ALL';
		}
		$selected = $this->getSelectedMailbox();
		if (!isset($selected) || !in_array($sort, Mailbox::SORT_KEYS, true)) {
			// threads and the old sort keys like R_DATE
			return parent::sort_mailbox($sort, $reverse, $filter);
		}
		$this->clean(trim($filter), 'search_str');
		// the capabilities are cached before the connection uses them
		$this->get_capability();
		$this->connection->setClientSortOnDate(!empty(\GO::config()->imap_sort_on_date));

		$uids = $this->useConnection(fn() => $selected->sort($sort, (bool) $reverse, trim($filter)));
		if ($uids === false) {
			$this->addLastError();
			throw new \Exception("Sort error: " . $this->last_error());
		}
		$this->sort_count = count($uids);
		$this->allUids = $uids;
		return $uids;
	}

	public function search($terms): array
	{
		$selected = $this->getSelectedMailbox();
		if (!isset($selected)) {
			return parent::search($terms);
		}
		$this->clean($terms, 'search_str');
		$uids = $this->useConnection(fn() => $selected->search(trim($terms)));
		if ($uids === false) {
			$this->addLastError();
			return [];
		}
		return $uids;
	}

	/**
	 * Get the structure of a message, see {@see StructureArray}
	 *
	 * @param int|string $uid
	 * @return array Empty when the server didn't return it
	 * @throws \Exception
	 */
	public function get_message_structure($uid): array
	{
		$this->clean($uid, 'uid');
		$result = $this->useConnection(fn() => $this->connection->execute("UID FETCH " . $uid . " BODYSTRUCTURE"));
		if (!$result->isOk()) {
			$this->addLastError();
			return [];
		}
		foreach ($result->find('FETCH') as $response) {
			// the server may send other FETCH responses first, like a flags update of another message
			$items = $response->getFetchItems();
			if (is_array($items['BODYSTRUCTURE'] ?? null) && (!isset($items['UID']) || (string) $items['UID'] === (string) $uid)) {
				return StructureArray::fromTokens($items['BODYSTRUCTURE']);
			}
		}
		return [];
	}

	/**
	 * Read the response to the last command
	 *
	 * The connection reads the response. {@see ImapBase::get_response()} parses its raw data, so the result is the
	 * same as before.
	 *
	 * @throws ImapConnectionLostException|ImapTimeLimitException
	 */
	function get_response($max = false, $chunked = false, $line_length = 8192, $sort = false)
	{
		if (!$this->connection?->isConnected()) {
			return [];
		}

		$raw = '';
		$this->connection->setTap(function (string $data) use (&$raw): void {
			$raw .= $data;
		});
		$lost = null;
		try {
			$response = $this->connection->getResponse();
			if ($raw === '') {
				// the server refused a command with a literal before the literal was sent
				$raw = 'A' . $this->command_count . ' ' . $response->getStatusText() . "\r\n";
			}
		} catch (TimeLimitException $e) {
			$this->closeSocket();
			throw new ImapTimeLimitException("The IMAP server didn't complete its response within " . $this->responseTimeLimit . " seconds", 0, $e);
		} catch (ConnectionLostException|ParseException $e) {
			// parse what came, like the client did before: a BYE or a cut off response
			$lost = $e;
		} finally {
			$this->connection?->setTap(null);
		}

		$result = $this->parseResponse($raw, $max, $chunked, $line_length, $sort);
		if (isset($lost)) {
			$this->closeSocket();
		}
		return $result;
	}

	/**
	 * Parse the raw data of a response with {@see ImapBase::get_response()}
	 */
	private function parseResponse(string $raw, $max, $chunked, $line_length, $sort): array
	{
		$memory = fopen('php://memory', 'w+');
		fwrite($memory, $raw);
		rewind($memory);

		$responseTimeLimit = $this->responseTimeLimit;
		$this->handle = $memory;
		$this->responseTimeLimit = null;
		try {
			return parent::get_response($max, $chunked, $line_length, $sort);
		} finally {
			$this->responseTimeLimit = $responseTimeLimit;
			if (is_resource($memory)) {
				fclose($memory);
			}
			$this->handle = false;
		}
	}

	public function get_message_part_start($uid, $message_part = 0, ?bool $peek = false)
	{
		$this->closeMessagePart();
		$this->clean($uid, 'uid');

		$peek_str = $peek ? '.PEEK' : '';
		$this->send_command("UID FETCH $uid BODY" . $peek_str . "[" . (empty($message_part) ? '' : $message_part) . "]\r\n");

		// The part is kept in a temporary file from 2 MB, so a large attachment doesn't fill the memory
		$this->messagePart = fopen('php://temp/maxmemory:' . (2 * 1024 * 1024), 'w+');
		$streamer = new Streamer($this->messagePart);
		try {
			$response = $this->connection->getResponse($streamer);
		} catch (TimeLimitException $e) {
			$this->closeSocket();
			throw new ImapTimeLimitException("The IMAP server didn't complete its response within " . $this->responseTimeLimit . " seconds", 0, $e);
		} catch (ConnectionLostException|ParseException $e) {
			$this->closeSocket();
			throw new ImapConnectionLostException("The connection to " . $this->server . " broke off during a message part: " . $e->getMessage(), 0, $e);
		}
		if (!$response->isOk()) {
			$this->errors[] = $response->getStatusText() . ", Last command: " . trim($this->lastCommand);
			$this->closeMessagePart();
			return false;
		}

		$size = ftell($this->messagePart);
		rewind($this->messagePart);
		return $size ?: false;
	}

	public function get_message_part_line()
	{
		if (!isset($this->messagePart)) {
			return false;
		}
		$line = fgets($this->messagePart, 1024);
		if ($line === false) {
			$this->closeMessagePart();
		}
		return $line;
	}

	private function closeMessagePart(): void
	{
		if (is_resource($this->messagePart)) {
			fclose($this->messagePart);
		}
		$this->messagePart = null;
	}

	public function append_message($mailbox, $data, $flags = "", \DateTimeInterface|null $internalDate = null): bool
	{
		// Select the mailbox first so the UID can be predicted
		$this->select_mailbox($mailbox);

		$this->clean($mailbox, 'mailbox');
		$command = 'APPEND "' . $this->addslashes($this->utf7_encode($mailbox)) . '" (' . $flags . ')';
		if (isset($internalDate)) {
			$command .= ' "' . $internalDate->format("d-M-Y H:i:s O") . '"';
		}

		if ($data instanceof File) {
			// streamed, not read into memory
			$data = fopen($data->path(), 'rb');
			if ($data === false) {
				return false;
			}
		}
		try {
			$this->sendCommand($command, $data);
		} finally {
			if (is_resource($data)) {
				fclose($data);
			}
		}
		return $this->check_response($this->get_response(false, true), true);
	}

	public function append_start($mailbox, $size, $flags = "", \DateTimeInterface|null $internalDate = null): bool
	{
		throw new \LogicException("Use append_message()");
	}

	public function append_feed(string $string)
	{
		throw new \LogicException("Use append_message()");
	}

	public function append_end()
	{
		throw new \LogicException("Use append_message()");
	}
}
