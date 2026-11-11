<?php

namespace go\core\auth;

use Exception;
use go\core\db\Column;
use go\core\ErrorHandler;
use go\core\exception\Forbidden;
use go\core\exception\Unavailable;
use go\core\mail\Util;
use go\core\model\AuthAllowGroup;
use go\core\model\RememberMe;
use go\core\model\Token;
use go\core\model\User;
use go\core\jmap\Request;
use go\core\util\Crypt;
use go\core\util\DateTime;
use go\core\jmap\State as JmapState;
use go\modules\community\addressbook\model\Contact;
use PDO;

/**
 * Class Authenticate
 *
 * This is a helper class that should always be used to authenticate a user
 * It will be used for webclient, sync client, webdav client
 */
class Authenticate {

	/**
	 * Cache password logins for this number of seconds to
	 * (JH: I hate it when people don't finish their)
	 */
	const CACHE_PASSWORD_LOGIN = 60;

	private $primaryAuthenticators;
	private $secondaryAuthenticators;


	/**
	 * Get the primary authenticator used with password login.
	 *
	 * @return PrimaryAuthenticator|false
	 */
	public function getPrimaryAuthenticatorForUser($username) {
		$this->populateAuthenticators();
		foreach ($this->getPrimaryAuthenticators() as $authenticator) {
			if ($authenticator->isAvailableFor($username)) {
				return $authenticator;
			}
		}

		return false;
	}

	public function getSecondaryAuthenticatorsForUser($username): array
	{
		$auths = [];
		foreach ($this->getSecondaryAuthenticators() as $authenticator) {
			if ($authenticator->isAvailableFor($username)) {
				$auths[] = $authenticator;
			}
		}

		return $auths;

	}

	/**
	 * Get all the primary authenticators
	 *
	 * @return PrimaryAuthenticator[]
	 */
	public function getPrimaryAuthenticators(): array
	{
		$this->populateAuthenticators();

		return $this->primaryAuthenticators;
	}

	/**
	 * Get all the primary authenticators
	 *
	 * @return SecondaryAuthenticator[]
	 */
	public function getSecondaryAuthenticators(): array
	{

		$this->populateAuthenticators();

		return $this->secondaryAuthenticators;
	}

	private function populateAuthenticators() {
		if(!isset($this->primaryAuthenticators)) {
			$authMethods = Method::find()->orderBy(['sortOrder' => 'DESC'])->all();
			$this->secondaryAuthenticators = [];
			$this->primaryAuthenticators = [];
			foreach ($authMethods as $method) {
				$authenticator = $method->getAuthenticator();
				if ($authenticator instanceof PrimaryAuthenticator) {
					$this->primaryAuthenticators[] = $authenticator;
				} else {
					$this->secondaryAuthenticators[] = $authenticator;
				}
			}
		}
	}


	/**
	 * Checks if this user was created in the database and not by an authenticator like LDAP or IMAP
	 *
	 * @param $username
	 * @return bool
	 * @throws Exception
	 */
	private function isLocalUser($username): bool
	{
		return go()->getDbConnection()
			->selectSingleValue('id')
			->from('core_auth_password', 'p')
			->join('core_user', 'u', 'u.id=p.userId')
			->where('username', '=', explode('@', $username)[0])
			->single() != null;
	}

	/**
	 * Danger: Set's a user to authenticated state
	 * @param User $user
	 * @return Token
	 * @throws Exception
	 */
	public function setAuthenticated(User $user): Token
	{
		// Used by external logins (OpenID Connect, OAuth2) that bypass passwordLogin(), so the same rules must apply.
		$this->assertUserIdMayLogin($user->id);

		$token = new Token();
		$token->userId = $user->id;
		$token->setAuthenticated(true);

		$token->setCookie();

		return $token;
	}


