<?php

namespace go\modules\community\email\controller;

use go\core\db\Query;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\mail\AccountDetector;
use go\core\mail\LoginCheck;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\util\ArrayObject;
use go\modules\community\email\model;


/**
 * The JMAP methods of e-mail accounts
 *
 * Reading needs read permission on the account. Creating accounts and changing their server settings needs the
 * "Change accounts" right, see {@see model\EmailAccount::mayChangeAccounts()}. The other settings need write
 * permission and destroying needs manage permission on the account.
 *
 * @extends EntityController<\go\modules\community\email\model\EmailAccount>
 */
class EmailAccount extends EntityController
{
	/**
	 * The properties {@see findAndSet()} may change, with the old names it accepts too
	 */
	private const FIND_AND_SET_PROPERTIES = [
		'password' => 'password',
		'smtpUsername' => 'smtp_username',
		'smtpPassword' => 'smtp_password',
	];

	protected function entityClass(): string
	{
		return model\EmailAccount::class;
	}

	/**
	 * The labels are no column, so canUpdate() doesn't see them as a change that needs write permission
	 */
	protected function canUpdateBeforePatch(\go\core\jmap\Entity $entity, array $properties): bool
	{
		return !array_key_exists('labels', $properties) || $entity->hasPermissionLevel(Acl::LEVEL_WRITE);
	}

	/**
	 * Handles EmailAccount/query
	 *
	 * @throws InvalidArguments
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles EmailAccount/get
	 *
	 * @throws \Exception
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles EmailAccount/set
	 *
	 * @see https://jmap.io/spec-core.html#/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Set the IMAP and SMTP password of all accounts with an IMAP user name
	 *
	 * A mail server can reset the passwords of the accounts of a user with this, so the administrator doesn't have to
	 * change each account in GroupOffice. Use an API key of a user that may change the accounts.
	 *
	 * Params: "username" (required), "password", "smtpUsername" and "smtpPassword". When "smtpUsername" isn't given,
	 * the SMTP login is cleared and not forced. The old names "smtp_username" and "smtp_password" are accepted too.
	 *
	 * @apiParam string username Required. The IMAP user name of the accounts
	 * @apiParam string password The new IMAP password
	 * @apiParam string smtpUsername The SMTP user name. Without it the SMTP login is cleared and not forced.
	 * @apiParam string smtpPassword The new SMTP password
	 * @apiPermission Checked in EmailAccount/set (defaultSet()): write permission on each account and the "Change accounts" right, because the passwords are server settings.
	 * @throws InvalidArguments|NotFound
	 */
	public function findAndSet(array $params): ArrayObject
	{
		if (!isset($params['username']) || !is_string($params['username'])) {
			throw new InvalidArguments('IMAP Username is required');
		}

		/** @var string[] $accountIds */
		$accountIds = model\EmailAccount::find()
			->selectSingleValue('em_accounts.id')
			->where(['username' => $params['username']])
			->filter(['permissionLevel' => Acl::LEVEL_WRITE])
			->all();

		if (count($accountIds) < 1) {
			throw new NotFound('No IMAP accounts found in system for ' . $params['username']);
		}

		$values = [];
		foreach (self::FIND_AND_SET_PROPERTIES as $name => $oldName) {
			if (array_key_exists($name, $params)) {
				$values[$name] = $params[$name];
			} else if (array_key_exists($oldName, $params)) {
				$values[$name] = $params[$oldName];
			}
		}

		$values['forceSmtpLogin'] = isset($values['smtpUsername']);

		// Empty SMTP login and password in case of no SMTP password enforcement
		if (!$values['forceSmtpLogin']) {
			$values['smtpUsername'] = null;
			$values['smtpPassword'] = '';
		}

		$update = [];
		foreach ($accountIds as $id) {
			$update[$id] = $values;
		}
		return $this->defaultSet(['update' => $update]);
	}

