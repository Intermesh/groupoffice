<?php
namespace go\modules\business\license\model;

use Firebase\JWT\JWT;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LicenseTest extends TestCase
{
	/**
	 * Signed with the private key of License::PUBLIC_KEY by LicenseSigner
	 */
	private const SIGNED = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJFUzI1NiJ9.eyJ2ZXJzaW9uIjoiMjYuMCIsImhvc3RuYW1lIjoibGljZW5zZS10ZXN0LmV4YW1wbGUiLCJsaWNlbnNlcyI6eyJncm91cG9mZmljZS1wcm8iOnsiZXhwaXJlc0F0IjpudWxsLCJ2ZXJzaW9uIjoiMjYuMCJ9fX0.FuXwnQp56N3xGPbO7cM0R-BYLMvblb_1YpV52_XoIoAowhGm2fzi3jgR5ltICPkgeXctrEb6BuS43tgSfyb0Fg';

	/**
	 * Same data, signed with the legacy HS256 secret
	 */
	private const LEGACY = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJ2ZXJzaW9uIjoiMjYuMCIsImhvc3RuYW1lIjoibGljZW5zZS10ZXN0LmV4YW1wbGUiLCJsaWNlbnNlcyI6eyJncm91cG9mZmljZS1wcm8iOnsiZXhwaXJlc0F0IjpudWxsLCJ2ZXJzaW9uIjoiMjYuMCJ9fX0.-zn7ZjdvXJwfsju1LnvrQ5ZOxebMMeSpoyJGHVJuFAE';

	private const FORGED_DATA = [
		'version' => '99.0',
		'hostname' => 'license-test.example',
		'licenses' => ['groupoffice-pro' => ['expiresAt' => null, 'version' => '99.0']]
	];

	public static function validProvider(): array
	{
		return [
			'signed' => [self::SIGNED],
			'legacy' => [self::LEGACY],
		];
	}

	#[DataProvider('validProvider')]
	public function testDecodesValidLicense(string $jwt): void
	{
		$data = License::decode($jwt);
		$this->assertEquals('license-test.example', $data->hostname);
		$this->assertEquals('26.0', $data->licenses->{'groupoffice-pro'}->version);
	}

	public static function invalidProvider(): array
	{
		$b64 = fn($v) => JWT::urlsafeB64Encode(json_encode($v));
		[$header, , $signature] = explode('.', self::SIGNED);
		$forgedPayload = $b64(self::FORGED_DATA);

		$ecKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);

		return [
			'tampered payload' => [$header . '.' . $forgedPayload . '.' . $signature],
			'alg none' => [$b64(['typ' => 'JWT', 'alg' => 'none']) . '.' . $forgedPayload . '.'],
			'no alg' => [$b64(['typ' => 'JWT']) . '.' . $forgedPayload . '.' . $signature],
			'other private key' => [JWT::encode(self::FORGED_DATA, $ecKey, 'ES256')],
			// algorithm confusion: the public key used as HMAC secret
			'public key as HMAC secret' => [JWT::encode(self::FORGED_DATA, License::PUBLIC_KEY, 'HS256')],
			'unsupported alg' => [JWT::encode(self::FORGED_DATA, str_repeat('x', 64), 'HS512')],
			'malformed' => ['not-a-license'],
		];
	}

	#[DataProvider('invalidProvider')]
	public function testRejectsInvalidLicense(string $jwt): void
	{
		$this->expectException(\Exception::class);
		License::decode($jwt);
	}
}
