<?php
/**
 * A minimal SMTP server for tests. It accepts every message and writes the commands it receives to a log file.
 *
 * Usage: php fake-smtp-server.php <logfile> [<extension> ...]
 * The extensions are offered in the EHLO response, for example "STARTTLS" or "AUTH PLAIN". With "AUTH ..." every login
 * is accepted.
 * Prints the port it listens on and stops after 30 seconds or when stdin is closed.
 */
$log = fopen($argv[1], 'a');
$extensions = array_slice($argv, 2);
$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!$server) {
	fwrite(STDERR, $errstr);
	exit(1);
}
$name = stream_socket_get_name($server, false);
echo substr($name, strrpos($name, ':') + 1) . "\n";
fflush(STDOUT);
stream_set_blocking(STDIN, false);

$clients = [];
$inData = [];
$inAuth = [];
$end = time() + 30;
while (time() < $end) {
	$read = array_merge([$server, STDIN], $clients);
	$write = $except = null;
	if (!stream_select($read, $write, $except, 1)) {
		continue;
	}
	foreach ($read as $stream) {
		if ($stream === STDIN) {
			if (feof(STDIN)) {
				exit(0);
			}
			fgets(STDIN);
		} else if ($stream === $server) {
			$client = stream_socket_accept($server);
			fwrite($client, "220 fake.example.com ESMTP\r\n");
			$clients[] = $client;
			$inData[(int) $client] = false;
			$inAuth[(int) $client] = false;
		} else {
			$line = fgets($stream);
			if ($line === false) {
				fclose($stream);
				$clients = array_values(array_filter($clients, fn($c) => $c !== $stream));
				continue;
			}
			fwrite($log, $line);
			fflush($log);

			if ($inData[(int) $stream]) {
				if (rtrim($line, "\r\n") === '.') {
					$inData[(int) $stream] = false;
					fwrite($stream, "250 OK queued\r\n");
				}
				continue;
			}

			if ($inAuth[(int) $stream]) {
				$inAuth[(int) $stream] = false;
				fwrite($stream, "235 Authentication succeeded\r\n");
				continue;
			}

			$cmd = strtoupper(strtok(trim($line), ' '));
			switch ($cmd) {
				case 'EHLO':
					$lines = array_merge(['fake.example.com'], $extensions);
					$last = array_pop($lines);
					foreach ($lines as $l) {
						fwrite($stream, "250-$l\r\n");
					}
					fwrite($stream, "250 $last\r\n");
					break;
				case 'AUTH':
					// Without an initial response the client sends the credentials on the next line
					if (count(explode(' ', trim($line))) > 2) {
						fwrite($stream, "235 Authentication succeeded\r\n");
					} else {
						$inAuth[(int) $stream] = true;
						fwrite($stream, "334 \r\n");
					}
					break;
				case 'DATA':
					$inData[(int) $stream] = true;
					fwrite($stream, "354 Go ahead\r\n");
					break;
				case 'QUIT':
					fwrite($stream, "221 Bye\r\n");
					fclose($stream);
					$clients = array_values(array_filter($clients, fn($c) => $c !== $stream));
					break;
				default:
					fwrite($stream, "250 OK\r\n");
			}
		}
	}
}