	/**
	 * Find the IMAP and SMTP settings of an e-mail address, for a new account
	 *
	 * See {@see AccountDetector} for where it looks. With a password it logs in to check the settings and to find the
	 * user name. The response has the properties of EmailAccount, so a client puts them in its form:
	 * "found", "source" ("autoconfig", "dns" or "guess"), "host", "port", "imapEncryption", "username", "smtpHost",
	 * "smtpPort", "smtpEncryption", "smtpUsername" (null to send without a login), and "imapLogin" and "smtpLogin":
	 * "ok", "refused", "failed" when the server couldn't be reached, or null when no login was tried, with the reason
	 * in "imapError" and "smtpError".
	 *
	 * @apiParam string email Required. The e-mail address
	 * @apiParam string password The password, to check the settings
	 * @apiPermission The "Change accounts" right of the module, which creating accounts needs too. The server connects
	 *   to the hosts the domain of the address points to.
	 * @throws InvalidArguments|Forbidden
	 */
	public function detect(array $params): ArrayObject
	{
		if (!model\EmailAccount::mayChangeAccounts()) {
			throw new Forbidden("You may not create e-mail accounts");
		}
		if (!isset($params['email']) || !is_string($params['email'])) {
			throw new InvalidArguments("email is required");
		}
		$password = $params['password'] ?? null;
		if (isset($password) && !is_string($password)) {
			throw new InvalidArguments("password must be a string");
		}

		try {
			$detector = new AccountDetector(trim($params['email']));
		} catch (\InvalidArgumentException) {
			throw new InvalidArguments("Invalid e-mail address");
		}

		// the logins may take a while
		go()->getEnvironment()->setMaxExecutionTime(120);
		$result = $detector->detect($password);

		return new ArrayObject(isset($result) ? ['found' => true] + $result : ['found' => false]);
	}

	/**
	 * Log in to the IMAP and SMTP server with the settings of an account, before they're saved
	 *
	 * The params are the server properties of EmailAccount: "host", "port", "imapEncryption", "imapAllowSelfSigned",
	 * "username", "password", "smtpHost", "smtpPort", "smtpEncryption", "smtpAllowSelfSigned", "smtpUsername" (null to
	 * send without a login), "smtpPassword" and "forceSmtpLogin" (log in to SMTP with the IMAP login). With "id" of an
	 * existing account, a password that isn't given is the stored one. An account that logs in with OAuth isn't
	 * checked then.
	 *
	 * The response has "imapLogin" and "smtpLogin": "ok", "refused", "failed" when the server couldn't be reached, or
	 * null when it wasn't checked, with the reason in "imapError" and "smtpError".
	 *
	 * @apiParam string id An existing account, for its stored passwords
	 * @apiParam string host Required
	 * @apiParam int port Required
	 * @apiParam string username Required
	 * @apiPermission The "Change accounts" right of the module, and write permission on the account of "id". The server
	 *   connects to the given hosts, with the stored password of the account when no password is given.
	 * @throws InvalidArguments|Forbidden|NotFound
	 */
	public function verify(array $params): ArrayObject
	{
		if (!model\EmailAccount::mayChangeAccounts()) {
			throw new Forbidden("You may not change the server settings of e-mail accounts");
		}

		$account = null;
		if (isset($params['id'])) {
			$account = $this->getEntity((string) $params['id']);
			if (!$account) {
				throw new NotFound();
			}
			if (!$account->hasPermissionLevel(Acl::LEVEL_WRITE)) {
				throw new Forbidden();
			}
		}

		$string = function (string $name, bool $required = false) use ($params): ?string {
			$value = $params[$name] ?? null;
			if ((isset($value) && !is_string($value)) || ($required && (!isset($value) || trim($value) === ''))) {
				throw new InvalidArguments($name . " must be a string");
			}
			return isset($value) ? trim($value) : null;
		};
		$encryption = function (string $name) use ($params): string {
			$value = strtolower((string) ($params[$name] ?? ''));
			if (!in_array($value, ['', 'ssl', 'tls'], true)) {
				throw new InvalidArguments("Invalid " . $name);
			}
			return $value;
		};

		$host = $string('host', true);
		$username = $string('username', true);
		$password = $params['password'] ?? null;
		$smtpHost = $string('smtpHost');
		$smtpUsername = $string('smtpUsername');
		$smtpPassword = $params['smtpPassword'] ?? null;
		if ((isset($password) && !is_string($password)) || (isset($smtpPassword) && !is_string($smtpPassword))) {
			throw new InvalidArguments("The passwords must be strings");
		}

		$result = ['imapLogin' => null, 'imapError' => null, 'smtpLogin' => null, 'smtpError' => null];

		$oauth = isset($account) && ($password ?? '') === '' && $account->findOAuth2AccessToken() !== null;
		if ($oauth) {
			return new ArrayObject($result);
		}

		if (($password ?? '') === '' && isset($account)) {
			$password = $account->decryptPassword();
		}
		if (!empty($params['forceSmtpLogin'])) {
			// the IMAP login, as the mailer uses it
			$smtpUsername = $username;
			$smtpPassword = $password;
		} else if (($smtpPassword ?? '') === '' && isset($account) && $smtpUsername !== null && $smtpUsername !== '') {
			$smtpPassword = $account->decryptSmtpPassword();
		}

		go()->getEnvironment()->setMaxExecutionTime(60);

		$imap = LoginCheck::imap($host, (int) ($params['port'] ?? 143), $encryption('imapEncryption'),
			!empty($params['imapAllowSelfSigned']), [$username], (string) $password);
		$result['imapLogin'] = $imap['status'];
		$result['imapError'] = $imap['error'];

		if ($smtpHost !== null && $smtpHost !== '') {
			$smtp = LoginCheck::smtp($smtpHost, (int) ($params['smtpPort'] ?? 25), $encryption('smtpEncryption'),
				!empty($params['smtpAllowSelfSigned']), $smtpUsername, $smtpPassword);
			$result['smtpLogin'] = $smtp['status'];
			$result['smtpError'] = $smtp['error'];
		}

		return new ArrayObject($result);
	}

