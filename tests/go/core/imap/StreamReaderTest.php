<?php

namespace go\core\imap;

use PHPUnit\Framework\TestCase;

class StreamReaderTest extends TestCase
{
	/**
	 * @var resource[]
	 */
	private array $pair;

	protected function setUp(): void
	{
		$this->pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
	}

	protected function tearDown(): void
	{
		foreach ($this->pair as $handle) {
			if (is_resource($handle)) {
				fclose($handle);
			}
		}
	}

	public function testReadsThroughTheTokenizer(): void
	{
		fwrite($this->pair[1], "* 1 FETCH (BODY[1] {5}\r\nhello)\r\nA1 OK done\r\n");
		$tokenizer = new Tokenizer(new StreamReader($this->pair[0], 1));
		$this->assertSame(['1', 'FETCH', ['BODY[1]', 'hello']], $tokenizer->readResponse()->tokens);
		$this->assertTrue($tokenizer->readResponse()->isOk());
	}

	public function testServerStopsSending(): void
	{
		fwrite($this->pair[1], "* 1 FETCH (BODY[1] {100}\r\nonly part");
		$tokenizer = new Tokenizer(new StreamReader($this->pair[0], 0.2));
		$start = microtime(true);
		try {
			$tokenizer->readResponse();
			$this->fail('No exception');
		} catch (ConnectionLostException $e) {
			$this->assertStringContainsString("didn't send anything for 0.2 seconds", $e->getMessage());
		}
		$this->assertLessThan(1, microtime(true) - $start);
		$this->assertFalse(is_resource($this->pair[0]), 'The socket is closed');
	}

	public function testDeadline(): void
	{
		$reader = new StreamReader($this->pair[0], 5);
		$reader->setDeadline(microtime(true) + 0.3);
		$start = microtime(true);
		try {
			(new Tokenizer($reader))->readResponse();
			$this->fail('No exception');
		} catch (TimeLimitException) {
		}
		$this->assertLessThan(1, microtime(true) - $start);
		$this->assertFalse(is_resource($this->pair[0]), 'The socket is closed');
	}

	public function testServerClosesTheConnection(): void
	{
		fwrite($this->pair[1], "* 1 FETCH (BODY[1] {100}\r\nonly part");
		fclose($this->pair[1]);
		$this->expectExceptionMessage('broke off after 9 of 100 bytes');
		(new Tokenizer(new StreamReader($this->pair[0], 5)))->readResponse();
	}
}
