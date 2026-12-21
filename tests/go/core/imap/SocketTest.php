<?php

namespace go\core\imap;

use PHPUnit\Framework\TestCase;

/**
 * The socket of the IMAP and ManageSieve clients: writes arrive whole, and a connection that breaks off is closed
 */
class SocketTest extends TestCase
{
	/**
	 * @return array{Socket, resource} The socket of the client and the end of the server
	 */
	private static function pair(): array
	{
		[$client, $server] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		return [Socket::fromStream($client, 'test', 2), $server];
	}

	public function testWritesMoreThanTheBufferOfTheSocket(): void
	{
		// a process that reads while this one writes, and tells what it received
		$reader = proc_open([PHP_BINARY, '-r', 'echo md5(stream_get_contents(STDIN));'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
		$this->assertIsResource($reader);
		$socket = Socket::fromStream($pipes[0], 'reader');
		$data = random_bytes(4 * 1024 * 1024);

		$socket->write($data);
		$socket->close();
		$received = stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		proc_close($reader);

		$this->assertSame(md5($data), $received, 'All data arrives unchanged');
	}

	public function testWriteToAClosedConnection(): void
	{
		[$socket, $server] = self::pair();
		fclose($server);
		try {
			// the first write may still fit in the buffer of the socket
			for ($i = 0; $i < 10; $i++) {
				$socket->write("A1 NOOP\r\n");
			}
			$this->fail('The broken connection was not noticed');
		} catch (ConnectionLostException $e) {
			$this->assertStringContainsString('The connection to test broke off', $e->getMessage());
		}
		$this->assertFalse($socket->isOpen(), 'The socket is closed');
	}

	public function testReaderReadsFromTheSocket(): void
	{
		[$socket, $server] = self::pair();
		fwrite($server, "* OK [CAPABILITY IMAP4rev1] Ready\r\n");
		$response = $socket->tokenizer->readResponse();
		$this->assertSame('OK', $response->status);

		fclose($server);
		try {
			$socket->tokenizer->readResponse();
			$this->fail('The end of the connection was not noticed');
		} catch (ConnectionLostException) {
		}
		$this->assertFalse($socket->isOpen(), 'The reader closed the socket');
		$socket->close();
	}

	public function testTlsHandshakeThatFailsClosesTheSocket(): void
	{
		[$socket, $server] = self::pair();
		// the server doesn't speak TLS
		fwrite($server, "not tls\r\n");
		stream_socket_shutdown($server, STREAM_SHUT_WR);

		$this->assertFalse($socket->enableTls());
		$this->assertFalse($socket->isOpen());
		fclose($server);
	}

	public function testServerThatCanNotBeReached(): void
	{
		// a port that nothing listens on
		$probe = stream_socket_server('tcp://127.0.0.1:0');
		$address = stream_socket_get_name($probe, false);
		fclose($probe);

		$this->assertNull(Socket::open('tcp://' . $address, 2, false, 2, $error, $errorNo));
		$this->assertNotEmpty($error);
	}
}