	/**
	 * Fail a password login that is rejected before an authenticator checks it.
	 *
	 * Does a password_verify for timing attacks as this would be done for a valid user.
	 */
	private function failWithoutAuthenticator(string $username): false
	{
		// nosemgrep: detected-bcrypt-hash
		password_verify("randomboguspasswordstring", '$2y$10$wkP8uDjY/tt5GNrfJJO9SOknqStW0POBn5Z4zpctuQkMP7pibTz2m');

		User::fireEvent(User::EVENT_BADLOGIN, $username, null);

		$this->logFailure($username);

		return false;
	}

	private function logFailure(string $username): void
	{
		// Don't change log message as fail2ban relies on it
		ErrorHandler::log("Password authentication failed for '" . $username . "' from IP: '" . Request::get()->getRemoteIpAddress() . "'");
	}

	/**
	 * Does the password authentication.
	 *
	 * Our web interface may require secondary authenticator like OTP. But some other protocols like DAV and ActiveSync
	 * only require a username and password.
	 *
	 * @param string $username
	 * @param string $password
	 * @return false|User For performance reasons the user is fetched read only and partially with properties: ['id', 'username', 'password', 'enabled']
	 * @throws Exception
	 */
	public function passwordLogin(string $username, string $password): bool|User
	{
		$isLocalUser = $this->isLocalUser($username);

		go()->debug("Auth ". $username . " is " . ($isLocalUser ? "local" : "not local"));
		// When the user is local don't use
		if(!$isLocalUser && !str_contains($username, '@') && go()->getSettings()->defaultAuthenticationDomain) {
			$username .= '@' . go()->getSettings()->defaultAuthenticationDomain;
		}

		go()->debug("Authenticating " . $username);

		if ($password === '') {
			// An LDAP server may accept a bind with a valid DN and an empty password as an "unauthenticated bind"
			// (RFC 4513 5.1.2). Never pass an empty password to an authenticator.
			return $this->failWithoutAuthenticator($username);
		}

		// Keyed with the server key, so the cache can't be used to check passwords
		$cacheKey = 'login-' . Crypt::hmac($username . '|' . $password);

		if(!go()->getSettings()->maintenanceMode && $cache = go()->getCache()->get($cacheKey)) {
			// The user may have been disabled or the IP address may not be allowed since the login was cached
			$this->assertUserIdMayLogin($cache[0]->id);
			$this->usedPasswordAuthenticator = $cache[1];
			return $cache[0];
		}

		$authenticator = $this->getPrimaryAuthenticatorForUser($username);

		if(!$authenticator) {
			// If we get here then the given username doesn't exist.
			return $this->failWithoutAuthenticator($username);
		}

		$this->usedPasswordAuthenticator = $authenticator;

		go()->log("Trying: " . get_class($authenticator));

		if (!($user = $authenticator->authenticate($username, $password))) {

			User::fireEvent(User::EVENT_BADLOGIN, $username, null);
			$this->logFailure($username);
			return false;
		}

		go()->log("success");

		$this->assertUserMayLogin($user);

		if ($authenticator->needsCache()) {
			go()->getCache()->set($cacheKey, [$user, $authenticator], true, self::CACHE_PASSWORD_LOGIN);
		}

		return $user;

	}

	/**
	 * Throws when the user may not login at all (disabled, IP not allowed, maintenance).
	 *
	 * Must be used by every way of logging in that doesn't use passwordLogin(), like remember me and refreshing a token.
	 *
	 * @throws Forbidden|Unavailable
	 */
	public function assertUserIdMayLogin(int|string $userId): void
	{
		$user = User::find(['id', 'enabled'], true)->where(['id' => $userId])->single();
		if (!$user) {
			throw new Forbidden(go()->t("Your account has been disabled."));
		}

		$this->assertUserMayLogin($user);
	}

