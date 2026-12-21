<?php

namespace go\modules\community\smime\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\fs\Blob;
use go\core\mail\Smime;
use go\core\mail\SmimeException;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\core\validate\ErrorCode;
use go\modules\community\email\model\EmailAccount;

/**
 * The certificate of an e-mail account with its private key: a PKCS#12 file, protected by its password
 *
 * It's created from an uploaded file (blobId) and its password, which isn't stored: it's asked again when the
 * certificate is used, see {@see \go\modules\community\smime\Passwords}. The file never leaves the server. Only what
 * the certificate tells without the password is stored next to it: the serial number, the issuer and the period.
 *
 * An account can have several certificates, like a new one before the old one ends: a message is signed with the
 * newest valid certificate and decrypted with any certificate that was valid when it was sent.
 *
 * Like in the old smime module, who may read the account sees its certificates and may use them. Adding and deleting
 * them needs write permission on the account.
 */
class SmimeCertificate extends AclItemEntity
{
	public ?string $id;

	protected ?int $account_id = null;

	/**
	 * The PKCS#12 file. Never in the API.
	 */
	protected ?string $cert = null;

	protected string $serial = '';

	protected ?DateTime $valid_since = null;

	protected ?DateTime $valid_until = null;

	protected string $provided_by = '';

	private ?string $blobId = null;

	private ?string $password = null;

	/**
	 * A property of a new certificate that was set on a stored one
	 */
	private ?string $changedAfterCreate = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('smi_pkcs12', 'smpk');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['account_id' => 'id'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('emailAccountId', function (Criteria $criteria, $value) {
				$criteria->where('account_id', '=', $value);
			})
			// only true: the certificates that may be used now
			->add('isValid', function (Criteria $criteria, $value) {
				if ($value) {
					$now = new DateTime();
					$criteria->where('valid_since', '<=', $now)->andWhere('valid_until', '>', $now);
				}
			});
	}

	protected static function defaultSort(): array
	{
		return ['valid_until' => 'DESC', 'id' => 'DESC'];
	}

	protected static function textFilterColumns(): array
	{
		return ['provided_by', 'serial'];
	}

	/**
	 * Read on the account gives read; write or more gives everything, as certificates are only added and deleted
	 */
	protected function internalGetPermissionLevel(): int
	{
		$level = parent::internalGetPermissionLevel();
		if ($level >= Acl::LEVEL_WRITE) {
			return Acl::LEVEL_DELETE;
		}
		return $level >= Acl::LEVEL_READ ? Acl::LEVEL_READ : 0;
	}

	public function getEmailAccountId(): ?string
	{
		return isset($this->account_id) ? (string) $this->account_id : null;
	}

	public function setEmailAccountId(string|int $id): void
	{
		if ($this->isNew()) {
			$this->account_id = (int) $id;
		} else if ((int) $id !== $this->account_id) {
			$this->changedAfterCreate = 'emailAccountId';
		}
	}

	/**
	 * The PKCS#12 file with the private key, protected by its password. Not a getter, so not a property of the API: it's downloaded with
	 * {@see \go\modules\community\smime\Module::downloadCertificate()}.
	 */
	public function pkcs12File(): string
	{
		return (string) $this->cert;
	}

	/**
	 * The serial number of the certificate, as its authority gave it
	 */
	public function getSerialNumber(): string
	{
		return $this->serial;
	}

	/**
	 * The name of the authority that issued it
	 */
	public function getIssuer(): string
	{
		return $this->provided_by;
	}

	public function getValidFrom(): ?DateTime
	{
		return $this->valid_since;
	}

	public function getValidUntil(): ?DateTime
	{
		return $this->valid_until;
	}

	/**
	 * Whether it may be used now
	 */
	public function getIsValid(): bool
	{
		return $this->isValidAt(new \DateTimeImmutable());
	}

	public function isValidAt(\DateTimeInterface $date): bool
	{
		return isset($this->valid_since, $this->valid_until) && $this->valid_since <= $date && $this->valid_until > $date;
	}

	/**
	 * The uploaded PKCS#12 file (.p12 or .pfx) to create it from. Write only.
	 */
	public function setBlobId(string $blobId): void
	{
		if ($this->isNew()) {
			$this->blobId = $blobId;
		} else {
			$this->changedAfterCreate = 'blobId';
		}
	}

