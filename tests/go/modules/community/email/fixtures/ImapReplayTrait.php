<?php

namespace go\modules\community\email;

use go\base\mail\imap\ReplayServer;

/**
 * Lets the account of {@see AccountFixtureTrait} connect to a server that plays an IMAP transcript
 *
 * Without {@see serve()} the account points to a closed port, so a test proves that nothing connects.
 */
trait ImapReplayTrait
{
	private ?ReplayServer $server = null;

	private int $tag = 1;

	/**
	 * A command of the client and the answer of the server
	 *
	 * @param string $untagged The untagged responses before the tagged one, each ending in CRLF
	 */
	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	private function select(string $name, int $exists = 3): array
	{
		return $this->command('SELECT "' . $name . '"', "* $exists EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed');
	}

	/**
	 * Let the account connect to a server that plays the transcript after the login
	 *
	 * @param \Closure(): array $commands The commands after the login, see {@see command()}
	 */
	private function serve(\Closure $commands, string $capabilities = 'IMAP4rev1 UIDPLUS MOVE'): void
	{
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', "* OK IMAP test server ready\r\n"], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY $capabilities] Logged in\r\n"]],
			$commands(),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
		));
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
	}

	/**
	 * Check that the server played the whole transcript, up to the logout
	 */
	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	private function stopServer(): void
	{
		$this->server?->stop();
		$this->server = null;
	}
}
