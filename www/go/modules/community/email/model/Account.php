<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclOwnerEntity;
use go\core\db\Criteria;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\validate\ErrorCode;

/**
 * @property \go\modules\community\oauth2client\model\Oauth2Account|null $oauth2_account
 */
class Account extends AclOwnerEntity
{

	public ?string $id;
	public string $username;

	/**
	 * Encrypted. Never returned by the API, see {@see setPassword()}.
	 */
	protected $password;
	public $smtp_username;

	/**
	 * Encrypted. Never returned by the API, see {@see setSmtp_password()}.
	 */
	protected $smtp_password;
	public $acl_id;
	public $force_smtp_login;

	/**
	 * Not available in the API. Used to check where the password is sent to.
	 */
	protected ?string $host = null;
	protected ?string $smtp_host = null;

	public $password_encrypted;
	public static string $aclColumnName = 'acl_id';

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('em_accounts')
			->addQuery((new \go\core\db\Query)->select('acl_id AS aclId')); //temporary hack
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->addText('username', function (Criteria $criteria, $comparator, $value, Query $query, array $filters) {
				$criteria->where('username', '=', $value);
			});
	}

	/**
	 * Override the default as the ACL field is named differently. Sigh.
	 *
	 * @param Query $query
	 * @param int $level
	 * @param int|null $userId
	 * @param array|null $groups
	 * @return Query
	 * @throws \go\core\exception\Forbidden
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$col = static::getMapping()->getColumn(static::$aclColumnName);
		$tableAlias = $col->table->getAlias();
		Acl::applyToQuery($query, $tableAlias . '.' . static::$aclColumnName, $level, $userId, $groups);

		return $query;
	}

	/**
	 * The IMAP password. It's encrypted when saved and never returned, because everyone who may read the account would
	 * get it.
	 *
	 * @apiWriteOnly
	 */
	public function setPassword(?string $password): void
	{
		$this->password = $password;
	}

	/**
	 * The SMTP password. It's encrypted when saved and never returned, because everyone who may read the account would
	 * get it.
	 *
	 * @apiWriteOnly
	 */
	public function setSmtp_password(?string $password): void
	{
		$this->smtp_password = $password;
	}

	/**
	 * Using the IMAP credentials for SMTP sends the stored password to the SMTP server. When that's another server, the
	 * password must be entered again. See also \GO\Email\Model\Account::requirePasswordForNewServer().
	 */
	protected function internalValidate()
	{
		if (
			!$this->isNew()
			&& !empty($this->force_smtp_login)
			&& $this->isModified('force_smtp_login')
			&& empty($this->getOldValue('force_smtp_login'))
			&& !$this->isModified('password')
			&& strcasecmp((string) $this->host, (string) $this->smtp_host) !== 0
		) {
			$this->setValidationError('password', ErrorCode::REQUIRED, go()->t("The mail server has changed. Please enter the password again.", "legacy", "email"));
		}

		parent::internalValidate();
	}

	protected function internalSave(): bool
	{
		if ($this->isModified('password')) {
			$encrypted = \GO\Base\Util\Crypt::encrypt($this->password);
			if($encrypted){
				$this->password = $encrypted;
				$this->password_encrypted=2;//deprecated. remove when email is mvc style.
			}
		}

		if ($this->isModified('smtp_password') && strlen($this->smtp_password) > 0) {
			$encrypted = \GO\Base\Util\Crypt::encrypt($this->smtp_password);
			if($encrypted) {
				$this->smtp_password = $encrypted;
			}
		}
		return parent::internalSave();
	}

	public function title(): string
	{
		return $this->username;
	}
}
