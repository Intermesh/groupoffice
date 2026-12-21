<?php

namespace go\modules\community\smime;

use go\core\ErrorHandler;
use go\core\imap\SinglePart;
use go\core\imap\SourceMessage;
use go\core\mail\Smime;
use go\core\mail\SmimeException;
use go\core\mail\SmimeSignature;
use go\core\model\Acl;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\model\Email;
use go\modules\community\smime\model\SmimeCertificate;
use go\modules\community\smime\model\SmimePublicCertificate;

/**
 * Reads a signed or encrypted message of the mail store: decrypts it with a certificate of its account and verifies
 * its signature
 *
 * The decrypted message is only in memory: it's never stored in the index, the change log or a blob, as the sender
 * chose to keep it encrypted on the mail server. Its parts get routed blob IDs ({@see partBlobId()}) that decrypt it
 * again when they're downloaded.
 */
final class SmimeReader
{
	/**
	 * The certificate of the account needs its password, which isn't in the session
	 */
	const PASSWORD_REQUIRED = 'smimePasswordRequired';

	/**
	 * The password that was given is wrong
	 */
	const WRONG_PASSWORD = 'smimeWrongPassword';

	/**
	 * The account has no certificate
	 */
	const NO_CERTIFICATE = 'smimeNoCertificate';

	/**
	 * The message wasn't encrypted for a certificate of the account
	 */
	const NOT_FOR_CERTIFICATE = 'smimeNotForCertificate';

	/**
	 * The message isn't signed or encrypted, or it can't be read
	 */
	const INVALID = 'smimeInvalid';

	/**
	 * The message that the user can read: decrypted, and without its signature
	 */
	public SourceMessage $message;

	public bool $isEncrypted = false;

	public ?SmimeSignature $signature = null;

	private function __construct(public readonly Email $email)
	{
	}

	/**
	 * The blob ID of a part of a decrypted message: a route to {@see Module::downloadPart()}
	 */
	public static function partBlobId(string $emailId, string $section): string
	{
		return 'community-smime-part-' . $emailId . '-' . str_replace('.', '_', $section);
	}

	/**
	 * Open a signed or encrypted message of the mail store
	 *
	 * @param Email $email A message the user may read
	 * @param string|null $password The password of the certificate, which is kept in the session when it's right.
	 *   Without it the password in the session is used.
	 * @throws SmimeReadException With one of the error types of this class
	 * @throws \Exception When the mail server can't be reached
	 */
	public static function open(Email $email, ?string $password = null): self
	{
		$reader = new self($email);
		$source = self::readSource($email);
		if ($source === null) {
			throw new SmimeReadException(self::INVALID, "The message is no longer on the mail server");
		}
		[$outer] = Smime::splitMessage($source);

		[$type, $params] = self::contentType($source);
		if (Smime::isEncrypted($type, $params)) {
			$reader->isEncrypted = true;
			$source = self::decrypt($email, $source, $password);
			[$type, $params] = self::contentType($source);
		}

		if (Smime::isSigned($type, $params)) {
			try {
				$reader->signature = Smime::verify($source, self::rootCertificates());
			} catch (SmimeException $e) {
				throw new SmimeReadException(self::INVALID, go()->t("The signature can't be read"), $e);
			}
			if (isset($reader->signature->content)) {
				$source = $outer . $reader->signature->content;
			}
			if ($reader->signature->valid && $reader->signature->certificate) {
				self::storeSignerCertificate($reader->signature);
			}
		} else if (!$reader->isEncrypted) {
			throw new SmimeReadException(self::INVALID, go()->t("The message isn't signed or encrypted"));
		}

		try {
			$reader->message = new SourceMessage($source);
		} catch (\Throwable $e) {
			throw new SmimeReadException(self::INVALID, go()->t("The message can't be read"), $e);
		}
		return $reader;
	}

	/**
	 * Whether the signer's certificate has the sender's address
	 */
	public function signerIsSender(): bool
	{
		$from = $this->email->getFrom()[0]['email'] ?? null;
		return isset($from, $this->signature) && in_array(strtolower($from), $this->signature->getEmailAddresses(), true);
	}

	/**
	 * Why the signature isn't valid, for the user, or null when it is
	 *
	 * OpenSSL only tells that the certificate couldn't be verified, so the reason is looked up in the certificate of the
	 * signer. Its error goes to the debug log.
	 */
	public function signatureProblem(): ?string
	{
		$signature = $this->signature;
		if (!$signature || $signature->valid) {
			return null;
		}
		go()->debug("S/MIME signature of e-mail " . $this->email->id . " isn't valid: " . $signature->error);
		if (!$signature->intact) {
			return go()->t("The message was changed after it was signed, or the signature is damaged.");
		}
		$certificate = $signature->certificate ? openssl_x509_parse($signature->certificate) : false;
		if (!$certificate) {
			return go()->t("The certificate of the signer can't be read.");
		}
		$now = time();
		if (isset($certificate['validTo_time_t']) && $certificate['validTo_time_t'] < $now) {
			return str_replace('{date}', self::userDate($certificate['validTo_time_t']),
				go()->t("The certificate of the signer expired on {date}."));
		}
		if (isset($certificate['validFrom_time_t']) && $certificate['validFrom_time_t'] > $now) {
			return str_replace('{date}', self::userDate($certificate['validFrom_time_t']),
				go()->t("The certificate of the signer is only valid from {date}."));
		}
		$issuer = $certificate['issuer'] ?? [];
		if ($issuer == ($certificate['subject'] ?? null)) {
			return go()->t("The signer made the certificate themselves, so no authority vouches for who they are.");
		}
		$issuerName = $issuer['CN'] ?? $issuer['O'] ?? null;
		$issuerName = is_array($issuerName) ? implode(', ', $issuerName) : $issuerName;
		return str_replace('{issuer}', $issuerName ?? go()->t("Unknown"),
			go()->t("The certificate of the signer was issued by {issuer}, which isn't a trusted authority on this server."));
	}

