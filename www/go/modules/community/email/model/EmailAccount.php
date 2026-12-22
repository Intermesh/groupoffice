<?php

namespace go\modules\community\email\model;

use Exception;
use go\core\acl\model\AclOwnerEntity;
use go\core\db\Criteria;
use go\core\imap\ConnectionSettings;
use go\core\imap\LoginRefusedException;
use go\core\mail\SendingAccount;
use go\core\model\Acl;
use go\core\model\Module as ModuleModel;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\Crypt;
use go\core\validate\ErrorCode;
use go\modules\community\email\sync\AccountSync;
use go\modules\community\oauth2client\model\DefaultClient;
use go\modules\community\oauth2client\model\Oauth2Client;

/**
 * An e-mail account with the IMAP and SMTP server settings
 *
 * It's stored in the table em_accounts of the old e-mail module. The API uses camel case names for the columns.
 *
 * Everyone who may read the account sees its settings, but never its passwords and OAuth tokens. Changing the server
 * settings ({@see SERVER_PROPERTIES}) and creating accounts needs the "Change accounts" right of the module, see
 * {@see mayChangeAccounts()}. The other settings need write permission on the account.
 *
 * @property \go\modules\community\oauth2client\model\Oauth2Account|null $oauth2_account Added by the oauth2client module
 */
class EmailAccount extends AclOwnerEntity implements SendingAccount
{
	/**
	 * "Delegated" of the old e-mail module: may flag messages and mark them as read
	 *
	 * The old and new module share the ACL of the account, so they use the same levels.
	 */
	const LEVEL_DELEGATED = 15;

	/**
	 * "Use account": may send, save drafts, mark as unread, move and delete messages and manage mailboxes. Changing the
	 * settings of the account and its identities needs write permission.
	 */
	const LEVEL_USE = Acl::LEVEL_CREATE;

	/**
	 * The API properties that only users with the "Change accounts" right may change, like in the old module
	 */
	const SERVER_PROPERTIES = [
		'userId', 'host', 'port', 'username', 'password', 'imapEncryption', 'imapAllowSelfSigned', 'mailboxRoot',
		'sievePort', 'sieveUseTls', 'smtpHost', 'smtpPort', 'smtpEncryption', 'smtpAllowSelfSigned', 'smtpUsername',
		'smtpPassword', 'forceSmtpLogin'
	];

	/**
	 * The columns of {@see SERVER_PROPERTIES}
	 */
	private const SERVER_COLUMNS = [
		'user_id', 'host', 'port', 'username', 'password', 'imap_encryption', 'imap_allow_self_signed', 'mbroot',
		'sieve_port', 'sieve_usetls', 'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_allow_self_signed',
		'smtp_username', 'smtp_password', 'force_smtp_login'
	];

	/**
	 * The columns that the sync of the index uses to log in
	 */
	private const IMAP_COLUMNS = ['host', 'port', 'username', 'password', 'imap_encryption', 'imap_allow_self_signed'];

	public static string $aclColumnName = 'acl_id';

	/**
	 * The record of email_account_sync, false when the account isn't synced, null when not read yet
	 */
	private array|false|null $syncState = null;

	public ?string $id;

	/**
	 * The e-mail template of new messages from this account. Null for the default template of the user; a null
	 * templateId for no template.
	 */
	public ?AccountTemplate $template = null;

	/**
	 * The place of the account in the tree of the user, from 1, or null for one that the user didn't place. The order
	 * is per user, so a user who may only read the account can change it. GroupOffice extension.
	 */
	public ?int $sortOrder = null;

	protected ?int $user_id = null;

	protected ?int $acl_id = null;

	protected ?string $host = null;

	protected int $port = 143;

	protected ?string $username = null;

	/**
	 * Encrypted. Never returned by the API, see {@see setPassword()}.
	 */
	protected ?string $password = null;

	/**
	 * 2 when {@see $password} is encrypted with {@see Crypt}. The old module still reads it.
	 */
	protected int $password_encrypted = 0;

	/**
	 * "ssl", "tls" (STARTTLS) or "" for none
	 */
	protected string $imap_encryption = '';

	protected bool $imap_allow_self_signed = false;

	protected string $mbroot = '';

	protected ?string $sent = 'Sent';

	protected ?string $drafts = 'Drafts';

	protected string $trash = 'Trash';

