<?php
namespace go\base\mail;

use GO\Base\Mail\Imap;
use go\base\mail\imap\ImapClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ImapTest extends TestCase {

	private function createImap(): Imap
	{
		$imap = new Imap();
		$imap->handle = fopen('php://memory', 'w+');
		return $imap;
	}

	private function written(Imap $imap): string
	{
		rewind($imap->handle);
		$data = stream_get_contents($imap->handle);
		// prevent LOGOUT on destruct
		fclose($imap->handle);
		$imap->handle = null;
		return $data;
	}

	public function testSendsSingleLineCommand()
	{
		$imap = $this->createImap();
		$imap->send_command("UID SORT (FROM) US-ASCII ALL\r\n");

		$this->assertEquals("A1 UID SORT (FROM) US-ASCII ALL\r\n", $this->written($imap));
	}

	public static function injectedCommands(): array
	{
		return [
			'crlf' => ["UID SORT (FROM) US-ASCII ALL\r\nA9 DELETE \"INBOX\"\r\n"],
			'lf' => ["UID SORT (FROM) US-ASCII ALL\nA9 DELETE \"INBOX\"\r\n"],
			'cr' => ["UID SORT (FROM) US-ASCII ALL\rA9 DELETE \"INBOX\"\r\n"],
			'nul' => ["UID SORT (FROM) US-ASCII ALL\0\r\n"],
			'no terminator' => ["UID SORT (FROM) US-ASCII ALL"],
		];
	}

	#[DataProvider('injectedCommands')]
	public function testRejectsInjectedCommands(string $command)
	{
		$imap = $this->createImap();
		try {
			$imap->send_command($command);
			$this->fail("Command with line break was sent");
		} catch (\Exception $e) {
			$this->assertStringContainsString("INVALID IMAP INPUT DETECTED", $e->getMessage());
		}

		$this->assertEquals("", $this->written($imap), "Nothing may be written to the IMAP connection");
	}

	public function testAclIdentifierIsQuoted()
	{
		$imap = $this->createImap();
		$imap->set_acl('INBOX', 'bob lrswipkxtecda', 'lrs');
		$this->assertEquals("A1 SETACL \"INBOX\" \"bob lrswipkxtecda\" lrs\r\n", $this->written($imap));

		$imap = $this->createImap();
		$imap->delete_acl('INBOX', 'bob" "anyone');
		$this->assertEquals("A1 DELETEACL \"INBOX\" \"bob\\\" \\\"anyone\"\r\n", $this->written($imap));
	}

	public function testAclIdentifierWithLineBreakIsRefused()
	{
		$imap = $this->createImap();
		try {
			$imap->set_acl('INBOX', "bob lrs\r\nA9 DELETE \"INBOX\"", 'lrs');
			$this->fail("Identifier with line break was sent");
		} catch (\Exception $e) {
			$this->assertStringContainsString("INVALID IMAP INPUT DETECTED", $e->getMessage());
		}
		$this->assertEquals("", $this->written($imap));
	}

	public function testAclPermissionsMustBeRights()
	{
		$imap = $this->createImap();
		try {
			$imap->set_acl('INBOX', 'bob', 'lrs anyone');
			$this->fail("Invalid rights were sent");
		} catch (\Exception $e) {
			$this->assertStringContainsString("INVALID IMAP INPUT DETECTED", $e->getMessage());
		}
		$this->assertEquals("", $this->written($imap));
	}

	#[DataProvider('injectedCredentials')]
	public function testLoginWithLineBreakIsRefused(string $auth, string $username, string $password)
	{
		$imap = $this->createImap();
		$imap->auth = $auth;
		$method = new \ReflectionMethod(Imap::class, 'authenticate');
		$message = null;
		try {
			$method->invoke($imap, $username, $password);
		} catch (\Exception $e) {
			$message = $e->getMessage();
		}
		$this->assertEquals("", $this->written($imap), "Nothing may be written to the IMAP connection");
		$this->assertStringContainsString("INVALID IMAP INPUT DETECTED", (string) $message);
	}

	public function testFailedLoginClosesSocket()
	{
		// Fake IMAP server in a child process that rejects the login and reports when the client closes the socket
		$script = tempnam(sys_get_temp_dir(), 'imapsrv');
		file_put_contents($script, '<?php
			$srv = stream_socket_server("tcp://127.0.0.1:0");
			echo explode(":", stream_socket_get_name($srv, false))[1] . "\n";
			$c = stream_socket_accept($srv, 10);
			fwrite($c, "* OK ready\r\n");
			fgets($c);
			fwrite($c, "A1 NO [AUTHENTICATIONFAILED] Authentication failed.\r\n");
			stream_set_timeout($c, 5);
			while (!feof($c)) {
				if (fread($c, 1024) === "" && stream_get_meta_data($c)["timed_out"]) {
					echo "open\n";
					exit;
				}
			}
			echo "closed\n";
		');
		$proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);
		try {
			$port = (int)fgets($pipes[1]);
			$this->assertGreaterThan(0, $port);

			$imap = ImapClient::create();
			try {
				$imap->connect('127.0.0.1', $port, 'user', 'wrong');
				$this->fail("Login should fail");
			} catch (\GO\Base\Mail\Exception\ImapAuthenticationFailedException $e) {
			}

			$this->assertFalse($imap->handle);
			// $imap is still alive here, so the server only sees EOF if connect() closed the socket
			$this->assertEquals("closed", trim(fgets($pipes[1])));
		} finally {
			fclose($pipes[1]);
			proc_close($proc);
			unlink($script);
		}
	}

	/**
	 * Start a fake IMAP server in a child process. It sends the greeting, reads the login and then runs $afterLogin
	 * with the client connection in $c.
	 *
	 * @return array{0: resource, 1: array, 2: int, 3: string} process, pipes, port and script file
	 */
	private function startFakeServer(string $afterLogin): array
	{
		$script = tempnam(sys_get_temp_dir(), 'imapsrv');
		file_put_contents($script, '<?php
			$srv = stream_socket_server("tcp://127.0.0.1:0");
			echo explode(":", stream_socket_get_name($srv, false))[1] . "\n";
			$c = stream_socket_accept($srv, 10);
			fwrite($c, "* OK ready\r\n");
			fgets($c);
			' . $afterLogin);
		$proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w']], $pipes);
		$port = (int)fgets($pipes[1]);
		$this->assertGreaterThan(0, $port);
		return [$proc, $pipes, $port, $script];
	}

	private function stopFakeServer(array $server): void
	{
		[$proc, $pipes, , $script] = $server;
		fclose($pipes[1]);
		proc_terminate($proc);
		proc_close($proc);
		unlink($script);
	}

	public function testSlowLoginReplyIsAwaited()
	{
		// A mail server that is slow to set up a new mailbox at the first login answers later than the normal timeout
		$server = $this->startFakeServer('
			sleep(2);
			fwrite($c, "A1 OK Logged in\r\n");
			fgets($c);
			fwrite($c, "* BYE\r\nA2 OK Logout completed\r\n");
		');
		try {
			$imap = ImapClient::create();
			$imap->timeout = 1;
			$imap->loginTimeout = 5;
			$this->assertTrue($imap->connect('127.0.0.1', $server[2], 'user', 'secret'));
			$imap->disconnect();
		} finally {
			$this->stopFakeServer($server);
		}
	}

	public function testLoginWithoutReplyIsNoAuthenticationFailure()
	{
		$server = $this->startFakeServer('sleep(5);');
		$log = ini_set('error_log', '/dev/null');
		try {
			$imap = ImapClient::create();
			$imap->loginTimeout = 1;
			try {
				$imap->connect('127.0.0.1', $server[2], 'user', 'secret');
				$this->fail("Login without a reply should fail");
			} catch (\GO\Base\Mail\Exception\ImapNoResponseException $e) {
				$this->assertStringContainsString("1 seconds", $e->getMessage());
			}
			$this->assertFalse($imap->handle);
		} finally {
			ini_set('error_log', $log);
			$this->stopFakeServer($server);
		}
	}

	public function testConnectionClosedDuringLoginIsNoAuthenticationFailure()
	{
		$server = $this->startFakeServer('fclose($c);');
		$log = ini_set('error_log', '/dev/null');
		try {
			$imap = ImapClient::create();
			try {
				$imap->connect('127.0.0.1', $server[2], 'user', 'secret');
				$this->fail("Login on a closed connection should fail");
			} catch (\GO\Base\Mail\Exception\ImapNoResponseException $e) {
				$this->assertStringContainsString("closed the connection", $e->getMessage());
			}
			$this->assertFalse($imap->handle);
		} finally {
			ini_set('error_log', $log);
			$this->stopFakeServer($server);
		}
	}

	public function testRefusedConnectionHasClearError()
	{
		// take a free port and close it again, so nothing listens on it
		$srv = stream_socket_server("tcp://127.0.0.1:0");
		$port = (int) explode(":", stream_socket_get_name($srv, false))[1];
		fclose($srv);

		$log = ini_set('error_log', '/dev/null');
		try {
			$imap = new Imap();
			try {
				$imap->connect('127.0.0.1', $port, 'user', 'secret');
				$this->fail("Connecting to a closed port should fail");
			} catch (\GO\Base\Mail\Exception\ImapNoResponseException $e) {
				$this->assertStringContainsString("IMAP server 127.0.0.1 on port " . $port, $e->getMessage());
				$this->assertStringNotContainsString("stream_socket_client", $e->getMessage());
			}
			$this->assertFalse($imap->handle);
		} finally {
			ini_set('error_log', $log);
		}
	}

	public function testMissingGreetingHasClearError()
	{
		// the kernel accepts the connection, but the server never sends a greeting, like plain IMAP on an SSL port
		$srv = stream_socket_server("tcp://127.0.0.1:0");
		$port = (int) explode(":", stream_socket_get_name($srv, false))[1];

		$log = ini_set('error_log', '/dev/null');
		try {
			$imap = new Imap();
			$imap->timeout = 1;
			$imap->loginTimeout = 30;
			$start = microtime(true);
			try {
				$imap->connect('127.0.0.1', $port, 'user', 'secret');
				$this->fail("Connecting to a server without a greeting should fail");
			} catch (\GO\Base\Mail\Exception\ImapNoResponseException $e) {
				$this->assertStringContainsString("didn't respond within 1 seconds", $e->getMessage());
			}
			$this->assertLessThan(5, microtime(true) - $start, "It must not wait for the login timeout");
			$this->assertFalse($imap->handle);
		} finally {
			ini_set('error_log', $log);
			fclose($srv);
		}
	}

	public function testResponseTimeLimitStopsSlowCommand()
	{
		// Dovecot keeps a slow search going with progress lines, so the stream timeout never passes
		$server = $this->startFakeServer('
			fwrite($c, "A1 OK Logged in\r\n");
			fgets($c);
			while (@fwrite($c, "* OK Searched 10% of the mailbox\r\n")) {
				usleep(200000);
			}
		');
		try {
			$imap = ImapClient::create();
			$imap->timeout = 5;
			$this->assertTrue($imap->connect('127.0.0.1', $server[2], 'user', 'secret'));
			$imap->responseTimeLimit = 1;
			$imap->send_command("UID SORT (DATE) UTF-8 TEXT \"x\"\r\n");
			$start = microtime(true);
			try {
				$imap->get_response(false, true, 8192, true);
				$this->fail("The response should exceed the time limit");
			} catch (\GO\Base\Mail\Exception\ImapTimeLimitException $e) {
			}
			$this->assertLessThan(3, microtime(true) - $start);
			$this->assertFalse($imap->handle, "The connection must be closed, because the server is still sending the reply");
		} finally {
			$this->stopFakeServer($server);
		}
	}

	public function testResponseTimeLimitDoesNotWaitForStreamTimeout()
	{
		// A silent server: the limit must end the wait, not the longer stream timeout
		$server = $this->startFakeServer('
			fwrite($c, "A1 OK Logged in\r\n");
			fgets($c);
			sleep(10);
		');
		try {
			$imap = ImapClient::create();
			$imap->timeout = 5;
			$this->assertTrue($imap->connect('127.0.0.1', $server[2], 'user', 'secret'));
			$imap->responseTimeLimit = 1;
			$imap->send_command("UID SORT (DATE) UTF-8 TEXT \"x\"\r\n");
			$start = microtime(true);
			try {
				$imap->get_response(false, true, 8192, true);
				$this->fail("The response should exceed the time limit");
			} catch (\GO\Base\Mail\Exception\ImapTimeLimitException $e) {
			}
			$this->assertLessThan(3, microtime(true) - $start);
			$this->assertFalse($imap->handle);
		} finally {
			$this->stopFakeServer($server);
		}
	}

	public function testResponseWithinTimeLimit()
	{
		$server = $this->startFakeServer('
			fwrite($c, "A1 OK Logged in\r\n");
			fgets($c);
			fwrite($c, "* SORT 3 2 1\r\nA2 OK Sort completed\r\n");
			fgets($c);
			fwrite($c, "* BYE\r\nA3 OK Logout completed\r\n");
		');
		try {
			$imap = ImapClient::create();
			$this->assertTrue($imap->connect('127.0.0.1', $server[2], 'user', 'secret'));
			$imap->responseTimeLimit = 5;
			$imap->send_command("UID SORT (DATE) UTF-8 ALL\r\n");
			$res = $imap->get_response(false, true, 8192, true);
			$this->assertTrue($imap->check_response($res, true));
			$this->assertEquals(['*', 'SORT', '3', '2', '1'], $res[0]);
			$imap->disconnect();
		} finally {
			$this->stopFakeServer($server);
		}
	}

	public function testDisconnectClosesSocketWhenLogoutFails()
	{
		$imap = new Imap();
		// read only stream, so sending LOGOUT fails
		$handle = fopen('php://memory', 'r');
		$imap->handle = $handle;
		try {
			$imap->disconnect();
			$this->fail("LOGOUT should fail");
		} catch (\Exception $e) {
			$this->assertStringContainsString("Lost connection", $e->getMessage());
		}
		$this->assertFalse($imap->handle);
		$this->assertFalse(is_resource($handle));
	}

	public function testDestructDoesNotThrowWhenLogoutFails()
	{
		$imap = new Imap();
		// read only stream, so sending LOGOUT fails
		$handle = fopen('php://memory', 'r');
		$imap->handle = $handle;
		$log = ini_set('error_log', '/dev/null');
		try {
			$imap->__destruct();
		} finally {
			ini_set('error_log', $log);
		}
		$this->assertFalse($imap->handle);
		$this->assertFalse(is_resource($handle));
	}

	public function testCheckConnectionDoesNotReuseUnauthenticatedSocket()
	{
		$imap = new Imap();
		$handle = fopen('php://memory', 'w+');
		$imap->handle = $handle;
		// not authenticated and no password, so it must reconnect and fail instead of returning true
		try {
			$imap->checkConnection();
			$this->fail("Unauthenticated socket was reused");
		} catch (\GO\Base\Mail\Exception\ImapAuthenticationFailedException $e) {
		}
		$this->assertFalse(is_resource($handle));
		$this->assertFalse($imap->handle);
	}

	public static function injectedCredentials(): array
	{
		return [
			'password crlf' => ['plain', 'user', "secret\r\nA9 DELETE \"INBOX\""],
			'password lf' => ['plain', 'user', "secret\nA9 DELETE \"INBOX\""],
			'username cr' => ['plain', "user\rA9 DELETE \"INBOX\"", 'secret'],
			'password nul' => ['plain', 'user', "secret\0"],
			'xoauth2 token' => ['xoauth2', 'user', "token\r\nA9 DELETE \"INBOX\""],
		];
	}
}
