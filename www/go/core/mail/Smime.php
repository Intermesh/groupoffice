<?php

namespace go\core\mail;

use go\core\fs\File;
use go\core\util\StringUtil;

/**
 * S/MIME (RFC 8551) with OpenSSL: signing, encrypting, decrypting and verifying messages
 *
 * Works on whole messages as a mail store gives them ({@see sign()}, {@see encrypt()}, {@see decrypt()},
 * {@see verify()}) and on MIME entities with separate headers as {@see PHPMailer} builds them
 * ({@see signEntity()}, {@see encryptEntity()}). The headers of a message that don't describe its content, like From,
 * To and Subject, stay outside the signature and the encryption, as mail programs expect.
 *
 * OpenSSL reads and writes files, so the data goes through temporary files that are deleted right away.
 */
final class Smime
{
	/**
	 * Read the certificate and private key of a PKCS#12 (.p12, .pfx) file
	 *
	 * @return array{cert: string, pkey: string, extracerts?: string[]} The certificate and private key in PEM format
	 * @throws SmimeException With code {@see SmimeException::WRONG_PASSWORD} or {@see SmimeException::INVALID_DATA}
	 */
	public static function readPkcs12(string $data, string $password): array
	{
		self::clearErrors();
		if (!openssl_pkcs12_read($data, $certificates, $password) || !isset($certificates['cert'], $certificates['pkey'])) {
			$error = self::errors();
			if (str_contains($error, 'mac verify failure')) {
				throw new SmimeException("The password of the certificate is wrong", SmimeException::WRONG_PASSWORD);
			}
			throw new SmimeException("The certificate can't be read: " . $error, SmimeException::INVALID_DATA);
		}
		return $certificates;
	}

	/**
	 * The details of a certificate in PEM format, as openssl_x509_parse() gives them
	 *
	 * @return array<string, mixed>
	 * @throws SmimeException With code {@see SmimeException::INVALID_DATA}
	 */
	public static function parseCertificate(string $certificate): array
	{
		self::clearErrors();
		$details = openssl_x509_parse($certificate);
		if (!$details) {
			throw new SmimeException("The certificate can't be read: " . self::errors(), SmimeException::INVALID_DATA);
		}
		return $details;
	}

	/**
	 * The e-mail addresses of a certificate in PEM format, from its subject alternative names or else its subject
	 *
	 * @return string[] In lower case, without duplicates
	 */
	public static function certificateEmailAddresses(string $certificate): array
	{
		try {
			$details = self::parseCertificate($certificate);
		} catch (SmimeException) {
			return [];
		}
		$candidates = [];
		$altNames = $details['extensions']['subjectAltName'] ?? '';
		if (preg_match_all('/(?:^|,)\s*email:([^,]+)/i', $altNames, $matches)) {
			$candidates = $matches[1];
		}
		if (!$candidates) {
			$candidates = (array) ($details['subject']['emailAddress'] ?? []);
		}
		$addresses = [];
		foreach ($candidates as $candidate) {
			$address = strtolower(trim((string) $candidate));
			if (Util::validateEmail($address)) {
				$addresses[] = $address;
			}
		}
		return array_values(array_unique($addresses));
	}

	/**
	 * Sign a whole message with a detached signature (multipart/signed)
	 *
	 * @param string $message The message with all its headers
	 * @param string $certificate The certificate of the signer in PEM format
	 * @param string $privateKey The private key of the certificate in PEM format
	 * @param string $password The password of the private key, empty for none
	 * @param string[] $extraCertificates Certificates in PEM format to send with the signature, like the intermediate
	 *   certificates of the authority, so the recipient can check the chain
	 * @return string The signed message, with CRLF line breaks
	 * @throws SmimeException
	 */
	public static function sign(string $message, string $certificate, string $privateKey, string $password = '', array $extraCertificates = []): string
	{
		[$outer, $entity] = self::splitMessage($message);
		$extraFile = null;
		if ($extraCertificates) {
			$extraFile = File::tempFile('pem');
			$extraFile->putContents(implode("\n", $extraCertificates));
		}
		try {
			return $outer . self::signEntity($entity, $certificate, $privateKey, $password, [], $extraFile?->getPath());
		} finally {
			if ($extraFile?->exists()) {
				$extraFile->delete();
			}
		}
	}

	/**
	 * Encrypt a whole message for the certificates of the recipients (application/pkcs7-mime, enveloped-data)
	 *
	 * Add the certificate of the sender, so the sent copy can be read too.
	 *
	 * @param string[] $certificates The certificates in PEM format
	 * @return string The encrypted message, with CRLF line breaks
	 * @throws SmimeException
	 */
	public static function encrypt(string $message, array $certificates): string
	{
		[$outer, $entity] = self::splitMessage($message);
		return $outer . self::encryptEntity($entity, $certificates);
	}

