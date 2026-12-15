<?php

namespace go\core\imap;

use PHPUnit\Framework\TestCase;

class StreamerTest extends TestCase
{
	/**
	 * Base64 in lines of any length, like a literal read in blocks, is decoded completely
	 */
	public function testBase64InLinesOfAnyLength(): void
	{
		$data = '';
		for ($i = 0; $i < 600; $i++) {
			$data .= chr(($i * 37) % 256);
		}
		$fp = fopen('php://memory', 'w+');
		$streamer = new Streamer($fp, 'BASE64');
		$base64 = base64_encode($data);
		foreach ([61, 59, 63, 57, 2, 77, 1000] as $length) {
			$streamer->put(substr($base64, 0, $length) . "\r\n");
			$base64 = substr($base64, $length);
		}
		$streamer->finish();
		rewind($fp);
		$this->assertSame($data, stream_get_contents($fp));
	}

	public function testWithoutFilePointerTheDataIsReturned(): void
	{
		$streamer = new Streamer(null, 'base64');
		$this->assertSame('hel', $streamer->put('aGVsbG'));
		$this->assertSame('lo', $streamer->put('8='));
		$this->assertSame('', $streamer->finish());

		$this->assertSame("Grüße\r\n", (new Streamer(null, 'quoted-printable'))->put("Gr=C3=BC=C3=9Fe\r\n"));
		$this->assertSame("plain", (new Streamer(null))->put("plain"));
	}
}