	protected string $spam = 'Spam';

	protected ?string $smtp_host = null;

	protected int $smtp_port = 25;

	/**
	 * "ssl", "tls" (STARTTLS) or "" for none
	 */
	protected string $smtp_encryption = '';

	protected bool $smtp_allow_self_signed = false;

	protected ?string $smtp_username = null;

	/**
	 * Encrypted. Never returned by the API, see {@see setSmtpPassword()}.
	 */
	protected string $smtp_password = '';

	protected bool $force_smtp_login = false;

	protected bool $ignore_sent_folder = false;

	protected bool $save_sent = true;

	protected int $sieve_port = 4190;

	protected bool $sieve_usetls = true;

	protected bool $do_not_mark_as_read = false;

	protected bool $signature_below_reply = false;

	protected bool $full_reply_headers = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('em_accounts')
			// AclOwnerEntity has the property aclId, which the ACL column of this table isn't called
			->addQuery((new \go\core\db\Query)->select('acl_id AS aclId'))
			->addUserTable('email_account_user', 'au', ['id' => 'emailAccountId'], ['sortOrder'])
			->addHasOne('template', AccountTemplate::class, ['id' => 'accountId']);
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->addText('username', function (Criteria $criteria, $comparator, $value, Query $query, array $filters) {
				$criteria->where('username', '=', $value);
			})
			->add('userId', function (Criteria $criteria, $value) {
				$criteria->where('user_id', '=', $value);
			});
	}

	protected function init()
	{
		// The columns default to 0, but a new account has no ACL and user yet: the ACL is created on save and the user
		// defaults to the current user
		if ($this->isNew()) {
			if (empty($this->acl_id)) {
				$this->acl_id = null;
			}
			if (empty($this->user_id)) {
				$this->user_id = null;
			}
		}
		parent::init();
	}

	public static function getClientName(): string
	{
		return "EmailAccount";
	}

	/**
	 * Whether the current user has the "Change accounts" right. It allows creating accounts and changing their server
	 * settings and identities. Administrators have it.
	 */
	public static function mayChangeAccounts(): bool
	{
		$module = ModuleModel::findByName('community', 'email');
		return $module && !empty($module->getUserRights()->mayChangeAccounts);
	}

	protected function canCreate(): bool
	{
		return self::mayChangeAccounts();
	}

	protected function internalValidate()
	{
		if (!$this->isNew() && $this->isModified(self::SERVER_COLUMNS) && !self::mayChangeAccounts()) {
			$modified = array_intersect(self::SERVER_COLUMNS, array_keys($this->getModified(self::SERVER_COLUMNS)));
			$property = self::SERVER_PROPERTIES[array_search(reset($modified), self::SERVER_COLUMNS)];
			$this->setValidationError($property, ErrorCode::FORBIDDEN, go()->t("You may not change the server settings of e-mail accounts", "community", "email"));
		}

		if ($this->isNew() && empty($this->user_id)) {
			$this->user_id = (int) go()->getUserId() ?: null;
		}

		if ($this->isModified('user_id') && !User::exists($this->user_id)) {
			$this->setValidationError('userId', ErrorCode::NOT_FOUND);
		}

		if ($this->isModified('template') && isset($this->template->templateId)
			&& !\go\modules\community\email\template\Templates::findReadable($this->template->templateId)) {
			$this->setValidationError('template', ErrorCode::NOT_FOUND, "The template was not found");
		}

		$this->validateLabels();

		parent::internalValidate();
	}

	protected function internalSave(): bool
	{
		// The user of a new account manages it, like in the old module
		if ($this->isNew() && isset($this->user_id) && ($groupId = self::findPersonalGroupId($this->user_id))) {
			$acl = isset($this->setAcl) ? (array) $this->setAcl : [];
			$acl[$groupId] = Acl::LEVEL_MANAGE;
			$this->setAcl($acl);
		}

		if ($this->isModified('password') && isset($this->password) && $this->password !== '') {
			$this->password = Crypt::encrypt($this->password);
			$this->password_encrypted = 2; // deprecated, the old module still reads it
		}

		if ($this->isModified('smtp_password') && $this->smtp_password !== '') {
			$this->smtp_password = Crypt::encrypt($this->smtp_password);
		}

		// new IMAP settings may fix a sync that stopped, eg. after a refused login
		$resetSync = !$this->isNew() && $this->isModified(self::IMAP_COLUMNS);
		$enableSync = $this->isNew() && !empty($this->password);

		if (!parent::internalSave()) {
			return false;
		}

		$this->saveLabels();

		if ($resetSync) {
			AccountSync::reset((int) $this->id);
			$this->syncState = null;
		}

		// the account syncs when it's opened, without waiting for the cron job to enable it
		if ($enableSync) {
			AccountSync::enable((int) $this->id);
		}
		return true;
	}

	private static function findPersonalGroupId(int $userId): ?int
	{
		$id = go()->getDbConnection()->selectSingleValue('id')->from('core_group')->where(['isUserGroupFor' => $userId])->single();
		return $id ? (int) $id : null;
	}

	/**
	 * Deletes the identities and labels of the accounts too. The old module deletes its own data of the accounts with
	 * a listener.
	 */
	protected static function internalDelete(Query $query): bool
	{
		$ids = (clone $query)->selectSingleValue($query->getTableAlias() . '.id')->all();
		if (!empty($ids)) {
			if (!Identity::delete(['account_id' => $ids])) {
				return false;
			}
			go()->getDbConnection()->delete('em_labels', ['account_id' => $ids])->execute();
		}

		return parent::internalDelete($query);
	}

	/**
	 * A hash of what the sync uses to log in: the IMAP settings, the encrypted password and the OAuth tokens. Not a getter,
	 * so it is no API property.
	 *
	 * The sync compares it to try an account again after its login was refused, also when the settings were changed in
	 * the old module or the account was authorized again with OAuth, which don't save this entity.
	 */
	public function loginFingerprint(): string
	{
		$values = [$this->host, $this->port, $this->username, $this->password, $this->imap_encryption, $this->imap_allow_self_signed];
		if (!$this->isNew() && go()->getModule('community', 'oauth2client') && ($oauth = $this->oauth2_account)) {
			$values[] = $oauth->token;
			$values[] = $oauth->refreshToken;
		}
		return hash('sha256', json_encode($values));
	}

	private function findSyncState(): ?array
	{
		if (!isset($this->syncState)) {
			$this->syncState = $this->isNew() ? false : (AccountSync::findState((int) $this->id) ?? false);
		}
		return $this->syncState ?: null;
	}

	/**
	 * The state of the sync of the index: "ok", "retrying" after a temporary failure, "needsAttention" when the server
	 * refused the login, or null when the account isn't synced. GroupOffice extension.
	 */
	public function getSyncStatus(): ?string
	{
		return $this->findSyncState()['status'] ?? null;
	}

	/**
	 * Why the last sync failed, or null when it succeeded. GroupOffice extension.
	 */
	public function getSyncError(): ?string
	{
		return $this->findSyncState()['lastError'] ?? null;
	}

	/**
	 * Whether the IMAP server searches the bodies of messages with a full-text index, so a search in all mailboxes is
	 * fast; false until the account was synced. GroupOffice extension, read-only.
	 */
	public function getFullTextSearch(): bool
	{
		return !empty($this->findSyncState()['fullTextSearch']);
	}

	public function title(): string
	{
		return (string) $this->username;
	}

	/**
	 * The labels set with {@see setLabels()}, which are saved with the account
	 *
	 * @var array{keyword: ?string, name: string, color: string}[]|null
	 */
	private ?array $newLabels = null;

	/**
	 * The labels of the account, sorted by name: a label is a keyword of messages with a name and a colour. They're
	 * the labels of the old module. GroupOffice extension.
	 *
	 * @return array{keyword: string, name: string, color: string}[]
	 */
	public function getLabels(): array
	{
		if ($this->isNew()) {
			return [];
		}
		$labels = [];
		$rows = go()->getDbConnection()->select('flag, name, color')->from('em_labels')
			->where('account_id', '=', $this->id)
			->orderBy(['name' => 'ASC'])
			->all();
		foreach ($rows as $row) {
			// keywords are case-insensitive and lower case in JMAP
			$labels[] = ['keyword' => strtolower($row['flag']), 'name' => $row['name'], 'color' => $row['color']];
		}
		return $labels;
	}

	/**
	 * Replace the labels of the account. A label with the keyword of a label of the account changes its name and colour,
	 * one without a keyword is new and gets the next free keyword "$labelN", like the labels of the old module, and the
	 * labels that aren't in the list are deleted. Messages keep the keywords of deleted labels. Who may change the
	 * account may change its labels.
	 *
	 * @param array<array{keyword?: ?string, name?: string, color?: string}> $labels
	 */
	public function setLabels(array $labels): void
	{
		$this->newLabels = [];
		foreach ($labels as $label) {
			$label = (array) $label;
			$this->newLabels[] = [
				'keyword' => isset($label['keyword']) && is_string($label['keyword']) ? strtolower($label['keyword']) : null,
				'name' => is_string($label['name'] ?? null) ? trim($label['name']) : '',
				'color' => is_string($label['color'] ?? null) ? strtoupper($label['color']) : '',
			];
		}
	}

	private function validateLabels(): void
	{
		if ($this->newLabels === null) {
			return;
		}
		// the labels are no column, which the write check of the JMAP controller looks at
		if (!$this->hasPermissionLevel(Acl::LEVEL_WRITE)) {
			$this->setValidationError('labels', ErrorCode::FORBIDDEN, go()->t("Permission denied"));
			return;
		}
		$existing = array_column($this->getLabels(), 'keyword');
		$keywords = [];
		foreach ($this->newLabels as $label) {
			if ($label['name'] === '' || mb_strlen($label['name']) > 100) {
				$this->setValidationError('labels', ErrorCode::INVALID_INPUT, go()->t("A label needs a name of at most 100 characters", "community", "email"));
				return;
			}
			if (!preg_match('/^[0-9A-F]{6}$/', $label['color'])) {
				$this->setValidationError('labels', ErrorCode::INVALID_INPUT, "The colour of a label is a hexadecimal RGB colour like FF5959");
				return;
			}
			if (isset($label['keyword'])) {
				// only the labels of this account, once
				if (!in_array($label['keyword'], $existing, true) || in_array($label['keyword'], $keywords, true)) {
					$this->setValidationError('labels', ErrorCode::INVALID_INPUT, "Unknown label " . $label['keyword']);
					return;
				}
				$keywords[] = $label['keyword'];
			}
		}
	}

	/**
	 * Write the labels of {@see setLabels()} to the table of the old module
	 */
	private function saveLabels(): void
	{
		if ($this->newLabels === null) {
			return;
		}
		$db = go()->getDbConnection();
		$rows = $db->select('id, flag')->from('em_labels')->where('account_id', '=', $this->id)->all();
		$byKeyword = [];
		$next = 1;
		foreach ($rows as $row) {
			$byKeyword[strtolower($row['flag'])] = (int) $row['id'];
			if (preg_match('/^\$label(\d+)$/i', $row['flag'], $m)) {
				$next = max($next, (int) $m[1] + 1);
			}
		}
		$kept = [];
		foreach ($this->newLabels as $label) {
			if (isset($label['keyword'])) {
				$db->update('em_labels', ['name' => $label['name'], 'color' => $label['color']], ['id' => $byKeyword[$label['keyword']]])->execute();
				$kept[] = $byKeyword[$label['keyword']];
			} else {
				$db->insert('em_labels', [
					'name' => $label['name'],
					'flag' => '$label' . $next++,
					'color' => $label['color'],
					'account_id' => $this->id,
					'default' => 0
				])->execute();
			}
		}
		$deleted = array_diff(array_values($byKeyword), $kept);
		if ($deleted) {
			$db->delete('em_labels', ['id' => array_values($deleted)])->execute();
		}
		$this->newLabels = null;
		$this->labelsSaved = true;
	}

	/** The labels changed in this save, which changes no column: the change is logged for the clients, see commitToDatabase() */
	private bool $labelsSaved = false;

	protected function commitToDatabase(): bool
	{
		if (!parent::commitToDatabase()) {
			return false;
		}
		if ($this->labelsSaved) {
			$this->labelsSaved = false;
			$this->change(true);
		}
		return true;
	}

	/**
	 * Whether the current user may add and delete identities of this account and change their addresses: write
	 * permission, and the "Change accounts" right when aliases are disabled with "email_disable_aliases". The name and
	 * signature only need write permission. GroupOffice extension, read-only.
	 */
	public function getMayChangeIdentities(): bool
	{
		return !$this->isNew() && $this->hasPermissionLevel(Acl::LEVEL_WRITE) && Identity::mayChangeIdentities();
	}

	/**
	 * The ID of the ACL. Change the permissions with "acl".
	 */
	public function getAclId(): ?int
	{
		return $this->acl_id;
	}

	/**
	 * The user the account belongs to. Defaults to the current user for a new account.
	 */
	public function getUserId(): ?int
	{
		return $this->user_id;
	}

	public function setUserId(?int $userId): void
	{
		$this->user_id = $userId;
	}

	/**
	 * The host name of the IMAP server
	 */
	public function getHost(): ?string
	{
		return $this->host;
	}

	public function setHost(?string $host): void
	{
		$this->host = isset($host) ? trim($host) : null;
	}

	/**
	 * The port of the IMAP server
	 */
	public function getPort(): int
	{
		return $this->port;
	}

	public function setPort(int $port): void
	{
		$this->port = $port;
	}

	/**
	 * The IMAP user name
	 */
	public function getUsername(): ?string
	{
		return $this->username;
	}

	public function setUsername(?string $username): void
	{
		$this->username = isset($username) ? trim($username) : null;
	}

	/**
	 * The IMAP password. It's encrypted when saved and never returned, because everyone who may read the account would
	 * get it.
	 *
	 * @apiWriteOnly
	 */
	public function setPassword(#[\SensitiveParameter] ?string $password): void
	{
		$this->password = $password;
	}

	/**
	 * The encryption of the IMAP connection: "ssl", "tls" for STARTTLS, or null for none
	 */
	public function getImapEncryption(): ?string
	{
		return self::encryptionToApi($this->imap_encryption);
	}

	public function setImapEncryption(?string $encryption): void
	{
		$this->imap_encryption = self::encryptionFromApi($encryption, 'imapEncryption');
	}

	/**
	 * Accept self signed and other invalid certificates of the IMAP server
	 */
	public function getImapAllowSelfSigned(): bool
	{
		return $this->imap_allow_self_signed;
	}

	public function setImapAllowSelfSigned(bool $allow): void
	{
		$this->imap_allow_self_signed = $allow;
	}

	/**
	 * The IMAP namespace of the mailboxes, eg. "INBOX.", or empty
	 */
	public function getMailboxRoot(): string
	{
		return $this->mbroot;
	}

	public function setMailboxRoot(?string $root): void
	{
		$this->mbroot = (string) $root;
	}

	/**
	 * The mailbox for sent messages
	 */
	public function getSentMailbox(): ?string
	{
		return $this->sent;
	}

	public function setSentMailbox(?string $name): void
	{
		$this->sent = $name;
	}

	/**
	 * The mailbox for drafts
	 */
	public function getDraftsMailbox(): ?string
	{
		return $this->drafts;
	}

	public function setDraftsMailbox(?string $name): void
	{
		$this->drafts = $name;
	}

	/**
	 * The mailbox for deleted messages
	 */
	public function getTrashMailbox(): string
	{
		return $this->trash;
	}

	public function setTrashMailbox(?string $name): void
	{
		$this->trash = (string) $name;
	}

	/**
	 * The mailbox for spam
	 */
	public function getSpamMailbox(): string
	{
		return $this->spam;
	}

	public function setSpamMailbox(?string $name): void
	{
		$this->spam = (string) $name;
	}

	/**
	 * The host name of the SMTP server
	 */
	public function getSmtpHost(): ?string
	{
		return $this->smtp_host;
	}

	public function setSmtpHost(?string $host): void
	{
		$this->smtp_host = isset($host) ? trim($host) : null;
	}

	/**
	 * The port of the SMTP server
	 */
	public function getSmtpPort(): int
	{
		return $this->smtp_port;
	}

	public function setSmtpPort(int $port): void
	{
		$this->smtp_port = $port;
	}

	/**
	 * The encryption of the SMTP connection: "ssl", "tls" for STARTTLS, or null for none
	 */
	public function getSmtpEncryption(): ?string
	{
		return self::encryptionToApi($this->smtp_encryption);
	}

	public function setSmtpEncryption(?string $encryption): void
	{
		$this->smtp_encryption = self::encryptionFromApi($encryption, 'smtpEncryption');
	}

	/**
	 * Accept self signed and other invalid certificates of the SMTP server
	 */
	public function getSmtpAllowSelfSigned(): bool
	{
		return $this->smtp_allow_self_signed;
	}

	public function setSmtpAllowSelfSigned(bool $allow): void
	{
		$this->smtp_allow_self_signed = $allow;
	}

	/**
	 * The SMTP user name, or null to send without logging in
	 */
	public function getSmtpUsername(): ?string
	{
		return $this->smtp_username;
	}

	public function setSmtpUsername(?string $username): void
	{
		$this->smtp_username = isset($username) ? trim($username) : null;
	}

	/**
	 * The SMTP password. It's encrypted when saved and never returned, because everyone who may read the account would
	 * get it.
	 *
	 * @apiWriteOnly
	 */
	public function setSmtpPassword(#[\SensitiveParameter] ?string $password): void
	{
		$this->smtp_password = (string) $password;
	}

	/**
	 * Log in to the SMTP server with the IMAP user name and password, instead of smtpUsername and smtpPassword. The old
	 * module calls it "Use IMAP credentials".
	 */
	public function getForceSmtpLogin(): bool
	{
		return $this->force_smtp_login;
	}

	public function setForceSmtpLogin(bool $force): void
	{
		$this->force_smtp_login = $force;
	}

	/**
	 * The port of the ManageSieve server
	 */
	public function getSievePort(): int
	{
		return $this->sieve_port;
	}

	public function setSievePort(int $port): void
	{
		$this->sieve_port = $port;
	}

	/**
	 * Use STARTTLS on the ManageSieve connection
	 */
	public function getSieveUseTls(): bool
	{
		return $this->sieve_usetls;
	}

	public function setSieveUseTls(bool $useTls): void
	{
		$this->sieve_usetls = $useTls;
	}

	/**
	 * Save a copy of sent messages in the sent mailbox
	 */
	public function getSaveSent(): bool
	{
		return $this->save_sent;
	}

	public function setSaveSent(bool $saveSent): void
	{
		$this->save_sent = $saveSent;
	}

	/**
	 * Don't save sent messages, because the SMTP server already does
	 */
	public function getIgnoreSentFolder(): bool
	{
		return $this->ignore_sent_folder;
	}

	public function setIgnoreSentFolder(bool $ignore): void
	{
		$this->ignore_sent_folder = $ignore;
	}

	/**
	 * Don't mark messages as read when they're opened
	 */
	public function getDoNotMarkAsRead(): bool
	{
		return $this->do_not_mark_as_read;
	}

	public function setDoNotMarkAsRead(bool $doNotMarkAsRead): void
	{
		$this->do_not_mark_as_read = $doNotMarkAsRead;
	}

	/**
	 * Put the signature below the quoted message in replies
	 */
	public function getSignatureBelowReply(): bool
	{
		return $this->signature_below_reply;
	}

	public function setSignatureBelowReply(bool $below): void
	{
		$this->signature_below_reply = $below;
	}

	/**
	 * Quote all headers of the message in replies
	 */
	public function getFullReplyHeaders(): bool
	{
		return $this->full_reply_headers;
	}

	public function setFullReplyHeaders(bool $full): void
	{
		$this->full_reply_headers = $full;
	}

	private static function encryptionToApi(string $encryption): ?string
	{
		return $encryption === '' ? null : $encryption;
	}

	private static function encryptionFromApi(?string $encryption, string $property): string
	{
		$encryption = strtolower((string) $encryption);
		if (!in_array($encryption, ['', 'ssl', 'tls'], true)) {
			throw new \go\core\exception\InvalidPropertyValue($property, static::class);
		}
		return $encryption;
	}

	/**
	 * @noapi For sending, see {@see SendingAccount}
	 */
	public function getSendingAccountId(): int
	{
		return (int) $this->id;
	}

	/**
	 * The decrypted IMAP password
	 */
	public function decryptPassword(): string
	{
		return Crypt::decrypt($this->password ?? '');
	}

	/**
	 * The decrypted SMTP password
	 */
	public function decryptSmtpPassword(): string
	{
		return Crypt::decrypt($this->smtp_password);
	}

	/**
	 * The OAuth 2.0 access token of the account, refreshed when it expired
	 *
	 * Only when the oauth2client module is installed and the account logs in with OAuth.
	 *
	 * @return array{token: string|null, method: string}|null null when the account doesn't use OAuth. The token is null
	 *   when there is none, for example when the refresh token was refused. The method is the authentication method of
	 *   the provider in lower case, eg. "googleoauth2" or "azure".
	 * @throws Exception
	 */
	public function findOAuth2AccessToken(): ?array
	{
		if ($this->isNew() || !go()->getModule('community', 'oauth2client')) {
			return null;
		}

		$settings = $this->oauth2_account;
		if (!$settings) {
			return null;
		}

		$client = Oauth2Client::findById($settings->oauth2ClientId);
		if (!$client) {
			return ['token' => null, 'method' => ''];
		}

		$method = strtolower((string) DefaultClient::findById($client->defaultClientId)?->authenticationMethod);

		// Not authorized yet, or the refresh token was refused. The user must authorize the account again.
		if (empty($settings->token)) {
			return ['token' => null, 'method' => $method];
		}

		$client->maybeRefreshAccessToken($this, [
			'access_token' => $settings->token,
			'refresh_token' => $settings->refreshToken,
			'expires_in' => (int) $settings->expires - time()
		]);

		return [
			// it may have been refreshed
			'token' => $this->oauth2_account->token ?: null,
			'method' => $method
		];
	}

	/**
	 * The settings to connect to the IMAP server of this account
	 *
	 * With OAuth (the oauth2client module) it logs in with XOAUTH2 and a fresh access token, otherwise with the
	 * password. "tls" encryption means STARTTLS. Invalid certificates are accepted when "imapAllowSelfSigned" is set,
	 * like in the old module.
	 *
	 * @throws LoginRefusedException When the account uses OAuth but has no access token: it must be authorized again
	 * @noapi It has the password
	 */
	public function getImapConnectionSettings(): ConnectionSettings
	{
		$oauth = $this->findOAuth2AccessToken();
		if (isset($oauth)) {
			if (!isset($oauth['token'])) {
				// the user must authorize the account again, so the sync stops like for a wrong password
				throw new LoginRefusedException('OAuth2: Error retrieving token. Please update your refresh token.');
			}
			$authMethod = ConnectionSettings::AUTH_XOAUTH2;
			$secret = $oauth['token'];
		} else {
			$authMethod = ConnectionSettings::AUTH_PLAIN;
			$secret = $this->decryptPassword();
		}

		return new ConnectionSettings(
			(string) $this->host,
			$this->port,
			$this->imap_encryption === 'ssl',
			$this->imap_encryption === 'tls',
			$this->imap_allow_self_signed,
			(string) $this->username,
			$authMethod,
			$secret
		);
	}

	/**
	 * Connect and log in to the IMAP server of this account
	 *
	 * @throws Exception When the server can't be reached or refuses the login
	 */
	public function connectImap(): \go\core\imap\Connection
	{
		return $this->getImapConnectionSettings()->connect();
	}

	/**
	 * Connect and log in to the ManageSieve server of this account, which manages the filters
	 *
	 * It's the IMAP host with the Sieve port, the login of the IMAP server and its setting for invalid certificates.
	 * With "Use TLS" off the password is sent unencrypted, like in the old module.
	 *
	 * @param int $timeout Seconds to wait for the connection
	 * @throws \go\core\imap\LoginRefusedException When the server refuses the login
	 * @throws \go\core\sieve\SieveException When the server doesn't offer STARTTLS or the login method
	 * @throws Exception When the server can't be reached or doesn't speak ManageSieve, like Gmail
	 */
	public function connectSieve(int $timeout = 10): \go\core\sieve\Connection
	{
		$settings = $this->getImapConnectionSettings();
		$connection = new \go\core\sieve\Connection();
		if (!$connection->connect($settings->host, $this->sieve_port, $this->sieve_usetls, $timeout, $settings->ignoreInvalidCertificates)) {
			throw new Exception("Could not connect to the filters (ManageSieve) of " . $settings->host . ":" . $this->sieve_port . ". " . $connection->connectError);
		}
		try {
			$connection->authenticate($settings->username, $settings->getSecret(),
				$settings->authMethod === ConnectionSettings::AUTH_XOAUTH2 ? \go\core\sieve\Connection::AUTH_XOAUTH2 : \go\core\sieve\Connection::AUTH_PLAIN);
		} catch (\Throwable $e) {
			$connection->close();
			throw $e;
		}
		return $connection;
	}
}