	/**
	 * Sign a MIME entity with a detached signature
	 *
	 * @param string $entity The content headers, an empty line and the body
	 * @param array<string, string> $headers Headers that OpenSSL puts above its own, like From and Subject
	 * @param string|null $extraCertificatesFile A PEM file with certificates to send with the signature
	 * @return string The signed entity with $headers, the headers of OpenSSL and the body, with CRLF line breaks
	 * @throws SmimeException
	 */
	public static function signEntity(string $entity, string $certificate, string $privateKey, string $password, array $headers = [], ?string $extraCertificatesFile = null): string
	{
		return self::withFiles($entity, function (string $in, string $out) use ($certificate, $privateKey, $password, $headers, $extraCertificatesFile) {
			// passing null as the extra certificates file fails, see https://bugs.php.net/bug.php?id=69197
			return isset($extraCertificatesFile)
				? openssl_pkcs7_sign($in, $out, $certificate, [$privateKey, $password], $headers, PKCS7_DETACHED, $extraCertificatesFile)
				: openssl_pkcs7_sign($in, $out, $certificate, [$privateKey, $password], $headers);
		}, "Signing the message failed");
	}

	/**
	 * Encrypt a MIME entity
	 *
	 * @param string $entity The content headers, an empty line and the body
	 * @param string[] $certificates The certificates of the recipients in PEM format
	 * @param array<string, string> $headers Headers that OpenSSL puts above its own, like From and Subject
	 * @return string The encrypted entity with $headers, the headers of OpenSSL and the body, with CRLF line breaks
	 * @throws SmimeException
	 */
	public static function encryptEntity(string $entity, array $certificates, array $headers = []): string
	{
		if (!$certificates) {
			throw new SmimeException("A message can't be encrypted without certificates", SmimeException::FAILED);
		}
		$encrypted = self::withFiles($entity, function (string $in, string $out) use ($certificates, $headers) {
			return openssl_pkcs7_encrypt($in, $out, array_values($certificates), $headers, 0, OPENSSL_CIPHER_AES_256_CBC);
		}, "Encrypting the message failed");
		// the type that RFC 8551 registers, not the old x-pkcs7-mime of OpenSSL
		return preg_replace('/^(Content-Type:\s*application\/)x-pkcs7-/mi', '$1pkcs7-', $encrypted, 1);
	}

	/**
	 * Decrypt a whole encrypted message
	 *
	 * @param string $message The message with all its headers
	 * @return string The decrypted message: the headers of the encrypted message that don't describe its content and
	 *   the decrypted entity, with CRLF line breaks. It may still be signed, see {@see verify()}.
	 * @throws SmimeException With code {@see SmimeException::NOT_FOR_CERTIFICATE} when the message wasn't encrypted
	 *   for the certificate
	 */
	public static function decrypt(string $message, string $certificate, string $privateKey, string $password = ''): string
	{
		[$outer] = self::splitMessage($message);
		try {
			$entity = self::withFiles($message, function (string $in, string $out) use ($certificate, $privateKey, $password) {
				return openssl_pkcs7_decrypt($in, $out, $certificate, [$privateKey, $password]);
			}, "Decrypting the message failed");
		} catch (SmimeException $e) {
			if (str_contains($e->getMessage(), 'no recipient matches')) {
				throw new SmimeException("The message wasn't encrypted for this certificate", SmimeException::NOT_FOR_CERTIFICATE, $e);
			}
			throw $e;
		}
		return $outer . $entity;
	}

	/**
	 * The serial numbers of the certificates that an encrypted message was encrypted for, as openssl_x509_parse() gives
	 * "serialNumber": decimal, or hexadecimal with "0x" for a large one
	 *
	 * Reading them needs no private key, so the certificate to decrypt with can be found before asking for its password.
	 *
	 * @param string $message The message with all its headers
	 * @return string[] Lower case
	 */
	public static function recipientSerials(string $message): array
	{
		$in = File::tempFile('eml');
		try {
			$in->putContents($message);
			exec("openssl cms -cmsout -print -inform SMIME -in " . escapeshellarg($in->getPath()) . " 2>/dev/null", $output, $ret);
		} finally {
			if ($in->exists()) {
				$in->delete();
			}
		}
		if ($ret !== 0) {
			return [];
		}
		$serials = [];
		foreach ($output as $line) {
			if (preg_match('/^\s*serialNumber:\s*(\S+)\s*$/', $line, $match)) {
				$serials[] = strtolower($match[1]);
			}
		}
		return array_values(array_unique($serials));
	}

	/**
	 * Verify a signed message: multipart/signed or application/pkcs7-mime with signed-data
	 *
	 * @param string $message The message with all its headers
	 * @param string[] $rootCertificateFiles PEM files of the authorities to trust; none for the ones of the system
	 * @throws SmimeException With code {@see SmimeException::INVALID_DATA} when it isn't a signed message
	 */
	public static function verify(string $message, array $rootCertificateFiles = []): SmimeSignature
	{
		$in = File::tempFile('eml');
		$signer = File::tempFile('pem');
		$content = File::tempFile('eml');
		try {
			$in->putContents($message);
			self::clearErrors();
			$result = openssl_pkcs7_verify($in->getPath(), 0, $signer->getPath(), $rootCertificateFiles, null, $content->getPath());
			$error = self::errors();
			$intact = $result === true;
			if ($result !== true) {
				// is the signature right, with a certificate that isn't trusted?
				self::clearErrors();
				$intact = openssl_pkcs7_verify($in->getPath(), PKCS7_NOVERIFY, $signer->getPath(), [], null, $content->getPath()) === true;
				if (!$intact && !$signer->exists() && !$content->exists()) {
					throw new SmimeException("The message isn't signed or the signature can't be read: " . $error . self::errors(), SmimeException::INVALID_DATA);
				}
			}
			return new SmimeSignature(
				$result === true,
				$intact,
				self::readNonEmpty($signer),
				self::readNonEmpty($content),
				$result === true ? '' : $error
			);
		} finally {
			foreach ([$in, $signer, $content] as $file) {
				if ($file->exists()) {
					$file->delete();
				}
			}
		}
	}

