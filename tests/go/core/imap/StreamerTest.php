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

	/**
	 * A literal arrives in blocks with line breaks inside them, cut off at any point
	 */
	public static function encoded(): array
	{
		$data = "Grüße, voilà: = an equals sign and a long line " . str_repeat('ünïcødé ', 20) . "\r\nend\r\n" . chr(0) . chr(255);
		return [
			'base64' => ['base64', chunk_split(base64_encode($data), 76, "\r\n"), $data],
			'quoted-printable' => ['quoted-printable', quoted_printable_encode($data), $data],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('encoded')]
	public function testBlocksCutOffAnywhere(string $encoding, string $encoded, string $data): void
	{
		for ($cut = 1; $cut < strlen($encoded); $cut++) {
			$streamer = new Streamer(null, $encoding);
			$decoded = $streamer->put(substr($encoded, 0, $cut)) . $streamer->put(substr($encoded, $cut)) . $streamer->finish();
			$this->assertSame($data, $decoded, "Cut at " . $cut);
		}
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
