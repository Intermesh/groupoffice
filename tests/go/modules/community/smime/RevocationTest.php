<?php

namespace go\modules\community\smime;

use go\core\http\Client;
use go\core\mail\SmimeTestCertificates;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../core/mail/SmimeTestCertificates.php';

/**
 * Checks the revocation of certificates with an OCSP responder that runs offline: "openssl ocsp" answers for the test
 * authority instead of a web server
 */
class RevocationTest extends TestCase
{
	private static string $authorityFile;

	private static mixed $config;

	/**
	 * The URLs that were requested
	 *
	 * @var string[]
	 */
	private array $requests = [];

	public static function setUpBeforeClass(): void
	{
		self::$authorityFile = SmimeTestCertificates::authorityFile();
		$property = new \ReflectionProperty(go(), 'config');
		self::$config = $property->getValue(go());
		$property->setValue(go(), array_merge(go()->getConfig(), ['smime_root_cert_location' => self::$authorityFile]));
	}

	public static function tearDownAfterClass(): void
	{
		(new \ReflectionProperty(go(), 'config'))->setValue(go(), self::$config);
		unlink(self::$authorityFile);
	}

	protected function tearDown(): void
	{
		Revocation::$httpClient = null;
	}

	/**
	 * An HTTP client that answers OCSP requests for the test authority, with the certificates in $revoked revoked
	 *
	 * @param int[] $good The serial numbers of the certificates that are good
	 * @param int[] $revoked The serial numbers of the revoked certificates
	 */
	private function responder(array $good, array $revoked): void
	{
		$test = $this;
		Revocation::$httpClient = fn() => new class($test, $good, $revoked) extends Client {
			public function __construct(private RevocationTest $test, private array $good, private array $revoked)
			{
			}

			public function get(string $url): array
			{
				$this->test->requested($url);
				return ['status' => 404, 'body' => '', 'headers' => [], 'requestHeaders' => [], 'info' => []];
			}

			public function post(string $url, $data): array
			{
				$this->test->requested($url);
				$dir = sys_get_temp_dir() . '/ocsp-' . uniqid();
				mkdir($dir);
				$expiry = gmdate('ymdHis', time() + 86400) . 'Z';
				$index = '';
				foreach ($this->good as $serial) {
					$index .= "V\t$expiry\t\t" . self::hex($serial) . "\tunknown\t/CN=good\n";
				}
				foreach ($this->revoked as $serial) {
					$index .= "R\t$expiry\t" . gmdate('ymdHis', time() - 3600) . "Z\t" . self::hex($serial) . "\tunknown\t/CN=revoked\n";
				}
				file_put_contents("$dir/index.txt", $index);
				file_put_contents("$dir/ca.pem", SmimeTestCertificates::authority());
				file_put_contents("$dir/ca.key", SmimeTestCertificates::authorityKey());
				file_put_contents("$dir/request.der", $data);
				exec("openssl ocsp -index $dir/index.txt -CA $dir/ca.pem -rsigner $dir/ca.pem -rkey $dir/ca.key -reqin $dir/request.der -respout $dir/response.der -ndays 1 2>&1", $output, $ret);
				$body = $ret === 0 ? file_get_contents("$dir/response.der") : '';
				array_map('unlink', glob("$dir/*"));
				rmdir($dir);
				return ['status' => $body ? 200 : 500, 'body' => $body, 'headers' => [], 'requestHeaders' => [], 'info' => []];
			}

			private static function hex(int $serial): string
			{
				$hex = strtoupper(dechex($serial));
				return strlen($hex) % 2 ? '0' . $hex : $hex;
			}
		};
	}

	public function requested(string $url): void
	{
		$this->requests[] = $url;
	}

	private static function certificate(string $ocspUri = 'http://ocsp.example.com/'): array
	{
		return SmimeTestCertificates::withAuthorityInfoAccess('bob@example.com', $ocspUri, 'http://ca.example.com/ca.crt');
	}

	public function testGoodAndRevoked(): void
	{
		$good = self::certificate();
		$revoked = self::certificate();
		$this->responder([$good['serial']], [$revoked['serial']]);

		$this->assertFalse(Revocation::isRevoked($good['cert']));
		$this->assertTrue(Revocation::isRevoked($revoked['cert']));
		// the issuer is the trusted authority on the server, so it isn't downloaded
		$this->assertSame(['http://ocsp.example.com/', 'http://ocsp.example.com/'], $this->requests);

		// cached
		$this->assertTrue(Revocation::isRevoked($revoked['cert']));
		$this->assertCount(2, $this->requests);
	}

	/**
	 * The responder doesn't know the certificate, or there's none
	 */
	public function testUnknown(): void
	{
		$this->responder([], []);
		$this->assertNull(Revocation::isRevoked(self::certificate()['cert']));
		$this->assertCount(1, $this->requests);

		$this->assertNull(Revocation::isRevoked(SmimeTestCertificates::for('bob@example.com')['cert']), "No Authority Information Access");
		$this->assertCount(1, $this->requests);
	}

	/**
	 * The addresses come from the certificate, which anyone can make, so the server may not request its own network
	 */
	public function testPrivateAddressIsRefused(): void
	{
		$this->assertNull(Revocation::isRevoked(self::certificate('http://127.0.0.1:1/')['cert']));
	}

	public function testUris(): void
	{
		$details = ['extensions' => ['authorityInfoAccess' => "OCSP - URI:http://ocsp.example.com\nCA Issuers - URI:http://example.com/ca.crt\nOCSP - URI:ldap://example.com\n"]];
		$this->assertSame(['ocsp' => 'http://ocsp.example.com', 'issuer' => 'http://example.com/ca.crt'], Revocation::uris($details));
		$this->assertSame(['ocsp' => null, 'issuer' => null], Revocation::uris(['extensions' => ['authorityInfoAccess' => "OCSP - URI:file:///etc/passwd\n"]]));
	}

	public function testParseStatus(): void
	{
		$this->assertFalse(Revocation::parseStatus(['/tmp/x.pem: good', '	This Update: Jan 20 16:21:15 2020 GMT']));
		$this->assertTrue(Revocation::parseStatus(['/tmp/x.pem: revoked']));
		$this->assertNull(Revocation::parseStatus(['/tmp/x.pem: unknown']));
		$this->assertNull(Revocation::parseStatus(['Response verify OK']));
	}
}
