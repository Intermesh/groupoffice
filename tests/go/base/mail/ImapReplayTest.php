<?php

namespace go\base\mail;

use go\base\mail\imap\ImapScenario;
use GO\Base\Mail\Imap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Replays recorded IMAP sessions against {@see Imap} and checks that it sends the same commands and returns the same
 * results as when the session was recorded
 *
 * The recordings in imap/recordings are made with imap/record.php against real servers. A difference means the client
 * now treats that server differently: check whether that is intended before you record the session again.
 */
class ImapReplayTest extends TestCase
{
	/** @var resource|null */
	private $process = null;
	private array $pipes = [];
	private ?string $logFile = null;

	protected function tearDown(): void
	{
		foreach ($this->pipes as $pipe) {
			if (is_resource($pipe)) {
				fclose($pipe);
			}
		}
		if (is_resource($this->process)) {
			proc_terminate($this->process);
			proc_close($this->process);
		}
		if (isset($this->logFile) && file_exists($this->logFile)) {
			unlink($this->logFile);
		}
	}

	public static function recordings(): array
	{
		$recordings = [];
		foreach (glob(__DIR__ . '/imap/recordings/*', GLOB_ONLYDIR) as $folder) {
			$recordings[basename($folder)] = [$folder];
		}
		return $recordings;
	}

	#[DataProvider('recordings')]
	public function testReplay(string $folder): void
	{
		$meta = json_decode(file_get_contents($folder . '/meta.json'), true, 512, JSON_THROW_ON_ERROR);
		$expected = json_decode(file_get_contents($folder . '/results.json'), true, 512, JSON_THROW_ON_ERROR);

		$port = $this->startServer($folder);

		ImapScenario::reset();
		$imap = new Imap();
		$this->assertTrue($imap->connect('127.0.0.1', $port, 'replay', 'replay'));

		// Continue as the client did after the login in the recording: the host name changes behaviour (Gmail), the
		// user name is part of cache keys and the command tags must match
		$imap->server = $meta['server'];
		$imap->username = $meta['username'];
		$imap->command_count = $meta['commandCount'];

		$error = null;
		try {
			$results = (new ImapScenario($imap))->run();
		} catch (\Throwable $error) {
		}

		proc_close($this->process);
		$this->process = null;
		$log = file_get_contents($this->logFile);

		// The first command that differs explains the rest, so report that before anything else
		$this->assertStringContainsString("replay complete", $log, "The client didn't send the same commands as in the recording:\n" . $log);
		if ($error) {
			throw $error;
		}
		$this->assertSame($expected, json_decode(json_encode($results, JSON_THROW_ON_ERROR), true));
	}

	private function startServer(string $folder): int
	{
		$this->logFile = tempnam(sys_get_temp_dir(), 'imapreplay');
		$this->process = proc_open(
			[PHP_BINARY, __DIR__ . '/imap/replay-server.php', $folder, $this->logFile],
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$this->pipes
		);
		$port = (int) fgets($this->pipes[1]);
		if ($port === 0) {
			// Only read stderr when the server stopped: while it runs, reading waits until it ends
			$this->fail('The IMAP replay server did not start: ' . stream_get_contents($this->pipes[2]));
		}
		return $port;
	}
}