	private static function userDate(int $timestamp): string
	{
		return (new \go\core\util\DateTime('@' . $timestamp))->toUserFormat();
	}

	/**
	 * A part of the readable message, decrypted again with the password in the session
	 *
	 * @param string $partId The section with "_" for ".", eg. "2_1"
	 */
	public static function findPart(string $emailId, string $partId): ?SinglePart
	{
		$section = EmailBodyReader::sectionOf($partId);
		$email = isset($section) ? self::findReadableEmail($emailId) : null;
		if (!$email) {
			return null;
		}
		try {
			$part = self::open($email)->message->getStructure()?->getPart($section);
		} catch (SmimeReadException) {
			return null;
		}
		return $part instanceof SinglePart ? $part : null;
	}

	/**
	 * The message, when the user may read its account
	 */
	public static function findReadableEmail(string $emailId): ?Email
	{
		if (!ctype_digit($emailId)) {
			return null;
		}
		$email = Email::findById($emailId);
		return $email && $email->hasPermissionLevel(Acl::LEVEL_READ) ? $email : null;
	}

	/**
	 * @throws \Exception
	 */
	private static function readSource(Email $email): ?string
	{
		$reader = new EmailBodyReader();
		try {
			return $reader->findMessage($email)?->getSource();
		} finally {
			$reader->close();
		}
	}

	/**
	 * The type and parameters of the content of a message
	 *
	 * @return array{string, array<string, string>}
	 */
	private static function contentType(string $source): array
	{
		[, $entity] = Smime::splitMessage($source);
		$header = substr($entity, 0, (int) strpos($entity, "\r\n\r\n"));
		try {
			$root = (new SourceMessage($header . "\r\n\r\n"))->getStructure()?->getParts()[0] ?? null;
		} catch (\Throwable) {
			$root = null;
		}
		if (!$root) {
			return ['text/plain', []];
		}
		return [strtolower($root->type . '/' . $root->subtype), array_change_key_case($root->params ?? [])];
	}

	/**
	 * Decrypt with the certificates of the account: first the ones that were valid when it was sent
	 *
	 * @throws SmimeReadException
	 */
	private static function decrypt(Email $email, string $source, ?string $password): string
	{
		$accountId = (int) $email->emailAccountId;
		$given = isset($password);
		$password ??= Passwords::get($accountId);

		$date = $email->sentAt ?? $email->receivedAt ?? new \DateTimeImmutable();
		$certificates = SmimeCertificate::find()->where(['account_id' => $accountId])->orderBy(['valid_until' => 'DESC', 'id' => 'DESC'])->all();
		usort($certificates, fn(SmimeCertificate $a, SmimeCertificate $b) => (int) $b->isValidAt($date) - (int) $a->isValidAt($date));
		if (!$certificates) {
			throw new SmimeReadException(self::NO_CERTIFICATE, go()->t("This message is encrypted and the account has no certificate to decrypt it"));
		}
		if (!isset($password)) {
			throw new SmimeReadException(self::PASSWORD_REQUIRED, go()->t("Enter the password of your certificate to read this message"));
		}

		foreach ($certificates as $certificate) {
			try {
				$keys = $certificate->read($password);
			} catch (SmimeException $e) {
				if ($e->getCode() !== SmimeException::WRONG_PASSWORD) {
					ErrorHandler::log("S/MIME certificate " . $certificate->id . " can't be read: " . $e->getMessage());
					continue;
				}
				if ($given) {
					throw new SmimeReadException(self::WRONG_PASSWORD, go()->t("The password of the certificate is wrong"));
				}
				// changed since it was entered
				Passwords::forget($accountId);
				throw new SmimeReadException(self::PASSWORD_REQUIRED, go()->t("Enter the password of your certificate to read this message"));
			}
			try {
				$decrypted = Smime::decrypt($source, $keys['cert'], $keys['pkey']);
			} catch (SmimeException $e) {
				if ($e->getCode() === SmimeException::NOT_FOR_CERTIFICATE) {
					continue;
				}
				throw new SmimeReadException(self::INVALID, go()->t("The message can't be decrypted"), $e);
			}
			if ($given) {
				Passwords::set($accountId, $password);
			}
			return $decrypted;
		}
		throw new SmimeReadException(self::NOT_FOR_CERTIFICATE, go()->t("This message wasn't encrypted for a certificate of this account"));
	}

	/**
	 * The certificates of the authorities to trust besides the ones of the system, from the setting
	 * "smime_root_cert_location" of the old smime module
	 *
	 * @return string[] PEM files or folders
	 */
	private static function rootCertificates(): array
	{
		$location = go()->getConfig()['smime_root_cert_location'] ?? null;
		return is_string($location) && $location !== '' && file_exists($location) ? [$location] : [];
	}

	/**
	 * Keep the certificate of a valid signature for its addresses, so the user can encrypt messages to the signer, as
	 * the old smime module does
	 */
	private static function storeSignerCertificate(SmimeSignature $signature): void
	{
		foreach ($signature->getEmailAddresses() as $address) {
			try {
				SmimePublicCertificate::store($address, (string) $signature->certificate);
			} catch (\Throwable $e) {
				ErrorHandler::logException($e, "The certificate of a signer couldn't be stored");
			}
		}
	}
}
