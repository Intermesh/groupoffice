<?php
namespace go\modules\business\license\model;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Licenses are signed with the shared key. php-jwt 7 needs it padded, which must not change the signatures.
 */
class LicenseTest extends TestCase
{
	/**
	 * A 6.5 license, issued with the unpadded key
	 */
	private const ISSUED = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJob3N0bmFtZSI6Imhvc3QuZG9ja2VyLmludGVybmFsIiwidmVyc2lvbiI6IjYuNSIsImxpY2Vuc2VzIjp7Imdyb3Vwb2ZmaWNlLXBybyI6eyJleHBpcmVzQXQiOm51bGx9LCJkb2N1bWVudHMiOnsiZXhwaXJlc0F0IjoxNjE2NDE4MTM2fX19.Ja3OTUtphdMSYICGaMlB-_Okt3QSo5VG14ZdOUIGagM';

	private static function key(): Key
	{
		return new Key((new \ReflectionMethod(License::class, 'key'))->invoke(null), 'HS256');
	}

	public function testVerifiesIssuedLicense(): void
	{
		$data = JWT::decode(self::ISSUED, self::key());

		$this->assertEquals('host.docker.internal', $data->hostname);
		$this->assertEquals('6.5', $data->version);
	}

	public function testCreatesVerifiableLicense(): void
	{
		$jwt = License::create('license-test.example', [
			'groupoffice-pro' => ['expiresAt' => null, 'version' => '26.1'],
			'documents' => ['expiresAt' => null, 'version' => '26.0'],
		]);

		$data = JWT::decode($jwt, self::key());
		$this->assertEquals('license-test.example', $data->hostname);
		$this->assertEquals('26.0', $data->version);
	}

	public function testRejectsTamperedLicense(): void
	{
		[$header, , $signature] = explode('.', self::ISSUED);
		$payload = JWT::urlsafeB64Encode(json_encode(['hostname' => 'other.example', 'version' => '99.0']));

		$this->expectException(\Exception::class);
		JWT::decode($header . '.' . $payload . '.' . $signature, self::key());
	}

	public static function hostnameProvider(): array
	{
		$licensed = '127.0.0.1,localhost,*.localhost,host.docker.internal,office.example.com,192.168.*';

		return [
			'exact' => ['office.example.com', $licensed, true],
			'exact ip' => ['127.0.0.1', $licensed, true],
			'leading wildcard' => ['go.localhost', $licensed, true],
			'leading wildcard needs the dot' => ['localhost.evil', $licensed, false],
			'trailing wildcard ip' => ['192.168.178.20', $licensed, true],
			'trailing wildcard is anchored' => ['10.192.168.1', $licensed, false],
			'dot is not a wildcard' => ['192x168.1.1', $licensed, false],
			'case insensitive' => ['Office.Example.com', $licensed, true],
			'other host' => ['other.example.com', $licensed, false],
			'suffix of allowed host' => ['evil-office.example.com', $licensed, false],
			'empty entries' => ['', ',,', false],
		];
	}

	#[DataProvider('hostnameProvider')]
	public function testHostnameMatches(string $host, string $licensed, bool $expected): void
	{
		$this->assertSame($expected, License::hostnameMatches($host, $licensed));
	}
}
