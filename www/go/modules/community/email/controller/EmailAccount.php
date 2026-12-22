<?php

namespace go\modules\community\email\controller;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\mail\AccountDetector;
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
	 * Handles EmailAccount/changes
	 *
	 * @throws InvalidArguments
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}
}
