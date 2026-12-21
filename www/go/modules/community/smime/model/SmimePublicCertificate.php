<?php

namespace go\modules\community\smime\model;

use go\core\db\Criteria;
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

/**
 * The public certificate of someone the user writes to, to encrypt messages for them
 *
 * Each user keeps their own list, by e-mail address, like in the old smime module. A certificate is added from a file
 * or from the valid signature of a message, see {@see \go\modules\community\smime\SmimeReader}. Only the user and
 * administrators may read and change it; queries find only the user's own.
 */
class SmimePublicCertificate extends Entity
{
	public ?string $id;

	protected ?int $user_id = null;

	protected string $email = '';

	protected string $cert = '';

	private ?array $details = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('smi_certs', 'smc');
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('email', function (Criteria $criteria, $value) {
				$criteria->where('email', '=', strtolower((string) $value));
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
		if ($this->isNew() && self::find()->where(['user_id' => $this->user_id, 'email' => $this->email])->selectSingleValue('smc.id')->single()) {
			$this->setValidationError('email', ErrorCode::UNIQUE, go()->t("There is a certificate for this address already"));
		}
		parent::internalValidate();
	}
}
