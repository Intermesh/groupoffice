<?php

namespace go\core\imap;

/**
 * Reads the responses from the socket of the IMAP server
 *
 * A read that gets nothing for the timeout closes the socket. With a deadline, a response that isn't complete in time
 * closes it too.
 */
final class StreamReader implements Reader
{
	private ?float $deadline = null;

	/**
	 * Whether the current wait ends at the deadline instead of after the timeout
	 */
	private bool $waitUntilDeadline = false;

	/**
	 * Gets every piece of data that is read, see {@see setTap()}
	 */
	private ?\Closure $tap = null;

	/**
	 * @param resource|null $handle Null after close()
	 * @param float $timeout Seconds to wait for data
	 */
	public function __construct(private mixed $handle, private float $timeout = 30)
	{
	}

	/**
	 * Set the seconds to wait for data
	 */
	public function setTimeout(float $timeout): void
	{
		$this->timeout = $timeout;
	}

	/**
	 * Close the socket when it reaches this time (microtime(true)) before the response is read, or null to wait for as
	 * long as data keeps coming
	 */
	public function setDeadline(?float $deadline): void
	{
		$this->deadline = $deadline;
	}

	/**
	 * Pass every piece of data that is read to this function, eg. to keep the raw response
	 *
	 * @param \Closure(string): void|null $tap
	 */
	public function setTap(?\Closure $tap): void
	{
		$this->tap = $tap;
	}

	public function readLine(): string|false
	{
		if (!$this->prepare()) {
			return false;
		}
		$line = fgets($this->handle);
		$this->assertNotTimedOut();
		if ($line !== false && isset($this->tap)) {
			($this->tap)($line);
		}
		return $line;
	}

	public function read(int $length): string|false
	{
		if (!$this->prepare()) {
			return false;
		}
		$data = fread($this->handle, max(1, $length));
		$this->assertNotTimedOut();
		if ($data !== false && isset($this->tap)) {
			($this->tap)($data);
		}
		return $data;
	}

	/**
	 * Wait until the server sends something, without closing the socket when it doesn't
	 *
	 * @param float $seconds The longest wait
	 * @return bool Whether there is data to read
	 */
	public function waitForData(float $seconds): bool
	{
		if (!is_resource($this->handle)) {
			return false;
		}
		// a stream with data in the buffer of PHP counts as readable too
		$read = [$this->handle];
		$write = $except = null;
		$seconds = max(0, $seconds);
		return @stream_select($read, $write, $except, (int) $seconds, (int) (fmod($seconds, 1) * 1000000)) > 0;
	}

	public function close(): void
	{
		if (is_resource($this->handle)) {
			@fclose($this->handle);
		}
		$this->handle = null;
	}

	/**
	 * Set the socket timeout to the time this read may take
	 *
	 * @return bool False when the socket is closed
	 * @throws TimeLimitException
	 */
	private function prepare(): bool
	{
		if (!is_resource($this->handle)) {
			return false;
		}
		$wait = $this->timeout;
		$this->waitUntilDeadline = false;
		if (isset($this->deadline)) {
			$left = $this->deadline - microtime(true);
			if ($left <= 0) {
				$this->exceedTimeLimit();
			}
			if ($left < $wait) {
				$wait = $left;
				$this->waitUntilDeadline = true;
			}
		}
		stream_set_timeout($this->handle, (int) $wait, (int) (fmod($wait, 1) * 1000000));
		return true;
	}

	/**
	 * @throws ReadTimeoutException|TimeLimitException
	 */
	private function assertNotTimedOut(): void
	{
		if (!is_resource($this->handle) || !stream_get_meta_data($this->handle)['timed_out']) {
			return;
		}
		if ($this->waitUntilDeadline) {
			$this->exceedTimeLimit();
		}
		$this->close();
		throw new ReadTimeoutException("The IMAP server didn't send anything for " . $this->timeout . " seconds");
	}

	/**
	 * @throws TimeLimitException
	 */
	private function exceedTimeLimit(): never
	{
		$this->close();
		throw new TimeLimitException("The IMAP server didn't complete its response within the time limit");
	}
}
