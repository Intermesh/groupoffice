<?php

namespace go\modules\community\smime\controller;

use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\SmimeException;
use go\core\model\Acl;
use go\core\util\ArrayObject;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\body\EmailParser;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\smime\model;
use go\modules\community\smime\Passwords;
use go\modules\community\smime\SmimeReader;
use go\modules\community\smime\SmimeReadException;

/**
 * The certificates of the e-mail accounts, and reading signed and encrypted messages with them
 *
 * A certificate is created from an uploaded PKCS#12 file: SmimeCertificate/set create with emailAccountId, blobId and
 * password. It can't be changed, only deleted.
 *
 * @extends EntityController<\go\modules\community\smime\model\SmimeCertificate>
 */
class SmimeCertificate extends EntityController
{
	/**
	 * The properties of the readable message that SmimeCertificate/openEmail returns
	 */
	const EMAIL_PROPERTIES = ['from', 'to', 'cc', 'bcc', 'replyTo', 'subject', 'sentAt', 'hasAttachment', 'bodyStructure',
		'textBody', 'htmlBody', 'attachments', 'bodyValues'];

	protected function entityClass(): string
	{
		return model\SmimeCertificate::class;
	}

	/**
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * @see https://jmap.io/spec-core.html#/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * Keep the password of the certificates of an account in the session, after checking it, or tell whether it's there
	 *
	 * Arguments: emailAccountId and password; without password it only tells. Returns "isUnlocked", and "error" with
	 * the type "smimeWrongPassword" or "smimeNoCertificate".
	 *
	 * @apiPermission Checked in SmimeCertificate::readableAccount(): read permission on the e-mail account, which may use its certificates.
	 * @throws InvalidArguments
	 */
	public function unlock(array $params): ArrayObject
	{
		$account = self::readableAccount($params['emailAccountId'] ?? null);
		$accountId = (int) $account->id;
		$password = $params['password'] ?? null;
		$result = new ArrayObject(['accountId' => $params['accountId'] ?? null, 'isUnlocked' => false, 'error' => null]);
		if ($password === null) {
			$result['isUnlocked'] = Passwords::get($accountId) !== null;
			return $result;
		}
		if (!is_string($password)) {
			throw new InvalidArguments("password must be a string");
		}
		$certificate = model\SmimeCertificate::findValid($accountId)[0]
			?? model\SmimeCertificate::find()->where(['account_id' => $accountId])->orderBy(['valid_until' => 'DESC'])->single();
		if (!$certificate) {
			$result['error'] = ['type' => SmimeReader::NO_CERTIFICATE, 'description' => go()->t("The account has no certificate")];
			return $result;
		}
		try {
			$certificate->read($password);
		} catch (SmimeException $e) {
			if ($e->getCode() !== SmimeException::WRONG_PASSWORD) {
				throw $e;
			}
			$result['error'] = ['type' => SmimeReader::WRONG_PASSWORD, 'description' => go()->t("The password of the certificate is wrong")];
			return $result;
		}
		Passwords::set($accountId, $password);
		$result['isUnlocked'] = true;
		return $result;
	}

	/**
	 * Remove the password of the certificates of an account from the session
	 *
	 * Arguments: emailAccountId.
	 *
	 * @apiPermission Checked in SmimeCertificate::readableAccount(): read permission on the e-mail account.
	 * @throws InvalidArguments
	 */
	public function lock(array $params): ArrayObject
	{
		$account = self::readableAccount($params['emailAccountId'] ?? null);
		Passwords::forget((int) $account->id);
		return new ArrayObject(['accountId' => $params['accountId'] ?? null, 'isUnlocked' => false]);
	}

