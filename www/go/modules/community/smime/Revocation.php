<?php

namespace go\modules\community\smime;

use go\core\fs\File;
use go\core\http\Client;
use go\core\mail\Smime;
use go\core\mail\SmimeException;

/**
 * Asks the authority of a certificate whether it revoked it, with the Online Certificate Status Protocol (OCSP), like
 * the old smime module does
 *
 * The addresses of the OCSP responder and of the issuer's certificate come from the certificate itself, which can come
 * from anyone, like the signer of an e-mail. So they're only requested with an HTTP client that connects to public
 * addresses ({@see Client::$globalRangeOnly}). The answer is cached, so a message is checked once in a while and not
 * every time it's opened.
 */
final class Revocation
{
	/**
	 * How long an answer of the authority is kept, in seconds
	 */
	const CACHE_TTL = 6 * 3600;

	/**
	 * How long it's kept that the authority couldn't be asked, in seconds
	 */
	const CACHE_TTL_UNKNOWN = 3600;

	/**
	 * The HTTP client for the requests, replaced in tests
	 *
	 * @var (callable(): Client)|null
	 */
	public static $httpClient = null;

	/**
	 * Whether the authority revoked the certificate
	 *
	 * @param string $certificate In PEM format
	 * @return bool|null Null when it isn't known: the certificate has no OCSP responder, or it couldn't be asked
	 */
	public static function isRevoked(string $certificate): ?bool
	{
		$key = 'smime-revocation-' . sha1($certificate);
		$cached = go()->getCache()->get($key);
		if (is_array($cached)) {
			return $cached['revoked'];
		}
		$revoked = self::ask($certificate);
		go()->getCache()->set($key, ['revoked' => $revoked], true, $revoked === null ? self::CACHE_TTL_UNKNOWN : self::CACHE_TTL);
		return $revoked;
	}

	/**
	 * The addresses in the Authority Information Access of a certificate
	 *
	 * @param array<string, mixed> $details Of openssl_x509_parse()
	 * @return array{ocsp: ?string, issuer: ?string}
	 */
	public static function uris(array $details): array
	{
		$uris = ['ocsp' => null, 'issuer' => null];
		$access = $details['extensions']['authorityInfoAccess'] ?? '';
		// OCSP - URI:http://ocsp.example.com
		// CA Issuers - URI:http://example.com/ca.crt
		preg_match_all('/^(OCSP|CA Issuers) - URI:(\S+)$/m', is_string($access) ? $access : '', $matches, PREG_SET_ORDER);
		foreach ($matches as [, $kind, $uri]) {
			if (!preg_match('#^https?://#i', $uri)) {
				continue;
			}
			$uris[$kind === 'OCSP' ? 'ocsp' : 'issuer'] ??= $uri;
		}
		return $uris;
	}

	/**
	 * The status in the output of "openssl ocsp -respin", like "<file>: good"
	 *
	 * @param string[] $output
	 * @return bool|null True for "revoked", false for "good" and null for "unknown" or another answer
	 */
	public static function parseStatus(array $output): ?bool
	{
		foreach ($output as $line) {
			if (preg_match('/:\s*(good|revoked|unknown)\s*$/i', $line, $match)) {
				return match (strtolower($match[1])) {
					'good' => false,
					'revoked' => true,
					default => null
				};
			}
		}
		return null;
	}

