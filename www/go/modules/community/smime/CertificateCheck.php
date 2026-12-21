<?php

namespace go\modules\community\smime;

use go\core\mail\Smime;
use go\core\mail\SmimeException;
use go\core\util\DateTime;

/**
 * Whether a certificate can be trusted, and why not in words for the user
 *
 * The authorities to trust are those of the system and the setting "smime_root_cert_location" of the old smime module.
 * OpenSSL only tells that a certificate couldn't be verified, so the reason is looked up in the certificate.
 */
final class CertificateCheck
{
	/**
	 * The certificates of the authorities to trust besides the ones of the system, from the setting
	 * "smime_root_cert_location"
	 *
	 * @return string[] PEM files or folders
	 */
	public static function rootCertificates(): array
	{
		$location = go()->getConfig()['smime_root_cert_location'] ?? null;
		return is_string($location) && $location !== '' && file_exists($location) ? [$location] : [];
	}

	/**
	 * Why a certificate of someone else can't be trusted to encrypt messages to them, or null when it can
	 *
	 * @param string $certificate In PEM format
	 */
	public static function problem(string $certificate): ?string
	{
		try {
			$details = Smime::parseCertificate($certificate);
		} catch (SmimeException) {
			return go()->t("The certificate can't be read.");
		}
		$dates = self::dateProblem($details);
		if ($dates !== null) {
			return $dates;
		}
		// a chain to a trusted authority, for e-mail
		if (openssl_x509_checkpurpose($certificate, X509_PURPOSE_SMIME_ENCRYPT, self::rootCertificates()) === true) {
			return null;
		}
		return self::issuerProblem($details);
	}

	/**
	 * Why the certificate of a signature that OpenSSL didn't verify can't be trusted
	 *
	 * @param string|null $certificate In PEM format
	 */
	public static function untrustedReason(?string $certificate): string
	{
		try {
			$details = Smime::parseCertificate((string) $certificate);
		} catch (SmimeException) {
			return go()->t("The certificate can't be read.");
		}
		return self::dateProblem($details) ?? self::issuerProblem($details);
	}

	/**
	 * @param array<string, mixed> $details Of openssl_x509_parse()
	 */
	private static function dateProblem(array $details): ?string
	{
		$now = time();
		if (isset($details['validTo_time_t']) && $details['validTo_time_t'] < $now) {
			return str_replace('{date}', self::userDate($details['validTo_time_t']), go()->t("The certificate expired on {date}."));
		}
		if (isset($details['validFrom_time_t']) && $details['validFrom_time_t'] > $now) {
			return str_replace('{date}', self::userDate($details['validFrom_time_t']), go()->t("The certificate is only valid from {date}."));
		}
		return null;
	}

	/**
	 * @param array<string, mixed> $details Of openssl_x509_parse()
	 */
	private static function issuerProblem(array $details): string
	{
		$issuer = $details['issuer'] ?? [];
		if ($issuer == ($details['subject'] ?? null)) {
			return go()->t("Its owner made the certificate themselves, so no authority vouches for who they are.");
		}
		$name = $issuer['CN'] ?? $issuer['O'] ?? null;
		$name = is_array($name) ? implode(', ', $name) : $name;
		return str_replace('{issuer}', $name ?? go()->t("Unknown"),
			go()->t("The certificate was issued by {issuer}, which isn't a trusted authority on this server."));
	}

	private static function userDate(int $timestamp): string
	{
		return (new DateTime('@' . $timestamp))->toUserFormat();
	}
}
