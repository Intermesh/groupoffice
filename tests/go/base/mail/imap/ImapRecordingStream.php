<?php

namespace go\base\mail\imap;

/**
 * Stream wrapper around a connected socket that gives a copy of all data to an {@see ImapRecorder}
 *
 * A stream filter can't be used for this: with a read filter PHP keeps reading until it has a whole chunk, so fgets()
 * on a socket waits for the read timeout when the server sends a short reply.
 */
class ImapRecordingStream
{
	const PROTOCOL = 'go-imap-recording';

	/** @var resource|null Set by PHP */
	public $context;

	/** @var resource */
	private $socket;

	private ImapRecorder $recorder;

	/**
	 * Wrap a socket. Use the returned stream instead of the socket from then on.
	 *
	 * @param resource $socket
	 * @return resource
	 */
	public static function wrap($socket, ImapRecorder $recorder)
	{
		if (!in_array(self::PROTOCOL, stream_get_wrappers())) {
			stream_wrapper_register(self::PROTOCOL, self::class);
		}
		$context = stream_context_create([self::PROTOCOL => ['socket' => $socket, 'recorder' => $recorder]]);
		return fopen(self::PROTOCOL . '://', 'r+', false, $context);
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
	{
		$options = stream_context_get_options($this->context)[self::PROTOCOL];
		$this->socket = $options['socket'];
		$this->recorder = $options['recorder'];
		return true;
	}

	public function stream_read(int $count): string|false
	{
		$data = fread($this->socket, $count);
		if ($data !== false) {
			$this->recorder->add('S', $data);
		}
		return $data;
	}

	public function stream_write(string $data): int
	{
		$written = fwrite($this->socket, $data);
		if ($written) {
			$this->recorder->add('C', substr($data, 0, $written));
		}
		return $written ?: 0;
	}

	public function stream_eof(): bool
	{
		return feof($this->socket);
	}

	public function stream_close(): void
	{
		fclose($this->socket);
	}

	public function stream_flush(): bool
	{
		return fflush($this->socket);
	}

	public function stream_set_option(int $option, int $arg1, ?int $arg2): bool
	{
		return match ($option) {
			STREAM_OPTION_READ_TIMEOUT => stream_set_timeout($this->socket, $arg1, $arg2 ?? 0),
			STREAM_OPTION_BLOCKING => stream_set_blocking($this->socket, (bool) $arg1),
			default => false,
		};
	}
}