	private static function ask(string $certificate): ?bool
	{
		try {
			$details = Smime::parseCertificate($certificate);
		} catch (SmimeException) {
			return null;
		}
		$uris = self::uris($details);
		if (!isset($uris['ocsp'])) {
			return null;
		}

		$files = [];
		try {
			$issuer = self::localIssuer($details) ?? (isset($uris['issuer']) ? self::downloadIssuer($uris['issuer']) : null);
			if ($issuer === null) {
				go()->debug("OCSP: the issuer of the certificate can't be found");
				return null;
			}
			$files[] = $issuerFile = File::tempFile('pem');
			$files[] = $certificateFile = File::tempFile('pem');
			$files[] = $requestFile = File::tempFile('der');
			$files[] = $responseFile = File::tempFile('der');
			$issuerFile->putContents($issuer);
			$certificateFile->putContents($certificate);

			// openssl only writes the request: it may not connect to an address from the certificate itself
			exec("openssl ocsp -no_nonce -issuer " . escapeshellarg($issuerFile->getPath()) .
				" -cert " . escapeshellarg($certificateFile->getPath()) .
				" -reqout " . escapeshellarg($requestFile->getPath()) . " 2>&1", $output, $ret);
			if ($ret !== 0) {
				go()->debug("OCSP: the request can't be made: " . implode("\n", $output));
				return null;
			}

			$response = self::client()
				->setHeader('Content-Type', 'application/ocsp-request')
				->post($uris['ocsp'], $requestFile->getContents());
			if ($response['status'] != 200 || !is_string($response['body']) || $response['body'] === '') {
				go()->debug("OCSP: the responder answered with HTTP status " . $response['status']);
				return null;
			}
			$responseFile->putContents($response['body']);

			$output = [];
			exec("openssl ocsp -issuer " . escapeshellarg($issuerFile->getPath()) .
				" -cert " . escapeshellarg($certificateFile->getPath()) .
				" -respin " . escapeshellarg($responseFile->getPath()) .
				" -CAfile " . escapeshellarg($issuerFile->getPath()) . " 2>&1", $output, $ret);
			if ($ret !== 0) {
				go()->debug("OCSP: the answer can't be verified: " . implode("\n", $output));
				return null;
			}
			return self::parseStatus($output);
		} catch (\Throwable $e) {
			go()->debug("OCSP: " . $e->getMessage());
			return null;
		} finally {
			foreach ($files as $file) {
				if ($file->exists()) {
					$file->delete();
				}
			}
		}
	}

	/**
	 * The issuer's certificate from the authorities to trust of the setting "smime_root_cert_location"
	 *
	 * @param array<string, mixed> $details Of openssl_x509_parse()
	 * @return string|null In PEM format
	 */
	private static function localIssuer(array $details): ?string
	{
		foreach (CertificateCheck::rootCertificates() as $location) {
			$files = is_dir($location) ? (glob(rtrim($location, '/') . '/*') ?: []) : [$location];
			foreach ($files as $file) {
				if (!is_file($file) || filesize($file) > 1024 * 1024) {
					continue;
				}
				preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', (string) file_get_contents($file), $pems);
				foreach ($pems[0] as $pem) {
					$candidate = openssl_x509_parse($pem);
					if ($candidate && ($candidate['subject'] ?? null) == ($details['issuer'] ?? false)) {
						return $pem;
					}
				}
			}
		}
		return null;
	}

	/**
	 * @return string|null In PEM format
	 * @throws \Exception
	 */
	private static function downloadIssuer(string $uri): ?string
	{
		$response = self::client()->get($uri);
		if ($response['status'] != 200 || !is_string($response['body']) || $response['body'] === '') {
			return null;
		}
		$body = $response['body'];
		if (str_contains($body, '-----BEGIN CERTIFICATE-----')) {
			return openssl_x509_read($body) ? $body : null;
		}
		$pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($body), 64, "\n") . "-----END CERTIFICATE-----\n";
		return openssl_x509_read($pem) ? $pem : null;
	}

	private static function client(): Client
	{
		if (isset(self::$httpClient)) {
			return (self::$httpClient)();
		}
		$client = new Client();
		$client->globalRangeOnly = true;
		$client->maxResponseSize = 1024 * 1024;
		$client->setOption(CURLOPT_CONNECTTIMEOUT, 5);
		$client->setOption(CURLOPT_TIMEOUT, 10);
		return $client;
	}
}
