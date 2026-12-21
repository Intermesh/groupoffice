<?php
/**
 * IMAP server that replays a transcript: a recording made with record.php, or one written by hand in a test
 *
 * Usage: php replay-server.php <transcript.jsonl> <logfile> [scripted]
 *
 * Prints the port it listens on and accepts one connection. Without "scripted" it answers the greeting and any login
 * with OK, as recordings start after the login. With "scripted" the transcript contains the greeting and the login.
 *
 * Then it plays the transcript entries:
 * - S:      send the data
 * - C:      check that the client sends exactly the data
 * - C~:     check that the next line the client sends matches the data, a regular expression, like a line with the time
 * - C.:     read the lines the client sends up to a line with a dot only, the end of an SMTP DATA, and check that they
 *           contain the data, for a mail with times and boundaries in it
 * - close:  close the connection
 * - wait:   send nothing more, and check that the client sends the data and then closes the connection
 * - accept: wait for the client to connect again
 *
 * On the first difference it writes "mismatch" with the details to the log file and closes the connection. When the
 * transcript has been played and the client closed the connection, it writes "replay complete". It gives up after
 * 60 seconds.
 */

require __DIR__ . '/ImapRecorder.php';

use go\base\mail\imap\ImapRecorder;

$transcriptFile = $argv[1];
$logFile = $argv[2];
$scripted = ($argv[3] ?? '') === 'scripted';

$transcript = ImapRecorder::readTranscript($transcriptFile);
$log = fopen($logFile, 'a');
$end = time() + 60;

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
	fwrite(STDERR, $errstr);
	exit(1);
}
$name = stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, strrpos($name, ":") + 1) . "\n");
fflush(STDOUT);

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
	if (is_resource($client)) {
		@fwrite($client, "* BYE replay mismatch\r\n");
		fclose($client);
	}
	exit(1);
}

/**
 * Wait for a connection
 *
 * @return resource
 */
function accept($server)
{
	global $end;
	while (time() < $end) {
		$read = [$server];
		$write = $except = null;
		if (@stream_select($read, $write, $except, 1) && ($client = @stream_socket_accept($server, 0))) {
			stream_set_timeout($client, 10);
			return $client;
		}
	}
	fail("the client didn't connect");
}

/**
 * Read exactly $length bytes, or less when the client stops sending or closes the connection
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

/**
 * Read until the client closes the connection
 */
function readUntilClosed($client): string
{
	global $end;
	$data = '';
	while (!feof($client) && time() < $end) {
		$data .= (string) fread($client, 8192);
	}
	if (!feof($client)) {
		fail("the client didn't close the connection");
	}
	return $data;
}

$client = accept($server);

if (!$scripted) {
	// Recordings start after the login
	fwrite($client, "* OK IMAP replay server ready\r\n");
	$login = fgets($client);
	if (!$login || !preg_match('/^(\S+) (LOGIN|AUTHENTICATE) /i', $login, $matches)) {
		fail("expected a login, got " . show((string) $login));
	}
	fwrite($client, $matches[1] . " OK logged in\r\n");
}

foreach ($transcript as $i => [$action, $data]) {
	switch ($action) {
		case 'S':
			fwrite($client, $data);
			break;

		case 'C':
			$received = readBytes($client, strlen($data));
			if ($received !== $data) {
				if (!str_ends_with($received, "\n") && !feof($client)) {
					// show the whole line the client sent
					stream_set_timeout($client, 1);
					$received .= (string) fgets($client);
				}
				fail("transcript entry $i, the client sent something else\nexpected: " . show($data) . "\nreceived: " . show($received));
			}
			break;

		case 'C~':
			stream_set_timeout($client, 10);
			$received = (string) fgets($client);
			if (!preg_match($data, $received)) {
				fail("transcript entry $i, the client sent a line that doesn't match\nexpected: " . $data . "\nreceived: " . show($received));
			}
			break;

		case 'C.':
			stream_set_timeout($client, 10);
			$received = '';
			while (($line = fgets($client)) !== false) {
				$received .= $line;
				if ($line === ".\r\n") {
					break;
				}
			}
			if (!str_ends_with($received, "\r\n.\r\n") || !str_contains($received, $data)) {
				fail("transcript entry $i, the client sent data without " . show($data) . "\nreceived: " . show($received));
			}
			break;

		case 'close':
			fclose($client);
			$client = null;
			break;

		case 'wait':
			$received = readUntilClosed($client);
			if ($received !== $data) {
				fail("transcript entry $i, the client sent something else before it closed the connection\nexpected: " . show($data) . "\nreceived: " . show($received));
			}
			fclose($client);
			$client = null;
			break;

		case 'accept':
			$client = accept($server);
			break;

		default:
			fail("unknown action '$action' in transcript entry $i");
	}
}

if (is_resource($client)) {
	// fail at the first command after the end, instead of when the client gives up waiting for the answer
	$extra = (string) fgets($client);
	if ($extra !== '') {
		fail("the transcript has ended, but the client sent " . show($extra));
	}
	readUntilClosed($client);
	fclose($client);
}
fwrite($log, "replay complete\n");
