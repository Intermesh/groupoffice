<?php

namespace go\base\mail\imap;

/**
 * Records the traffic on an IMAP connection, for replay in {@see \go\base\mail\ImapReplayTest}
 *
 * Start it after the login, so the transcript doesn't contain STARTTLS or credentials. It reads the socket above
 * the TLS layer, so it sees plain text on SSL and STARTTLS connections too.
 */
class ImapRecorder
{
	/**
	 * @var array<array{0: string, 1: string}> Direction ('C' or 'S') and data. Consecutive data in the same direction
	 * is merged, so the entries alternate between client and server.
	 */
	private array $transcript = [];

	/**
	 * Start recording the traffic on a connected socket
	 *
	 * @param resource $socket
	 * @return resource The stream to use instead of the socket
	 */
	public function attach($socket)
	{
		return ImapRecordingStream::wrap($socket, $this);
	}

	/**
	 * Called by {@see ImapRecordingStream} for every chunk of data
	 */
	public function add(string $direction, string $data): void
	{
		if ($data === '') {
			return;
		}
		$last = count($this->transcript) - 1;
		if ($last >= 0 && $this->transcript[$last][0] === $direction) {
			$this->transcript[$last][1] .= $data;
		} else {
			$this->transcript[] = [$direction, $data];
		}
	}

	/**
	 * @return array<array{0: string, 1: string}>
	 */
	public function getTranscript(): array
	{
		return $this->transcript;
	}

	/**
	 * Write a transcript as JSON lines. Data that isn't valid UTF-8 is stored base64 encoded.
	 */
	public static function writeTranscript(string $file, array $transcript): void
	{
		$lines = [];
		foreach ($transcript as [$direction, $data]) {
			$entry = mb_check_encoding($data, 'UTF-8') ? ['d' => $direction, 't' => $data] : ['d' => $direction, 'b64' => base64_encode($data)];
			$lines[] = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
		}
		file_put_contents($file, implode("\n", $lines) . "\n");
	}

	/**
	 * Read a transcript written by {@see writeTranscript()}
	 *
	 * @return array<array{0: string, 1: string}>
	 */
	public static function readTranscript(string $file): array
	{
		$transcript = [];
		foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
			$entry = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
			$transcript[] = [$entry['d'], isset($entry['b64']) ? base64_decode($entry['b64']) : $entry['t']];
		}
		return $transcript;
	}
}