	/**
	 * Throws when the user may not login at all (disabled, IP not allowed, maintenance).
	 *
	 * @throws Forbidden|Unavailable
	 */
	private function assertUserMayLogin(User $user): void
	{
		if (!$user->enabled) {
			throw new Forbidden(go()->t("Your account has been disabled."));
		}

		if (!go()->getEnvironment()->isCli()) {
			$ip = Request::get()->getRemoteIpAddress();
			if (!AuthAllowGroup::isAllowed($user, $ip)) {
				throw new Forbidden(str_replace('{ip}', $ip, go()->t("You are not allowed to login from IP address {ip}.")));
			}
		}

		if (go()->getSettings()->maintenanceMode && !$user->isAdmin()) {
			throw new Unavailable(go()->t("Service unavailable. Maintenance mode is enabled."));
		}
	}

	private $usedPasswordAuthenticator;

	/**
	 * @return ?PrimaryAuthenticator
	 */
	public function getUsedPasswordAuthenticator(): ?PrimaryAuthenticator
	{
		return $this->usedPasswordAuthenticator;
	}

	/**
	 * Send a password recovery link to the user with this e-mail or recovery e-mail address
	 *
	 * @param string $email The address from the request. The link is sent to the matching address of the user.
	 * @return bool False when there's no such user or the password is managed elsewhere, like LDAP
	 * @throws Exception
	 */
	public function sendRecoveryMail($email): bool
	{
		$email = trim($email);

		$users = User::find([
			'id',
			'username',
			'email',
			'recoveryEmail'
		])
			->where(['email' => $email])
			->orWhere(['recoveryEmail' => $email])
			->all();

		// The database also finds look-alike addresses, see Util::isSameAddress()
		$user = $to = null;
		foreach ($users as $candidate) {
			foreach ([$candidate->email, $candidate->recoveryEmail] as $address) {
				if (Util::isSameAddress($address, $email)) {
					$user = $candidate;
					$to = $address;
					break 2;
				}
			}
		}

		if (!$user) {
			go()->debug("User not found");
			return false;
		}

		$primary = $this->getPrimaryAuthenticatorForUser($user->username);
		// if no primary authenticator was found then also allow password recovery to create a password
		if($primary && !($primary instanceof Password)) {
			go()->debug("Authenticator doesn't support recovery");
			return false;
		}
		$user->sendRecoveryMail($to);
		return true;
	}

	/**
	 * Find the user of a password recovery hash that was sent less than an hour ago
	 *
	 * @param mixed $hash The hash from the request. Only a string of 40 lowercase hexadecimal characters is accepted,
	 *  as created by {@see User::sendRecoveryMail()}. A number would otherwise be compared numerically with the column
	 *  by MySQL and match a hash that starts with the same digits.
	 * @return false|User
	 * @throws Exception
	 */
	public function recovery(mixed $hash): false|User
	{
		if (!is_string($hash) || !preg_match('/^[0-9a-f]{40}$/', $hash)) {
			return false;
		}
		$oneHourAgo = new DateTime('-1 hour');
		$user = User::find()
			->where('recoveryHash = :hash AND recoverySendAt > :time')
			->bind(':hash', $hash, PDO::PARAM_STR)
			->bind(':time', $oneHourAgo->format(Column::DATETIME_FORMAT))
			->single();
		if (empty($user) || !$user->checkRecoveryHash($hash)) {
			return false;
		}
		return $user;
	}

	/**
	 * @throws Exception
	 */
	public function logout(): bool
	{
		// Otherwise the remember me login keeps working for anyone who has a copy of the cookie
		RememberMe::deleteByCookie();
		RememberMe::unsetCookie();
		$state = new JmapState();
		$token = $state->getToken();
		if(!$token) {
			return false;
		}

		User::fireEvent(User::EVENT_LOGOUT, $token->getUser(), $token);

		$token->oldLogout();
		Token::delete($token->primaryKeyValues());
		Token::unsetCookie();

		go()->getLanguage()->unsetCookie();

		return true;
	}

	public function refreshToken($accessToken) {
		$token = Token::find()->where(['accessToken' => $accessToken])->single();
		if ($token && $token->isAuthenticated()) {
			$this->assertUserIdMayLogin($token->userId);
			$token->refresh();
		}
		return $token;
	}
}
