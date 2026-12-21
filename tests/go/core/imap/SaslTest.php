<?php

namespace go\core\imap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The SASL messages of the IMAP and ManageSieve logins
 */
class SaslTest extends TestCase
{
	public function testPlain(): void
	{
		$this->assertSame("\0john@example.com\0p@ss word", Sasl::plain('john@example.com', 'p@ss word'));
	}

	public function testXOAuth2(): void
	{
		$this->assertSame("user=john@example.com\x01auth=Bearer ya29.token\x01\x01", Sasl::xoauth2('john@example.com', 'ya29.token'));
	}

	public static function invalid(): array
	{
		return [
			'plain, NUL in username' => ['plain', "john\0admin", 'secret'],
			'plain, NUL in password' => ['plain', 'john', "sec\0ret"],
			'xoauth2, field separator' => ['xoauth2', "john\x01auth=Bearer other", 'token'],
			'xoauth2, line break' => ['xoauth2', 'john', "token\r\nA2 DELETE INBOX"],
			'xoauth2, NUL' => ['xoauth2', 'john', "tok\0en"],
		];
	}

	#[DataProvider('invalid')]
	public function testControlCharactersAreRefused(string $method, string $username, string $secret): void
	{
		$this->expectException(\InvalidArgumentException::class);
		Sasl::$method($username, $secret);
	}

	public function testDecodeChallenge(): void
	{
		$this->assertSame('{"status":"400"}', Sasl::decodeChallenge(base64_encode('{"status":"400"}')));
		// a challenge that isn't base64 is logged as it is
		$this->assertSame('not base64!', Sasl::decodeChallenge('not base64!'));
		$this->assertSame('', Sasl::decodeChallenge(''));
	}
}