	/**
	 * The password of the uploaded file, to read it. It isn't stored. Write only.
	 */
	public function setPassword(string $password): void
	{
		if ($this->isNew()) {
			$this->password = $password;
		} else {
			$this->changedAfterCreate = 'password';
		}
	}

	/**
	 * The certificate and private key in PEM format, and the certificates of the authority that came with it
	 *
	 * @return array{cert: string, pkey: string, extracerts?: string[]}
	 * @throws SmimeException With code {@see SmimeException::WRONG_PASSWORD} when the password is wrong
	 */
	public function read(string $password): array
	{
		return Smime::readPkcs12((string) $this->cert, $password);
	}

	/**
	 * The certificates of an account, the newest first, that were valid on a date or are valid now
	 *
	 * Doesn't check permissions: the caller checked the account.
	 *
	 * @return self[]
	 */
	public static function findValid(int $accountId, ?\DateTimeInterface $date = null): array
	{
		$date = DateTime::createFromInterface($date ?? new \DateTimeImmutable());
		return self::find()
			->where(['account_id' => $accountId])
			->andWhere('valid_since', '<=', $date)
			->andWhere('valid_until', '>', $date)
			->orderBy(['valid_until' => 'DESC', 'id' => 'DESC'])
			->all();
	}

	protected function internalValidate()
	{
		if ($this->isNew()) {
			$this->readUpload();
			if ($this->hasValidationErrors()) {
				// the other properties come from the upload
				return;
			}
		} else if (isset($this->changedAfterCreate)) {
			$this->setValidationError($this->changedAfterCreate, ErrorCode::FORBIDDEN, "A certificate can't be changed. Add the new one and delete the old one.");
			return;
		}
		parent::internalValidate();
	}

	private function readUpload(): void
	{
		if (!isset($this->account_id)) {
			$this->setValidationError('emailAccountId', ErrorCode::REQUIRED);
			return;
		}
		if (empty($this->password)) {
			// like the old module, a key without a password isn't accepted
			$this->setValidationError('password', ErrorCode::REQUIRED, go()->t("The certificate must have a password"));
			return;
		}
		$blob = isset($this->blobId) ? Blob::findReadable($this->blobId) : null;
		if (!$blob) {
			$this->setValidationError('blobId', ErrorCode::NOT_FOUND, "Upload the certificate file first");
			return;
		}
		$data = file_get_contents($blob->path());
		try {
			$read = Smime::readPkcs12((string) $data, $this->password);
			$details = Smime::parseCertificate($read['cert']);
		} catch (SmimeException $e) {
			$this->setValidationError(
				$e->getCode() === SmimeException::WRONG_PASSWORD ? 'password' : 'blobId',
				ErrorCode::INVALID_INPUT,
				$e->getCode() === SmimeException::WRONG_PASSWORD
					? go()->t("The password of the certificate is wrong")
					: go()->t("The file isn't a certificate with a private key (.p12 or .pfx)")
			);
			return;
		}

		$this->cert = (string) $data;
		$this->serial = mb_substr((string) $details['serialNumber'], 0, 100);
		$this->valid_since = new DateTime('@' . $details['validFrom_time_t']);
		$this->valid_until = new DateTime('@' . $details['validTo_time_t']);
		$issuer = $details['issuer']['CN'] ?? $details['issuer']['O'] ?? '';
		$this->provided_by = mb_substr(is_array($issuer) ? (string) reset($issuer) : (string) $issuer, 0, 128);

		if (self::find()->where(['account_id' => $this->account_id, 'serial' => $this->serial, 'provided_by' => $this->provided_by])->selectSingleValue('id')->single()) {
			$this->setValidationError('blobId', ErrorCode::UNIQUE, go()->t("This certificate already exists"));
		}
	}

	/**
	 * Only users who may read the account find its certificates
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		// read on the item is read on the account, more needs write on it
		return parent::applyAclToQuery($query, $level > Acl::LEVEL_READ ? Acl::LEVEL_WRITE : $level, $userId, $groups);
	}
}