	/**
	 * Read a signed or encrypted message: decrypt it and verify its signature
	 *
	 * Arguments: emailId, password (optional: else the one in the session, see unlock), and bodyProperties,
	 * fetchTextBodyValues, fetchHTMLBodyValues, fetchAllBodyValues and maxBodyValueBytes as in Email/get.
	 *
	 * Returns:
	 * - isEncrypted;
	 * - signature: null when it isn't signed, else {isValid (the content is unchanged and the certificate is trusted),
	 *   isIntact (the content is unchanged), signerIsSender, senderEmail (the sender's address when the certificate has
	 *   it), isRevoked (its authority revoked the certificate), certificate (in PEM format, to keep it when it isn't
	 *   trusted), emailAddresses, name, issuer, validFrom, validUntil, error (why it isn't valid, for the user)};
	 * - email: the readable message with the properties of Email/parse. Its parts have blob IDs that decrypt the
	 *   message again when they're downloaded;
	 * - error: null, or {type, description} with a type like "smimePasswordRequired", see SmimeReader.
	 *
	 * A valid signature adds the signer's certificate to the public certificates of the user, like the old smime
	 * module does. Nothing decrypted is stored.
	 *
	 * @apiPermission Checked in SmimeReader::findReadableEmail(): read permission on the e-mail account of the message.
	 * @throws InvalidArguments
	 * @throws \Exception When the mail server can't be reached
	 */
	public function openEmail(array $params): ArrayObject
	{
		$emailId = $params['emailId'] ?? null;
		$email = is_string($emailId) ? SmimeReader::findReadableEmail($emailId) : null;
		if (!$email) {
			throw new InvalidArguments("emailId must be the ID of an e-mail you may read");
		}
		$password = $params['password'] ?? null;
		if (isset($password) && !is_string($password)) {
			throw new InvalidArguments("password must be a string");
		}
		if (isset($params['bodyProperties']) && (!is_array($params['bodyProperties']) || array_diff($params['bodyProperties'], array_merge(EmailBodyReader::DEFAULT_BODY_PART_PROPERTIES, ['subParts'])))) {
			throw new InvalidArguments("Unknown bodyProperties");
		}

		$result = new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'emailId' => $email->id,
			'isEncrypted' => null,
			'signature' => null,
			'email' => null,
			'error' => null,
		]);
		try {
			$reader = SmimeReader::open($email, $password);
		} catch (SmimeReadException $e) {
			$result['error'] = ['type' => $e->type, 'description' => $e->getMessage()];
			return $result;
		}

		$result['isEncrypted'] = $reader->isEncrypted;
		$result['signature'] = self::signature($reader);
		$result['email'] = EmailParser::email($reader->message, self::EMAIL_PROPERTIES, $params, null,
			fn($part) => SmimeReader::partBlobId((string) $email->id, $part->partNumber));
		return $result;
	}

	/**
	 * Open a signed or encrypted message in a blob, like a linked e-mail or an .eml file in Files
	 *
	 * An encrypted message is decrypted with the certificate of an e-mail account that the user may read and that it
	 * was encrypted for. Nothing decrypted is stored. Returns like openEmail:
	 * - blobId, isEncrypted, signature;
	 * - email: the decrypted message, with the properties of openEmail; null when it isn't encrypted, as Email/parse
	 *   reads it already;
	 * - error: null, or {type, description, emailAccountId}: emailAccountId is the account whose certificate needs its
	 *   password, to send with it.
	 *
	 * @apiParam string blobId Required. The message
	 * @apiParam string password The password of the certificate of emailAccountId
	 * @apiParam string emailAccountId The account the password is for
	 * @apiPermission Checked in SmimeReader::openBlob(): read permission on the blob (Blob::findReadable()), and on the e-mail account whose certificate decrypts it.
	 * @throws InvalidArguments
	 */
	public function openBlob(array $params): ArrayObject
	{
		$blobId = $params['blobId'] ?? null;
		if (!is_string($blobId)) {
			throw new InvalidArguments("blobId must be the ID of a blob you may read");
		}
		$password = $params['password'] ?? null;
		if (isset($password) && !is_string($password)) {
			throw new InvalidArguments("password must be a string");
		}
		$accountId = $params['emailAccountId'] ?? null;
		if (isset($accountId) && !((is_string($accountId) || is_int($accountId)) && ctype_digit((string) $accountId))) {
			throw new InvalidArguments("emailAccountId must be an ID");
		}
		if (isset($params['bodyProperties']) && (!is_array($params['bodyProperties']) || array_diff($params['bodyProperties'], array_merge(EmailBodyReader::DEFAULT_BODY_PART_PROPERTIES, ['subParts'])))) {
			throw new InvalidArguments("Unknown bodyProperties");
		}
		$result = new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'blobId' => $blobId,
			'isEncrypted' => null,
			'signature' => null,
			'email' => null,
			'error' => null,
		]);
		try {
			$reader = SmimeReader::openBlob($blobId, $password, isset($accountId) ? (int) $accountId : null);
		} catch (SmimeReadException $e) {
			$result['error'] = ['type' => $e->type, 'description' => $e->getMessage(),
				'emailAccountId' => isset($e->emailAccountId) ? (string) $e->emailAccountId : null];
			return $result;
		}
		if (!$reader) {
			throw new InvalidArguments("blobId must be the ID of a blob you may read");
		}
		$result['isEncrypted'] = $reader->isEncrypted;
		$result['signature'] = self::signature($reader);
		if ($reader->isEncrypted) {
			$result['email'] = EmailParser::email($reader->message, self::EMAIL_PROPERTIES, $params, null,
				fn($part) => SmimeReader::blobPartBlobId($blobId, $part->partNumber));
		}
		return $result;
	}

	/**
	 * The signature of a message for the client, see openEmail
	 */
	private static function signature(SmimeReader $reader): ?array
	{
		if (!$reader->signature) {
			return null;
		}
		$certificate = $reader->signature->certificate ? new model\SmimePublicCertificate() : null;
		$certificate?->setCertificate((string) $reader->signature->certificate);
		return [
			'isValid' => $reader->signatureIsValid(),
			'isIntact' => $reader->signature->intact,
			'signerIsSender' => $reader->signerIsSender(),
			'senderEmail' => $reader->senderAddress(),
			'isRevoked' => $reader->isRevoked,
			'certificate' => $reader->signature->certificate,
			'emailAddresses' => $reader->signature->getEmailAddresses(),
			'name' => $certificate?->getName(),
			'issuer' => $certificate?->getIssuer(),
			'validFrom' => $certificate?->getValidFrom(),
			'validUntil' => $certificate?->getValidUntil(),
			'error' => $reader->signatureProblem(),
		];
	}

	/**
	 * An e-mail account that the user may read
	 *
	 * @throws InvalidArguments
	 */
	private static function readableAccount(mixed $id): EmailAccount
	{
		$account = (is_string($id) || is_int($id)) && ctype_digit((string) $id) ? EmailAccount::findById($id) : null;
		if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new InvalidArguments("emailAccountId must be the ID of an e-mail account you may read");
		}
		return $account;
	}
}
