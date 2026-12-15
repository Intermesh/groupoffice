<?php
/**
 * IMAP server that replays a recording made with record.php
 *
 * Usage: php replay-server.php <recording folder> <logfile>
 * Prints the port it listens on. It accepts one connection, answers the greeting and any login with OK, and then
 * plays the transcript: it sends what the server sent and checks that the client sends exactly what it sent in the
 * recording. On the first difference it writes "mismatch" with the details to the log file and closes the
 * connection. When the client has sent everything and closed the connection, it writes "replay complete".
 * It stops after 60 seconds.
 */

require __DIR__ . '/ImapRecorder.php';

use go\base\mail\imap\ImapRecorder;

[, $folder, $logFile] = $argv;

$transcript = ImapRecorder::readTranscript($folder . '/transcript.jsonl');
$log = fopen($logFile, 'a');

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
	fwrite(STDERR, $errstr);
	exit(1);
}
$name = stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, strrpos($name, ":") + 1) . "\n");
fflush(STDOUT);

// Wait at most 60 seconds for the client
$client = false;
$end = time() + 60;
while (!$client && time() < $end) {
	$read = [$server];
	$write = $except = null;
	if (@stream_select($read, $write, $except, 1)) {
		$client = @stream_socket_accept($server, 0);
	}
}
if (!$client) {
	fwrite($log, "mismatch: the client didn't connect\n");
	exit(1);
}
stream_set_timeout($client, 10);

/**
 * Show data readably in the log, at most 2000 bytes of it
 */
function show(string $data): string
{
	$shown = strlen($data) > 2000 ? substr($data, 0, 2000) . '[... ' . (strlen($data) - 2000) . ' more bytes]' : $data;
	return '"' . addcslashes($shown, "\0..\37\"\\\177..\377") . '"';
}

function fail(string $message): never
{
	global $log, $client;
	fwrite($log, "mismatch: $message\n");
	@fwrite($client, "* BYE replay mismatch\r\n");
	fclose($client);
	exit(1);
}

/**
 * Read exactly $length bytes, or less when the client stops sending
 */
function readBytes($client, int $length): string
{
	$data = '';
	while (strlen($data) < $length) {
		$chunk = fread($client, $length - strlen($data));
		if ($chunk === false || $chunk === '') {
			if (feof($client) || stream_get_meta_data($client)['timed_out']) {
				break;
			}
			continue;
		}
		$data .= $chunk;
	}
	return $data;
}

// Before the recording: the greeting and the login
fwrite($client, "* OK IMAP replay server ready\r\n");
$login = fgets($client);
if (!$login || !preg_match('/^(\S+) (LOGIN|AUTHENTICATE) /i', $login, $matches)) {
	fail("expected a login, got " . show((string) $login));
}
fwrite($client, $matches[1] . " OK logged in\r\n");

foreach ($transcript as $i => [$direction, $data]) {
	if ($direction === 'S') {
		fwrite($client, $data);
		continue;
	}
	$received = readBytes($client, strlen($data));
	if ($received !== $data) {
		fail("transcript entry $i, the client sent something else\nexpected: " . show($data) . "\nreceived: " . show($received));
	}
}

$extra = readBytes($client, 1);
if ($extra !== '') {
	fail("the recording has ended, but the client sent " . show($extra . fread($client, 2000)));
}
fwrite($log, "replay complete\n");
fclose($client);
