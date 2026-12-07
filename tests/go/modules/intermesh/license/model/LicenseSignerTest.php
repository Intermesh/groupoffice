<?php
namespace go\modules\intermesh\license\model;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use go\modules\business\license\model\License;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Licenses for versions that can't verify the private key signature are signed with the legacy key
 */
class LicenseSignerTest extends TestCase
{
	/**
	 * Signed with the legacy HS256 secret, as versions before License::ALG_SINCE_VERSION issue and verify it
	 */
	private const LEGACY = 'eyJ0eXAiOiJKV1QiLCJhbGciOiJIUzI1NiJ9.eyJ2ZXJzaW9uIjoiMjYuMCIsImhvc3RuYW1lIjoibGljZW5zZS10ZXN0LmV4YW1wbGUiLCJsaWNlbnNlcyI6eyJncm91cG9mZmljZS1wcm8iOnsiZXhwaXJlc0F0IjpudWxsLCJ2ZXJzaW9uIjoiMjYuMCJ9fX0.-zn7ZjdvXJwfsju1LnvrQ5ZOxebMMeSpoyJGHVJuFAE';

	private static \OpenSSLAsymmetricKey $privateKey;
	private static string $publicKey;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(LicenseSigner::class)) {
			self::markTestSkipped('The intermesh license module is not available');
		}

		self::$privateKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
		self::$publicKey = openssl_pkey_get_details(self::$privateKey)['key'];
	}

	private static function algorithm(string $jwt): string
	{
		return JWT::jsonDecode(JWT::urlsafeB64Decode(explode('.', $jwt)[0]))->alg;
	}

	public function testSignsLicenseForOlderVersionAsBefore(): void
	{
		$jwt = LicenseSigner::create('license-test.example', [
			'groupoffice-pro' => ['expiresAt' => null, 'version' => '26.0']
		], self::$privateKey);

		$this->assertSame(self::LEGACY, $jwt);
	}

	public static function legacyVersionsProvider(): array
	{
		return [
			'6.5' => [['groupoffice-pro' => '6.5']],
			'25.0' => [['groupoffice-pro' => '25.0']],
			'26.0' => [['groupoffice-pro' => '26.0']],
			// the license is also valid on 26.0, which can't verify ES256
			'lowest is 26.0' => [['groupoffice-pro' => '26.1', 'documents' => '26.0']],
		];
	}

	#[DataProvider('legacyVersionsProvider')]
	public function testSignsWithLegacyKeyBeforeAlgSinceVersion(array $versions): void
	{
		$jwt = LicenseSigner::create('license-test.example', self::licenses($versions), self::$privateKey);

		$this->assertSame(License::LEGACY_ALG, self::algorithm($jwt));
		$this->assertEquals('license-test.example', License::decode($jwt)->hostname);
	}

	public static function newVersionsProvider(): array
	{
		return [
			'26.1' => [['groupoffice-pro' => '26.1']],
			'27.0' => [['groupoffice-pro' => '27.0', 'documents' => '26.1']],
		];
	}

	#[DataProvider('newVersionsProvider')]
	public function testSignsWithPrivateKeyFromAlgSinceVersion(array $versions): void
	{
		$jwt = LicenseSigner::create('license-test.example', self::licenses($versions), self::$privateKey);

		$this->assertSame(License::ALG, self::algorithm($jwt));
		$data = JWT::decode($jwt, new Key(self::$publicKey, License::ALG));
		$this->assertEquals('license-test.example', $data->hostname);
		$this->assertEquals(min(array_values($versions)), $data->version);
	}

	private static function licenses(array $versions): array
	{
		return array_map(fn($version) => ['expiresAt' => null, 'version' => $version], $versions);
	}
}