	/**
	 * Handles EmailAccount/changes
	 *
	 * @throws InvalidArguments
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * How far the first sync of the accounts is: the messages that are indexed and the messages on the mail server
	 *
	 * Only the accounts that the user may read and that have mailboxes that aren't indexed completely are in the list.
	 * The total counts the mailboxes that were synced at least once, so it grows during the first sync.
	 *
	 * @apiNoParams
	 * @apiPermission Read permission on each account; the others are left out
	 * @apiReadOnly
	 * @return ArrayObject With "list": {id, indexed, total}[]
	 */
	public function syncProgress(array $params): ArrayObject
	{
		$db = go()->getDbConnection();
		// the permission first: a large installation can have many accounts that aren't complete
		/** @var int[] $ids */
		$ids = model\EmailAccount::find()
			->selectSingleValue('em_accounts.id')
			->filter(['permissionLevel' => Acl::LEVEL_READ])
			->andWhere('em_accounts.id', 'IN', (new Query())
				->selectSingleValue('emailAccountId')
				->from('email_mailbox')
				->where('noSelect', '=', 0)
				->andWhere('(fillUid IS NOT NULL OR syncedAt IS NULL)'))
			->all();
		$list = [];
		foreach ($ids as $id) {
			$total = (int) $db->selectSingleValue('SUM(totalEmails)')->from('email_mailbox')
				->where(['emailAccountId' => $id, 'noSelect' => 0])->single();
			$indexed = (int) $db->selectSingleValue('COUNT(*)')->from('email_map', 'm')
				->join('email_mailbox', 'b', 'b.id = m.mailboxId')
				->where('b.emailAccountId', '=', $id)->single();
			$list[] = ['id' => (string) $id, 'indexed' => min($indexed, $total), 'total' => $total];
		}
		return new ArrayObject(['list' => $list]);
	}
}
