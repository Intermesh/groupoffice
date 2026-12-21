<?php

namespace go\modules\community\smime\model;

use go\core\db\Criteria;
use go\core\fs\Blob;
use go\core\jmap\Entity;
use go\core\mail\Smime;
use go\core\mail\SmimeException;
use go\core\mail\Util;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\core\validate\ErrorCode;
use go\modules\community\smime\CertificateCheck;

/**
 * The public certificate of someone the user writes to, to encrypt messages for them
 *
 * Each user keeps their own list, by e-mail address, like in the old smime module. A certificate is added from a file
 * or from the valid signature of a message, see {@see \go\modules\community\smime\SmimeReader}. Only the user and
 * administrators may read and change it; queries find only the user's own.
 *
 * From a file: create with blobId, the uploaded file in PEM or DER format (.pem, .crt, .cer). Without email it's for
 * the first address in the certificate. An update with blobId replaces the certificate.
 */
class SmimePublicCertificate extends Entity
{
	public ?string $id;

	protected ?int $user_id = null;

	protected string $email = '';

	protected string $cert = '';

	private ?array $details = null;

	/**
	 * The uploaded file to read the certificate from, see {@see setBlobId()}
	 */
	private ?string $blobId = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('smi_certs', 'smc');
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			// an address or a list of them
			->add('email', function (Criteria $criteria, $value) {
				$emails = array_map(fn($email) => strtolower(trim((string) $email)), (array) $value);
				$criteria->where(['email' => $emails]);
			});
	}

	protected static function textFilterColumns(): array
	{
		return ['email'];
	}

	protected static function defaultSort(): array
	{
		return ['email' => 'ASC'];
	}

	/**
	 * Every user finds only their own certificates
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$query->andWhere('smc.user_id', '=', $userId ?? go()->getUserId());
		return $query;
	}

	protected function internalGetPermissionLevel(): int
	{
		if ($this->isNew() || $this->user_id == go()->getUserId() || go()->getAuthState()->isAdmin()) {
			return Acl::LEVEL_MANAGE;
		}
		return 0;
	}

	public function getUserId(): ?string
	{
		return isset($this->user_id) ? (string) $this->user_id : null;
	}

	/**
	 * The address it's used for, in lower case
	 */
	public function getEmail(): string
	{
		return $this->email;
	}

	public function setEmail(string $email): void
	{
		$this->email = strtolower(trim($email));
	}

	/**
	 * The certificate in PEM format
	 */
	public function getCertificate(): string
	{
		return $this->cert;
	}

	public function setCertificate(string $certificate): void
	{
		$this->cert = trim($certificate) . "\n";
		$this->details = null;
	}

	/**
	 * Read the certificate from an uploaded file, in PEM or DER format. Write only.
	 */
	public function setBlobId(string $blobId): void
	{
		$this->blobId = $blobId;
	}

	/**
	 * The certificate of a file in PEM format, or null when it isn't a certificate
	 */
	private static function readFile(string $data): ?string
	{
		if (str_contains($data, '-----BEGIN CERTIFICATE-----')) {
			$pem = $data;
		} else {
			// DER, the binary format of most .cer and .crt files
			$pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split(base64_encode($data), 64, "\n") . "-----END CERTIFICATE-----\n";
		}
		try {
			Smime::parseCertificate($pem);
		} catch (SmimeException) {
			return null;
		}
		// only the first certificate of a file with more, without text around it
		return openssl_x509_export($pem, $export) ? $export : null;
	}

	/**
	 * @return bool Whether the file is read
	 */
	private function readUpload(): bool
	{
		$blob = Blob::findReadable($this->blobId);
		if (!$blob) {
			$this->setValidationError('blobId', ErrorCode::NOT_FOUND, go()->t("The file isn't found"));
			return false;
		}
		$pem = $blob->size <= 1024 * 1024 ? self::readFile($blob->getFile()->getContents()) : null;
		if ($pem === null) {
			$this->setValidationError('blobId', ErrorCode::INVALID_INPUT, go()->t("The file isn't a certificate in PEM or DER format"));
			return false;
		}
		$this->setCertificate($pem);
		return true;
	}

	/**
	 * The e-mail addresses that the certificate is for
	 *
	 * @return string[]
	 */
	public function getEmailAddresses(): array
	{
		return $this->cert === '' ? [] : Smime::certificateEmailAddresses($this->cert);
	}

	/**
	 * The name of whom it's for
	 */
	public function getName(): ?string
	{
		return $this->details()['subject']['CN'] ?? null;
	}

	/**
	 * The name of the authority that issued it
	 */
	public function getIssuer(): ?string
	{
		$issuer = $this->details()['issuer'] ?? [];
		return $issuer['CN'] ?? $issuer['O'] ?? null;
	}

	public function getSerialNumber(): ?string
	{
		return $this->details()['serialNumber'] ?? null;
	}

	public function getValidFrom(): ?DateTime
	{
		$time = $this->details()['validFrom_time_t'] ?? null;
		return isset($time) ? new DateTime('@' . $time) : null;
	}

	public function getValidUntil(): ?DateTime
	{
		$time = $this->details()['validTo_time_t'] ?? null;
		return isset($time) ? new DateTime('@' . $time) : null;
	}

	/**
	 * Why the certificate can't be trusted to encrypt messages, like when it expired or an authority that isn't trusted
	 * issued it, or null when it can. Imported files aren't checked, so the user sees this instead.
	 */
	public function getProblem(): ?string
	{
		return $this->cert === '' ? null : CertificateCheck::problem($this->cert);
	}

	/**
	 * Store or replace the certificate of an address for the current user
	 *
	 * @throws \Exception When it can't be saved
	 */
	public static function store(string $email, string $certificate): self
	{
		$email = strtolower(trim($email));
		$found = self::find()->where(['user_id' => go()->getUserId(), 'email' => $email])->single();
		$publicCertificate = $found ?: new self();
		$publicCertificate->setEmail($email);
		$publicCertificate->setCertificate($certificate);
		if (!$publicCertificate->save()) {
			throw new \Exception("The certificate of " . $email . " couldn't be saved: " . $publicCertificate->getValidationErrorsAsString());
		}
		return $publicCertificate;
	}

	/**
	 * The certificates of the current user for these addresses
	 *
	 * @param string[] $emails
	 * @return array<string, string> The certificate in PEM format by address in lower case
	 */
	public static function findCertificates(array $emails): array
	{
		$emails = array_values(array_unique(array_map(fn($email) => strtolower(trim($email)), $emails)));
		if (!$emails) {
			return [];
		}
		$rows = go()->getDbConnection()
			->select('email, cert')
			->from('smi_certs')
			->where(['user_id' => go()->getUserId(), 'email' => $emails])
			->all();
		return array_column($rows, 'cert', 'email');
	}

	/**
	 * @return array<string, mixed>
	 */
	private function details(): array
	{
		if (!isset($this->details)) {
			try {
				$this->details = $this->cert === '' ? [] : Smime::parseCertificate($this->cert);
			} catch (SmimeException) {
				$this->details = [];
			}
		}
		return $this->details;
	}

	protected function internalValidate()
	{
		if (isset($this->blobId) && !$this->readUpload()) {
			return;
		}
		if ($this->isNew() && $this->email === '') {
			$this->email = $this->getEmailAddresses()[0] ?? '';
			if ($this->email === '' && $this->cert !== '') {
				$this->setValidationError('email', ErrorCode::REQUIRED, go()->t("The certificate has no e-mail address. Enter the address it's for."));
				return;
			}
		}
		if ($this->isNew()) {
			$this->user_id = (int) go()->getUserId();
		} else if ($this->isModified('user_id')) {
			$this->setValidationError('userId', ErrorCode::FORBIDDEN);
		}
		if (!Util::validateEmail($this->email)) {
			$this->setValidationError('email', ErrorCode::INVALID_INPUT, go()->t("Invalid e-mail address"));
		}
		if ($this->isModified('cert')) {
			if (!str_contains($this->cert, '-----BEGIN CERTIFICATE-----')) {
				$this->setValidationError('certificate', ErrorCode::INVALID_INPUT, go()->t("The certificate must be in PEM format"));
			} else if (!$this->details()) {
				$this->setValidationError('certificate', ErrorCode::INVALID_INPUT, go()->t("The certificate can't be read"));
			}
		}
		$existingId = $this->isNew() ? go()->getDbConnection()->selectSingleValue('id')->from('smi_certs')
			->where(['user_id' => $this->user_id, 'email' => $this->email])->single() : null;
		if ($existingId) {
			// so the client can offer to replace it
			$this->setValidationError('email', ErrorCode::UNIQUE, go()->t("There is a certificate for this address already"),
				['id' => (string) $existingId, 'email' => $this->email]);
		}
		parent::internalValidate();
	}
}