	/**
	 * Whether a message is encrypted with S/MIME, from the Content-Type of the message
	 *
	 * @param string $contentType The MIME type, like "application/pkcs7-mime"
	 * @param array<string, string> $params The parameters of the Content-Type, like smime-type
	 */
	public static function isEncrypted(string $contentType, array $params): bool
	{
		$type = strtolower($contentType);
		if ($type !== 'application/pkcs7-mime' && $type !== 'application/x-pkcs7-mime') {
			return false;
		}
		// old programs leave smime-type out of encrypted messages
		$smimeType = strtolower($params['smime-type'] ?? 'enveloped-data');
		return $smimeType === 'enveloped-data' || $smimeType === 'authenveloped-data';
	}

	/**
	 * Whether a message is signed with S/MIME, from the Content-Type of the message
	 *
	 * @param string $contentType The MIME type, like "multipart/signed"
	 * @param array<string, string> $params The parameters of the Content-Type, like protocol and smime-type
	 */
	public static function isSigned(string $contentType, array $params): bool
	{
		$type = strtolower($contentType);
		if ($type === 'multipart/signed') {
			return in_array(strtolower($params['protocol'] ?? ''), ['application/pkcs7-signature', 'application/x-pkcs7-signature'], true);
		}
		return ($type === 'application/pkcs7-mime' || $type === 'application/x-pkcs7-mime')
			&& strtolower($params['smime-type'] ?? '') === 'signed-data';
	}

	/**
	 * Split a message into the headers that stay outside, and the entity: the content headers and the body
	 *
	 * @return array{string, string} The outer headers with their line breaks and the entity
	 */
	public static function splitMessage(string $message): array
	{
		$message = StringUtil::normalizeCrlf($message);
		$end = strpos($message, "\r\n\r\n");
		if ($end === false) {
			// headers only
			$header = rtrim($message, "\r\n") . "\r\n";
			$body = '';
		} else {
			$header = substr($message, 0, $end + 2);
			$body = substr($message, $end + 4);
		}

		$outer = $content = '';
		// a field and its folded lines
		preg_match_all('/[^\r\n]+\r\n(?:[ \t][^\r\n]*\r\n)*/', $header, $fields);
		foreach ($fields[0] as $field) {
			$name = strtolower(trim(substr($field, 0, (int) strpos($field, ':'))));
			if ($name === 'mime-version') {
				// OpenSSL writes its own
				continue;
			}
			if (str_starts_with($name, 'content-')) {
				$content .= $field;
			} else {
				$outer .= $field;
			}
		}
		if ($content === '') {
			// the default of RFC 2045
			$content = "Content-Type: text/plain; charset=us-ascii\r\n";
		}
		return [$outer, $content . "\r\n" . $body];
	}

	/**
	 * Run an OpenSSL function from a file with the data to another file
	 *
	 * @param \Closure(string, string): bool $operation Gets the path of the input and the output
	 * @return string The output with CRLF line breaks
	 * @throws SmimeException
	 */
	private static function withFiles(string $data, \Closure $operation, string $failure): string
	{
		$in = File::tempFile('eml');
		$out = File::tempFile('eml');
		try {
			$in->putContents($data);
			self::clearErrors();
			if (!$operation($in->getPath(), $out->getPath())) {
				throw new SmimeException($failure . ": " . self::errors(), SmimeException::FAILED);
			}
			$result = self::readNonEmpty($out);
			if ($result === null) {
				throw new SmimeException($failure . ": " . self::errors(), SmimeException::FAILED);
			}
			return StringUtil::normalizeCrlf($result);
		} finally {
			foreach ([$in, $out] as $file) {
				if ($file->exists()) {
					$file->delete();
				}
			}
		}
	}

	private static function readNonEmpty(File $file): ?string
	{
		if (!$file->exists()) {
			return null;
		}
		$contents = $file->getContents();
		return $contents === '' || $contents === false ? null : $contents;
	}

	/**
	 * OpenSSL keeps errors of earlier calls, like one about the random seed file
	 */
	private static function clearErrors(): void
	{
		while (openssl_error_string() !== false) {
		}
	}

	private static function errors(): string
	{
		$errors = [];
		while (($error = openssl_error_string()) !== false) {
			$errors[] = $error;
		}
		return implode("; ", $errors);
	}
}
