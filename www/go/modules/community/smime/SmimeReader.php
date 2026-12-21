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
use go\modules\community\email\body\EmailParser;
use go\modules\community\email\body\NotParsable;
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

	/**
	 * The authority of the signer's certificate revoked it, see {@see Revocation}
	 */
	public bool $isRevoked = false;

	/**
	 * @param Email|null $email The message in the mail store, null for one in a blob
	 * @param string|null $from The sender's address
	 */
	private function __construct(public readonly ?Email $email, private readonly ?string $from = null)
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
		$reader = new self($email, $email->getFrom()[0]['email'] ?? null);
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
			$reader->verify($source);
			if (isset($reader->signature->content)) {
				$source = $outer . $reader->signature->content;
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
	 * Verify the signature of a message in a blob, like a linked e-mail. Its content is shown through Email/parse: only
	 * the signature is read here. An encrypted message can't be read, as it isn't in a mailbox of the account it was
	 * encrypted for.
	 *
	 * @param string $blobId A blob the user may read, also a routed one
	 * @return self|null Null when the user may not read it or it doesn't exist
	 * @throws SmimeReadException When it isn't signed or it's encrypted
	 */
	public static function verifyBlob(string $blobId): ?self
	{
		try {
			$found = EmailParser::findMessage($blobId);
		} catch (NotParsable $e) {
			throw new SmimeReadException(self::INVALID, go()->t("The message can't be read"), $e);
		}
		if (!$found) {
			return null;
		}
		[$blob, $message] = $found;
		$source = (string) file_get_contents($blob->path());
		$reader = new self(null, $message->from?->getEmail());
		[$type, $params] = self::contentType($source);
		if (Smime::isEncrypted($type, $params)) {
			$reader->isEncrypted = true;
			throw new SmimeReadException(self::INVALID, go()->t("This message is encrypted. It can only be read in the mailbox it was sent to."));
		}
		if (!Smime::isSigned($type, $params)) {
			throw new SmimeReadException(self::INVALID, go()->t("The message isn't signed or encrypted"));
		}
		$reader->verify($source);
		$reader->message = $message;
		return $reader;
	}

	/**
	 * Verify the signature and check whether the signer's certificate was revoked. The certificate of a valid
	 * signature is kept, see {@see storeSignerCertificate()}.
	 *
	 * @throws SmimeReadException
	 */
	private function verify(string $source): void
	{
		try {
			$this->signature = Smime::verify($source, CertificateCheck::rootCertificates());
		} catch (SmimeException $e) {
			throw new SmimeReadException(self::INVALID, go()->t("The signature can't be read"), $e);
		}
		if ($this->signature->valid && $this->signature->certificate) {
			$this->isRevoked = Revocation::isRevoked($this->signature->certificate) === true;
			if (!$this->isRevoked) {
				self::storeSignerCertificate($this->signature);
			}
		}
	}

	/**
	 * Whether the signature is valid: intact, with a certificate that can be trusted and that wasn't revoked
	 */
	public function signatureIsValid(): bool
	{
		return isset($this->signature) && $this->signature->valid && !$this->isRevoked;
	}

	/**
	 * Whether the signer's certificate has the sender's address
	 */
	public function signerIsSender(): bool
	{
		return $this->senderAddress() !== null;
	}

	/**
	 * The sender's address when the signer's certificate has it, in lower case
	 */
	public function senderAddress(): ?string
	{
		$from = $this->from;
		return isset($from, $this->signature) && in_array(strtolower($from), $this->signature->getEmailAddresses(), true) ? strtolower($from) : null;
	}

	/**
	 * Why the signature isn't valid, for the user, or null when it is
	 *
	 * See {@see CertificateCheck::untrustedReason()}. The error of OpenSSL goes to the debug log.
	 */
	public function signatureProblem(): ?string
	{
		$signature = $this->signature;
		if ($this->isRevoked) {
			return go()->t("The authority that issued the certificate revoked it, so it may have been stolen or misused.");
		}
		if (!$signature || $signature->valid) {
			return null;
		}
		go()->debug("S/MIME signature of e-mail " . ($this->email?->id ?? "in a blob") . " isn't valid: " . $signature->error);
		if (!$signature->intact) {
			return go()->t("The message was changed after it was signed, or the signature is damaged.");
		}
		return CertificateCheck::untrustedReason($signature->certificate);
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
