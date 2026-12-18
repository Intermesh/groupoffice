<?php

namespace go\base\mail\imap;

/**
 * Runs replay-server.php in a separate process for a test
 */
class ReplayServer
{
	/** @var resource */
	private $process;
	private array $pipes = [];
	private string $logFile;
	private ?string $transcriptFile = null;

	public readonly int $port;

	/**
	 * Start a server for a transcript file
	 *
	 * @param bool $scripted The transcript contains the greeting and the login, see replay-server.php
	 * @throws \RuntimeException when the server doesn't start
	 */
	public function __construct(string $transcriptFile, bool $scripted = false)
	{
		$this->logFile = tempnam(sys_get_temp_dir(), 'imapreplay');
		$command = [PHP_BINARY, __DIR__ . '/replay-server.php', $transcriptFile, $this->logFile];
		if ($scripted) {
			$command[] = 'scripted';
		}
		$this->process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
		$port = (int) fgets($this->pipes[1]);
		if ($port === 0) {
			// Only read stderr when the server stopped: while it runs, reading waits until it ends
			$error = stream_get_contents($this->pipes[2]);
			$this->stop();
			throw new \RuntimeException('The IMAP replay server did not start: ' . $error);
		}
		$this->port = $port;
	}

	/**
	 * Start a server for a transcript written in a test
	 *
	 * @param array<array{0: string, 1?: string}> $transcript Action and data, see replay-server.php
	 */
	public static function forTranscript(array $transcript, bool $scripted = true): self
	{
		$file = tempnam(sys_get_temp_dir(), 'imaptranscript');
		ImapRecorder::writeTranscript($file, array_map(fn($entry) => [$entry[0], $entry[1] ?? ''], $transcript));
		$server = new self($file, $scripted);
		$server->transcriptFile = $file;
		return $server;
	}

	/**
	 * Wait for the server to end and return its log: "replay complete", or "mismatch" with the details
	 */
	public function finish(): string
	{
		proc_close($this->process);
		$this->process = null;
		$log = file_get_contents($this->logFile);
		$this->stop();
		return $log;
	}

	/**
	 * Stop the server and remove its files
	 */
	public function stop(): void
	{
		foreach ($this->pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		$this->pipes = [];
		if (is_resource($this->process)) {
			proc_terminate($this->process);
			proc_close($this->process);
		}
		$this->process = null;
		foreach ([$this->logFile, $this->transcriptFile] as $file) {
			if (isset($file) && file_exists($file)) {
				unlink($file);
			}
		}
	}

	public function __destruct()
	{
		$this->stop();
	}
}
