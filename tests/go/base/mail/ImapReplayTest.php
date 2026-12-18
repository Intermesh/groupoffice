<?php

namespace go\base\mail;

use go\base\mail\imap\ImapScenario;
use go\base\mail\imap\ReplayServer;
use GO\Base\Mail\CoreImap;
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
	private ?ReplayServer $server = null;

	protected function tearDown(): void
	{
		$this->server?->stop();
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

		$this->server = new ReplayServer($folder . '/transcript.jsonl');

		ImapScenario::reset();
		// a recording is replayed with the client it was made with
		$imap = ($meta['client'] ?? 'legacy') === 'core' ? new CoreImap() : new Imap();
		$this->assertTrue($imap->connect('127.0.0.1', $this->server->port, 'replay', 'replay'));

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

		$log = $this->server->finish();

		// The first command that differs explains the rest, so report that before anything else
		$this->assertStringContainsString("replay complete", $log, "The client didn't send the same commands as in the recording:\n" . $log);
		if ($error) {
			throw $error;
		}
		$this->assertSame($expected, json_decode(json_encode($results, JSON_THROW_ON_ERROR), true));
	}
}
