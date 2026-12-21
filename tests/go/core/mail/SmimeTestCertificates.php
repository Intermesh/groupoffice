<?php

namespace go\core\mail;

/**
 * Certificates for S/MIME tests: a test authority and certificates it issued, made once per process
 *
 * Generating RSA keys takes some time, so a certificate for an address is made once and reused.
 */
final class SmimeTestCertificates
{
	/**
	 * The password of the PKCS#12 files
	 */
	const PASSWORD = 'Test-p12-password';

	private static ?array $authority = null;

	/**
	 * @var array<string, array{cert: string, pkey: string, p12: string}>
	 */
	private static array $certificates = [];

	/**
	 * The certificate of the test authority in PEM format
	 */
	public static function authority(): string
	{
		return self::authorityPair()['cert'];
	}

	/**
	 * A certificate for an address, issued by the test authority, or self signed
	 *
	 * @return array{cert: string, pkey: string, p12: string} The certificate and the private key in PEM format, without
	 *   password, and the PKCS#12 file with {@see PASSWORD}
	 */
	public static function for(string $email, bool $selfSigned = false): array
	{
		$key = $email . ($selfSigned ? '/self' : '');
		if (!isset(self::$certificates[$key])) {
			$privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
			$csr = openssl_csr_new(['commonName' => $email, 'emailAddress' => $email], $privateKey, ['digest_alg' => 'sha256']);
			$authority = self::authorityPair();
			$cert = $selfSigned
				? openssl_csr_sign($csr, null, $privateKey, 30, ['digest_alg' => 'sha256'], random_int(1000, PHP_INT_MAX))
				: openssl_csr_sign($csr, $authority['cert'], $authority['pkey'], 30, ['digest_alg' => 'sha256'], random_int(1000, PHP_INT_MAX));
			openssl_x509_export($cert, $certPem);
			openssl_pkey_export($privateKey, $keyPem);
			openssl_pkcs12_export($cert, $p12, $privateKey, self::PASSWORD, $selfSigned ? [] : ['extracerts' => [$authority['cert']]]);
			self::$certificates[$key] = ['cert' => $certPem, 'pkey' => $keyPem, 'p12' => $p12];
		}
		return self::$certificates[$key];
	}

	/**
	 * A new certificate for an address, issued by the test authority, that names an OCSP responder and the certificate
	 * of the authority in its Authority Information Access
	 *
	 * @return array{cert: string, pkey: string, serial: int}
	 */
	public static function withAuthorityInfoAccess(string $email, string $ocspUri, string $issuerUri): array
	{
		$config = tempnam(sys_get_temp_dir(), 'smime-cnf');
		file_put_contents($config, "[req]\ndistinguished_name = dn\n[dn]\n[aia]\nauthorityInfoAccess = OCSP;URI:" . $ocspUri . ",caIssuers;URI:" . $issuerUri . "\n");
		try {
			$privateKey = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => $config]);
			$csr = openssl_csr_new(['commonName' => $email, 'emailAddress' => $email], $privateKey, ['digest_alg' => 'sha256', 'config' => $config]);
			$authority = self::authorityPair();
			$serial = random_int(1000, PHP_INT_MAX);
			$cert = openssl_csr_sign($csr, $authority['cert'], $authority['pkey'], 30, ['digest_alg' => 'sha256', 'config' => $config, 'x509_extensions' => 'aia'], $serial);
		} finally {
			unlink($config);
		}
		openssl_x509_export($cert, $certPem);
		openssl_pkey_export($privateKey, $keyPem);
		return ['cert' => $certPem, 'pkey' => $keyPem, 'serial' => $serial];
	}

	/**
	 * The private key of the test authority in PEM format, to answer OCSP requests
	 */
	public static function authorityKey(): string
	{
		openssl_pkey_export(self::authorityPair()['pkey'], $pem);
		return $pem;
	}

	/**
	 * A file with the certificate of the test authority, to trust it; the caller deletes it
	 */
	public static function authorityFile(): string
	{
		$file = tempnam(sys_get_temp_dir(), 'smime-ca');
		file_put_contents($file, self::authority());
		return $file;
	}

	/**
	 * @return array{cert: string, pkey: \OpenSSLAsymmetricKey}
	 */
	private static function authorityPair(): array
	{
		if (!isset(self::$authority)) {
			$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
			$csr = openssl_csr_new(['commonName' => 'GroupOffice test authority'], $key, ['digest_alg' => 'sha256']);
			$cert = openssl_csr_sign($csr, null, $key, 30, ['digest_alg' => 'sha256', 'x509_extensions' => 'v3_ca'], 1);
			openssl_x509_export($cert, $pem);
			self::$authority = ['cert' => $pem, 'pkey' => $key];
		}
		return self::$authority;
	}
}
