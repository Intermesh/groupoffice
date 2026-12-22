<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\model\Acl;
use go\core\model\Principal;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\StringUtil;
use go\core\validate\ErrorCode;

/**
 * An identity of an e-mail account: an address and name to send from, with a signature
 *
 * The properties follow Identity of JMAP Mail (RFC 8621). It's stored in the table em_aliases of the old e-mail module,
 * where it's called an alias. Every account has one default identity, which is changed with the account in the old
 * module. "replyTo" and "bcc" aren't supported yet: the table has no columns for them.
 *
 * Reading needs read permission on the account. Creating, changing and deleting needs write permission on the account,
 * see the controller. Creating and deleting identities and changing their address needs the "Change accounts" right
 * too, when aliases are disabled with the config option "email_disable_aliases". The default identity can't be
 * deleted.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-6
 */
class Identity extends AclItemEntity
{
	public ?string $id;

	protected ?int $account_id = null;

	protected string $name = '';

	protected string $email = '';

	/**
	 * The signature in plain text
	 */
	protected ?string $signature = null;

	protected bool $default = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('em_aliases');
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
			->addText('email', function (Criteria $criteria, $comparator, $value, Query $query) {
				$criteria->where('email', $comparator, $value);
			});
	}

	/**
	 * Whether the current user may create and delete identities and change their address
	 */
	public static function mayChangeIdentities(): bool
	{
		return empty(go()->getConfig()['email_disable_aliases']) || EmailAccount::mayChangeAccounts();
	}

	protected function internalValidate()
	{
		if (!$this->isNew() && $this->isModified('account_id')) {
			$this->setValidationError('emailAccountId', ErrorCode::FORBIDDEN, go()->t("The account of an identity can't be changed", "community", "email"));
		}

		if (($this->isNew() || $this->isModified('email')) && !self::mayChangeIdentities()) {
			$this->setValidationError('email', ErrorCode::FORBIDDEN, go()->t("You may not change the identities of e-mail accounts", "community", "email"));
		}

		if ($this->isModified('email') && !\go\core\mail\Util::validateEmail($this->email)) {
			$this->setValidationError('email', ErrorCode::MALFORMED);
		}

		parent::internalValidate();
	}

	protected function internalSave(): bool
	{
		// The first identity of an account is its default one, like the alias the old module creates with an account
		if ($this->isNew() && !go()->getDbConnection()->selectSingleValue('id')->from('em_aliases')->where(['account_id' => $this->account_id])->single()) {
			$this->default = true;
		}

		if (!parent::internalSave()) {
			return false;
		}

		// The identities are addresses of the user, like in the old module
		$userId = go()->getDbConnection()->selectSingleValue('user_id')->from('em_accounts')->where(['id' => $this->account_id])->single();
		if ($userId && ($user = User::findById($userId, ['id', 'aclId']))) {
			User::entityType()->change($user);
			Principal::entityType()->change($user);
		}

		return true;
	}

	/**
	 * The e-mail account
	 */
	public function getEmailAccountId(): ?string
	{
		return isset($this->account_id) ? (string) $this->account_id : null;
	}

	public function setEmailAccountId(?string $id): void
	{
		$this->account_id = isset($id) ? (int) $id : null;
	}

	/**
	 * The name to send from
	 */
	public function getName(): string
	{
		return $this->name;
	}

	public function setName(?string $name): void
	{
		$this->name = trim((string) $name);
	}

	/**
	 * The address to send from
	 */
	public function getEmail(): string
	{
		return $this->email;
	}

	public function setEmail(string $email): void
	{
		$this->email = trim($email);
	}

	/**
	 * The signature in plain text
	 */
	public function getTextSignature(): string
	{
		return (string) $this->signature;
	}

	public function setTextSignature(?string $signature): void
	{
		$this->signature = $signature;
	}

	/**
	 * The signature in HTML, made from "textSignature"
	 */
	public function getHtmlSignature(): string
	{
		return StringUtil::textToHtml((string) $this->signature);
	}

	/**
	 * The default identity of the account. It can't be deleted and is changed with the account. GroupOffice extension.
	 */
	public function getIsDefault(): bool
	{
		return $this->default;
	}

	/**
	 * Whether the current user may delete this identity
	 */
	public function getMayDelete(): bool
	{
		return !$this->default && !$this->isNew() && $this->hasPermissionLevel(Acl::LEVEL_WRITE) && self::mayChangeIdentities();
	}

	public function title(): string
	{
		return $this->email;
	}
}
