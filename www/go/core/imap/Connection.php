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

	private bool $authenticated = false;
	
	const DEBUG_TYPE_IMAP = 'imap';

	/**
	 * Use start tls
	 */
	private bool $starttls = false;

	/**
	 * The capabilities, eg. "CAPABILITY IMAP4rev1 SORT QUOTA"
	 */
	private ?string $capability = null;

	/**
	 * the selected mailbox name
	 */
	private ?string $selectedMailbox = null;

	/**
	 * Set to the last reponse line.
	 * 
	 * eg. 
	 * 
	 * A3 OK Status completed
	 */
	public string|false|null $lastCommandStatus = null;

	public ?string $connectError = null;

	public ?int $connectErrorNo = null;

	private int $commandCount = 0;

	/**
	 * Connects to the IMAP server
	 * 
	 * @param string $server eg. imap.example.com
	 * @param int $port The port to connect to
	 * @param bool $ssl Use SSL encryption. Use {@see startTLS()} for TLS encryption
	 * @param int $timeout The connection timeout
	 * @return string|false The greeting of the server, or false when the connection failed
	 */
	public function connect(string $server, int $port = 143, bool $ssl = false, int $timeout = 25, bool $ignoreInvalidCertificates = false): string|false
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

		$remote = ($ssl ? 'ssl://' : '') . $server . ":" . $port;

		go()->debug("Connection to " . $remote);

		try {
			$this->handle = stream_socket_client($remote, $this->connectErrorNo, $this->connectError, $timeout, STREAM_CLIENT_CONNECT, $streamContext);
		} catch (ErrorException $e) {
			go()->debug($e->getMessage());
		}

		if (!is_resource($this->handle)) {
			$this->handle = null;
			go()->debug("Connection to " . $remote . " failed " . $this->connectError);
			return false;
		}		
	
		return fgets($this->handle, 8192);
	}

	/**
	 * Enable TLS encryption
	 *
	 * @throws Exception
	 */
	public function startTLS(): bool
	{
		$this->sendCommand("STARTTLS");
		$response = $this->getResponse();

		if (!$response['success']) {
			return false;
		}

		if (!stream_socket_enable_crypto($this->handle, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
			return false;
		}

		go()->debug("TLS Crypto enabled");

		// the server may announce other capabilities on the encrypted connection
		$this->capability = null;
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
		if (!is_resource($this->handle)) {
			return false;
		}

		$this->sendCommand("LOGOUT");
		$this->authenticated = false;
		$this->getResponse();
		return true;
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
	 * @throws Exception
	 */
	public function authenticate(string $username, string $password): bool {

		$this->sendCommand('LOGIN "' . Utils::escape($username) . '" "' . Utils::escape($password) . '"');

		$response = $this->getResponse();
		
		//returns A1 OK lastly on success
		$this->authenticated = (bool) $response['success'];
		
		// eg. A1 OK [CAPABILITY IMAP4rev1 SORT] Logged in
		if ($this->authenticated && is_string($response['status']) && ($startpos = strpos($response['status'], 'CAPABILITY')) !== false) {
			$endpos = strpos($response['status'], ']', $startpos);
			if ($endpos) {
				$this->capability = substr($response['status'], $startpos, $endpos - $startpos);
			}
		}

		return $this->authenticated;
	}	
	
	/**
	 * Get the capabilities of the IMAP server. Useful to determine if the
	 * IMAP server supports server side sorting.
	 *
	 * @return string eg. "CAPABILITY IMAP4rev1 SORT QUOTA"
	 * @throws Exception
	 */
	public function getCapability(): string {
		if (!isset($this->capability)) {
			$this->sendCommand("CAPABILITY");
			$response = $this->getResponse();

			// eg. * CAPABILITY IMAP4rev1 SORT QUOTA
			$lines = array_merge(...$response['data']);
			$this->capability = trim(implode(' ', array_map(fn(string $line) => preg_replace('/^\* /', '', $line), $lines)));
		}		
		
		return $this->capability;
	}

	/**
	 * Check if the IMAP server has a particular capability.
	 * eg. QUOTA, ACL, LIST-EXTENDED etc.
	 *
	 * @throws Exception
	 */
	public function hasCapability(string $str): bool {
		return stripos($this->getCapability(), $str) !== false;
	}
	
	/**
	 * Send command to IMAP
	 * 
	 * eg. sendCommand("STATUS INBOX");
	 * 
	 * @param string $command The command without tag and CRLF
	 * @throws Exception
	 */
	public function sendCommand(string $command): bool {

		// Values like the username, password and mailbox names are put into commands. A CR, LF or NUL in such a
		// value would end the command and start a new one (IMAP command injection).
		if (strpbrk($command, "\r\n\0") !== false) {
			throw new Exception("INVALID IMAP INPUT DETECTED: command contains line breaks");
		}

		$tag = 'A' . $this->commandNumber();

		go()->debug('> ' . $tag . ' ' . self::maskCommand($command));

		return $this->fputs($tag . ' ' . $command . "\r\n");
	}

	/**
	 * Hide the password of a LOGIN command, so it's not written to the debug log
	 *
	 * @param string $command eg. LOGIN "user" "password"
	 * @return string eg. LOGIN "user" "***"
	 */
	public static function maskCommand(string $command): string
	{
		return preg_replace('/^(LOGIN\s+"(?:[^"\\\\]|\\\\.)*"\s+)"(?:[^"\\\\]|\\\\.)*"/i', '$1"***"', $command);
	}
	
	/**
	 * Write data to the IMAP stream
	 * 
	 * @throws Exception When the connection is lost
	 */
	public function fputs(string $str): bool {
		if (!is_resource($this->handle) || !@fputs($this->handle, $str)) {
			throw new Exception("Lost connection");
		}		
		return true;
	}
	
	/**
	 * Reads a single line from the IMAP server
	 *
	 * @param int $length See {@see fgets()}
	 * @return string|false False when nothing could be read
	 */
	public function readLine(int $length = 8192, bool $debug = true): string|false {
		if ($length == 0) {
			return '';
		}

		if (!is_resource($this->handle)) {
			return false;
		}
		
		$line = fgets($this->handle, $length);

		if ($debug) {
			go()->debug('< ' . $line);	
		}

		return $line;
	}

	/**
	 * Returns text response in array
	 * 
	 * @param Streamer|null $streamer Optionally a Streamer object can be passed to stream literal data to a file or
	 *   output for memory efficiency.
	 * @return array IMAP server response
	 * 
	 * ```````````````````````````````````````````````````````````````````````````
	 * [
	 *   'success'=>true, //Was the command successful?
	 *   'status'=>'A3 OK Status completed'
	 *   'data'=>[] //lines returned by IMAP
	 * ]
	 * ```````````````````````````````````````````````````````````````````````````
	 *
	 * @throws Exception When the connection breaks off in a literal
	 */
	public function getResponse(?Streamer $streamer = null): array {

		$response = [];
		$responses = [];
		
		$lastCommandTag = 'A' . $this->commandCount . ' ';

		$data = "";
		$success = null;
		
		do {
			$chunk = $this->readLine();
			$commandEnd = $chunk === false || str_starts_with($chunk, $lastCommandTag);
			
			if ($commandEnd) {
				if (!empty($data)) {
					$response[] = trim($data);
				}
				$responses[] = $response;
				$response = [];

				$success = $chunk !== false && stripos($chunk, $lastCommandTag . 'OK') !== false;
				$this->lastCommandStatus = $chunk;
			} else {
				if (str_starts_with($chunk, '*') && !empty($data)) {
					//untagged response
					$response[] = trim($data);
					$responses[] = $response;
					$response = [];
					$data = "";
				}

				//check for literal {<SIZE>}
				$trimmedData = trim($chunk);

				if (str_ends_with($trimmedData, '}') && ($startpos = strrpos($trimmedData, ' {'))) {
					$size = substr($trimmedData, $startpos + 2, -1);
					$chunk = substr(rtrim($chunk), 0, -(strlen($size) + 2));
					$chunk .= '"' . $this->getLiteralDataResponse((int) $size, $streamer) . '"';
				}
				
				$data .= $chunk;
			}
		} while (!$commandEnd);

		return ['success' => $success, 'status' => $this->lastCommandStatus, 'data' => $responses];
	}

	/**
	 * Read literal data, like an attachment
	 * 
	 * Optionally a Streamer object can be passed to stream it to a file or output for memory efficiency.
	 * 
	 * eg.:
	 * 
	 * A12 UID FETCH 13 BODY.PEEK[1.2]
	 * * 13 FETCH (UID 13 BODY[1.2] {312}
	 * <html>
	 * .. more data...
	 * </html>
	 * )
	 * 
	 * @param int $size The size of the literal in bytes
	 * @return string|true The data, or true when it was streamed
	 * @throws Exception When the connection breaks off before the end of the literal
	 */
	private function getLiteralDataResponse(int $size, ?Streamer $streamer = null): string|true {

		go()->debug('< .. DATA OMITTED FROM LOG ...');	

		$readLength = 0;
		$data = "";

		while ($readLength < $size) {
			// fgets() reads length - 1 bytes, so read one more than what is left
			$line = $this->readLine(min(8192, $size - $readLength) + 1, false);
			if ($line === false) {
				$this->closeSocket();
				throw new Exception("The connection broke off after " . $readLength . " of " . $size . " bytes of a literal");
			}

			$readLength += strlen($line);

			if (isset($streamer)) {
				$streamer->put($line);
			} else {
				$data .= $line;
			}
		}

		if (isset($streamer)) {
			$streamer->finish();
			return true;
		}
		return $data;
	}

	/**
	 * Close the socket without the LOGOUT exchange
	 */
	private function closeSocket(): void
	{
		if (is_resource($this->handle)) {
			@fclose($this->handle);
		}
		$this->handle = null;
		$this->authenticated = false;
	}

	private function commandNumber(): int {
		return ++$this->commandCount;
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

		$this->sendCommand('GETQUOTAROOT "INBOX"');
		$res = $this->getResponse();
		if (!$res['success']) {
			return false;
		}

		foreach ($res['data'] as $response) {
			foreach ($response as $line) {
				// eg. * QUOTA "" (STORAGE 10 512)
				if (preg_match('/\(.*STORAGE\s+(\d+)\s+(\d+)/i', $line, $matches)) {
					return [
						'usage' => (int) $matches[1],
						'limit' => (int) $matches[2]
					];
				}
			}
		}
		return false;
	}

	/**
	 * Select a mailbox on the server
	 * 
	 * @return array {@see getResponse()}
	 * @throws Exception
	 */
	public function selectMailbox(string $name): array {
		$this->sendCommand('SELECT "' . Utils::escape(Utils::utf7Encode($name)) . '"');

		$responses = $this->getResponse();

		if ($responses['success']) {
			$this->selectedMailbox = $name;
		}
		
		return $responses;
	}

	/**
	 * Close the selected mailbox without expunging it
	 *
	 * @throws Exception
	 */
	public function unselectMailbox(): bool {
		$this->sendCommand('UNSELECT');

		$response = $this->getResponse();

		if ($response['success']) {
			$this->selectedMailbox = null;
		}

		return (bool) $response['success'];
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
	 * Create a new mailbox
	 *
	 * @throws Exception
	 */
	public function createMailbox(string $name, bool $subscribe = true): Mailbox {
	
		$this->sendCommand('CREATE "' . Utils::escape(Utils::utf7Encode($name)) . '"');

		$response = $this->getResponse();
		
		if (!$response['success']) {
			throw new Exception((string) $response['status']);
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
