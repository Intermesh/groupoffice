<?php

namespace go\core\imap;

/**
 * The network connection of a client of a line based protocol like IMAP or ManageSieve: it opens the socket, enables
 * TLS, writes and closes, and reads through its {@see StreamReader} and {@see Tokenizer}
 *
 * ```
 * $socket = Socket::open('tls://imap.example.com:993', 25, false, 30, $error);
 * $socket->write("A1 CAPABILITY\r\n");
 * $response = $socket->tokenizer->readResponse();
 * $socket->close();
 * ```
 *
 * A write that fails closes the socket and throws a {@see ConnectionLostException}, like the reader does when the
 * connection breaks off while reading.
 */
final class Socket
{
	public readonly StreamReader $reader;

	public readonly Tokenizer $tokenizer;

	/**
	 * @param resource|null $handle Null after {@see close()}
	 */
	private function __construct(private mixed $handle, private readonly string $remote, float $readTimeout)
	{
		$this->reader = new StreamReader($handle, $readTimeout);
		$this->tokenizer = new Tokenizer($this->reader);
	}

	/**
	 * Connect to a server
	 *
	 * @param string $remote For example "tcp://mail.example.com:4190" or "ssl://mail.example.com:993"
	 * @param int $timeout Seconds to wait for the connection
	 * @param bool $ignoreInvalidCertificates Accept self signed and other invalid certificates, for TLS from the start
	 *   and with {@see enableTls()}
	 * @param float $readTimeout Seconds to wait for data from the server before the connection counts as lost
	 * @param string|null $error Set to the reason when the server can't be reached
	 * @param int|null $errorNo Set to the error number of the system, or 0
	 * @return self|null Null when the server can't be reached
	 */
	public static function open(string $remote, int $timeout, bool $ignoreInvalidCertificates, float $readTimeout, ?string &$error = null, ?int &$errorNo = null): ?self
	{
		$options = [];
		if ($ignoreInvalidCertificates) {
			$options['ssl'] = ['allow_self_signed' => true, 'verify_peer' => false, 'verify_peer_name' => false];
		}

		$error = null;
		$errorNo = 0;
		$message = '';
		$handle = null;
		try {
			$handle = stream_socket_client($remote, $errorNo, $message, $timeout, STREAM_CLIENT_CONNECT, stream_context_create($options));
		} catch (\ErrorException $e) {
			$message = $message ?: $e->getMessage();
		}
		if (!is_resource($handle)) {
			$error = $message ?: "Could not connect";
			go()->debug("Connection to " . $remote . " failed: " . $error);
			return null;
		}
		go()->debug("Connected to " . $remote);
		return new self($handle, $remote, $readTimeout);
	}

	/**
	 * Use a stream that is open already, for example one end of {@see stream_socket_pair()} in a test
	 *
	 * @param resource $stream
	 * @param string $remote The name of the other end, for messages
	 */
	public static function fromStream(mixed $stream, string $remote, float $readTimeout = 30): self
	{
		return new self($stream, $remote, $readTimeout);
	}

	/**
	 * Encrypt the connection, after the server agreed to STARTTLS
	 *
	 * @return bool False when the TLS handshake failed. The socket is closed then, as the server expects TLS.
	 */
	public function enableTls(): bool
	{
		try {
			$encrypted = is_resource($this->handle) && stream_socket_enable_crypto($this->handle, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
		} catch (\ErrorException $e) {
			go()->debug("TLS handshake with " . $this->remote . " failed: " . $e->getMessage());
			$encrypted = false;
		}
		if (!$encrypted) {
			$this->close();
			return false;
		}
		go()->debug("TLS enabled with " . $this->remote);
		return true;
	}

	/**
	 * Write all the data, also when the socket takes it in parts
	 *
	 * @throws ConnectionLostException When the connection broke off. The socket is closed.
	 */
	public function write(string $data): void
	{
		while ($data !== '') {
			$written = false;
			if (is_resource($this->handle)) {
				try {
					$written = @fwrite($this->handle, $data);
				} catch (\ErrorException) {
				}
			}
			if ($written === false || $written === 0) {
				$this->close();
				throw new ConnectionLostException("The connection to " . $this->remote . " broke off");
			}
			$data = substr($data, $written);
		}
	}

	/**
	 * Whether the socket is open: false after {@see close()}, and after the reader or a write closed a connection that
	 * broke off
	 */
	public function isOpen(): bool
	{
		return is_resource($this->handle);
	}

	/**
	 * Close the socket, without a logout
	 */
	public function close(): void
	{
		$this->reader->close();
		if (is_resource($this->handle)) {
			@fclose($this->handle);
		}
		$this->handle = null;
	}
}
