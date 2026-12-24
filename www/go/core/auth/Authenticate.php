<?php

namespace go\core\auth;

use Exception;
use go\core\db\Column;
use go\core\ErrorHandler;
use go\core\exception\Forbidden;
use go\core\exception\Unavailable;
use go\core\jmap\Request;
use go\core\jmap\State as JmapState;
use go\core\mail\Util;
use go\core\model\AppPassword;
use go\core\model\AuthAllowGroup;
use go\core\model\RememberMe;
use go\core\model\Token;
use go\core\model\User;
use go\core\orm\Query;
use go\core\util\Crypt;
use go\core\util\DateTime;
use PDO;

/**
 * Class Authenticate
 *
 * This is a helper class that should always be used to authenticate a user
 * It will be used for webclient, sync client, webdav client
 */
class Authenticate
{

	/**
	 * Cache password logins for this number of seconds to
	 * (JH: I hate it when people don't finish their)
	 */
	const CACHE_PASSWORD_LOGIN = 60;

	/**
	 * Failed attempts per username+IP before throttling starts
	 */
	const THROTTLE_MAX_USER_FAILURES = 5;

	/**
	 * Failed attempts per IP (any username) before throttling starts
	 */
	const THROTTLE_MAX_IP_FAILURES = 25;

	/**
	 * Seconds after which the failure counters are forgotten when no new failure occurs
	 */
	const THROTTLE_WINDOW = 900;

	/**
	 * Maximum back-off in seconds
	 */
	const THROTTLE_MAX_DELAY = 900;

	private array $primaryAuthenticators;
	private array $secondaryAuthenticators;

	private array $externalAuthenticators;


	/**
	 * Get the primary authenticator used with password login.
	 *
	 * @return PrimaryAuthenticator|false
	 */
	public function getPrimaryAuthenticatorForUser($username)
	{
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

	public function getExternalAuthenticatorsForUser($username): array
	{
		$auths = [];
		foreach ($this->getExternalAuthenticators() as $authenticator) {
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
	 * Get all the secondary authenticators. For example OTP auth after the password login.
	 *
	 * @return SecondaryAuthenticator[]
	 */
	public function getSecondaryAuthenticators(): array
	{
		$this->populateAuthenticators();

		return $this->secondaryAuthenticators;
	}

	/**
	 * Get all the external authenticators. For example OpenID Connect.
	 * @return array
	 */
	public function getExternalAuthenticators(): array
	{
		$this->populateAuthenticators();

		return $this->externalAuthenticators;
	}

	private function populateAuthenticators()
	{
		if (!isset($this->primaryAuthenticators)) {
			$authMethods = Method::find()->orderBy(['sortOrder' => 'DESC'])->all();
			$this->secondaryAuthenticators = [];
			$this->primaryAuthenticators = [];
			$this->externalAuthenticators = [];
			foreach ($authMethods as $method) {
				$authenticator = $method->getAuthenticator();
				if ($authenticator instanceof PrimaryAuthenticator) {
					$this->primaryAuthenticators[] = $authenticator;
				} else if ($authenticator instanceof SecondaryAuthenticator) {
					$this->secondaryAuthenticators[] = $authenticator;
				} else {
					$this->externalAuthenticators[] = $authenticator;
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
	 * Appends the default authentication domain to a username without a domain.
	 *
	 * Local users (created in the database, not by an authenticator like LDAP) are left untouched.
	 */
	private function applyDefaultDomain(string $username): string
	{
		$domain = go()->getSettings()->defaultAuthenticationDomain;

		if (!$domain || str_contains($username, '@') || $this->isLocalUser($username)) {
			return $username;
		}

		return $username . '@' . $domain;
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


	private function throttleKeys(string $username, string $scope): array
	{
		if(go()->getEnvironment()->isCli()) {
			return [];
		}
		$ip = Request::get()->getRemoteIpAddress();
		$keys = [
			'login-throttle-' . $scope . '-u-' . md5(strtolower($username) . '|' . $ip) => self::THROTTLE_MAX_USER_FAILURES,
			'login-throttle-' . $scope . '-ip-' . md5($ip) => self::THROTTLE_MAX_IP_FAILURES
		];

		if($scope === 'recovery') {
			// A recovery request sends a message to the address. That must be limited for all IP addresses together,
			// otherwise somebody can flood a mailbox by using many addresses.
			$keys['login-throttle-recovery-e-' . md5(strtolower($username))] = self::THROTTLE_MAX_USER_FAILURES;
		}

		return $keys;
	}

	/**
	 * Throws when too many failed logins occurred recently for this username/IP.
	 *
	 * Also used with scope "recovery" for requests to send a password recovery message. Then $username is the e-mail
	 * address and every request is counted with {@see registerFailure()}.
	 *
	 * @throws Forbidden
	 */
	public function checkThrottle(string $username, string $scope = 'password'): void
	{
		foreach($this->throttleKeys($username, $scope) as $key => $max) {
			$state = go()->getCache()->get($key);
			if($state && $state['lockedUntil'] > time()) {
				throw new Forbidden($scope === 'recovery' || $scope === 'recover' ?
					go()->t("Too many password recovery requests. Please try again later.") :
					go()->t("Too many failed login attempts. Please try again later."));
			}
		}
	}

	/**
	 * Count a failed login and apply exponential back-off: delay doubles for every failure past the limit.
	 */
	public function registerFailure(string $username, string $scope = 'password'): void
	{
		foreach($this->throttleKeys($username, $scope) as $key => $max) {
			$state = go()->getCache()->get($key) ?: ['count' => 0, 'lockedUntil' => 0];
			$state['count']++;
			if($state['count'] >= $max) {
				$delay = min(self::THROTTLE_MAX_DELAY, 30 * (2 ** min(20, $state['count'] - $max)));
				$state['lockedUntil'] = time() + $delay;
			}
			go()->getCache()->set($key, $state, true, self::THROTTLE_WINDOW + self::THROTTLE_MAX_DELAY);
		}
	}

	public function clearThrottle(string $username, string $scope = 'password'): void
	{
		// Only the username+IP counter is reset, so a valid login can't be used to reset the IP counter.
		$keys = array_keys($this->throttleKeys($username, $scope));
		if($keys) {
			go()->getCache()->delete($keys[0]);
		}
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

	private function logFailure(string $username, string $scope = 'password'): void
	{
		$this->registerFailure($username, $scope);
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
		$username = $this->applyDefaultDomain($username);

		go()->debug("Authenticating " . $username);

		$this->checkThrottle($username);

		if ($password === '') {
			// An LDAP server may accept a bind with a valid DN and an empty password as an "unauthenticated bind"
			// (RFC 4513 5.1.2). Never pass an empty password to an authenticator.
			return $this->failWithoutAuthenticator($username);
		}

		// Keyed with the server key, so the cache can't be used to check passwords
		$cacheKey = 'login-' . Crypt::hmac($username . '|' . $password);

		if (!go()->getSettings()->maintenanceMode && $cache = go()->getCache()->get($cacheKey)) {
			// The user may have been disabled or the IP address may not be allowed since the login was cached
			$this->assertUserIdMayLogin($cache[0]->id);
			$this->clearThrottle($username);
			$this->usedPasswordAuthenticator = $cache[1];
			return $cache[0];
		}

		$authenticator = $this->getPrimaryAuthenticatorForUser($username);

		if (!$authenticator) {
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

		$this->clearThrottle($username);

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

	/**
	 * Login for protocols that don't support a second factor (DAV, ActiveSync).
	 *
	 * App passwords are tried first because that is cheap (indexed lookup + fast hash) and must not count as a
	 * failed regular login. When "forceAppPasswords" is enabled only app passwords are accepted.
	 *
	 * @param string $protocol The app password scope: 'dav' or 'activesync'
	 * @return false|User
	 * @throws Forbidden|Unavailable
	 */
	public function appLogin(string $username, string $password, string $protocol): bool|User
	{
		$force = go()->getSettings()->forceAppPasswords;

		if (AppPassword::looksLikeSecret($password)) {
			// When not forced a miss is no failure yet, it might be a regular password.
			$user = $this->appPasswordLogin($username, $password, $protocol, $force);
			if ($user || $force) {
				return $user;
			}
		} else if ($force) {
			// Can't be an app password, don't bother the database.
			User::fireEvent(User::EVENT_BADLOGIN, $username, null);
			$this->logFailure($username, 'apppassword');
			return false;
		}

		return $this->passwordLogin($username, $password);
	}

	/**
	 * Authenticate with an app password.
	 *
	 * @param string $protocol 'dav' (WebDAV, CalDAV and CardDAV) or 'activesync'
	 * @param bool $countFailure Register a failed attempt for throttling and fail2ban. Disable when a regular
	 *  password login follows that will do this itself.
	 * @return false|User
	 * @throws Forbidden|Unavailable
	 */
	public function appPasswordLogin(string $username, string $password, string $protocol, bool $countFailure = true): bool|User
	{
		$username = $this->applyDefaultDomain($username);

		go()->debug("App password auth for " . $username . " (protocol: " . $protocol . ")");

		$this->checkThrottle($username, 'apppassword');

		// Only ids are cached, never the user entity. The app password is re-checked on every request so a
		// deletion takes effect immediately, and the user checks below are always executed.
		$cacheKey = 'apppw-' . hash('sha256', $username . '|' . $protocol . '|' . $password);
		$cached = !go()->getSettings()->maintenanceMode ? go()->getCache()->get($cacheKey) : null;

		if (is_array($cached)) {
			[$userId, $appPasswordId] = $cached;
			$appPassword = $this->findAppPasswords($userId, $protocol)
				->andWhere('cap.id', '=', $appPasswordId)
				->single();

			$user = $appPassword ? User::findById($userId) : null;
			if ($user && strcasecmp($user->username, $username) === 0) {
				$this->clearThrottle($username, 'apppassword');
				$this->assertUserMayLogin($user);
				$this->touchAppPassword($appPassword);
				return $user;
			}
			go()->getCache()->delete($cacheKey);
		}

		$user = User::find()->where(['username' => $username])->single();

		if (!$user) {
			// No dummy hash needed: verifying is a cheap sha256, so unknown and known users take equally long.
			go()->log("App password for '$username' rejected: unknown user");
			if ($countFailure) {
				$this->logFailure($username, 'apppassword');
			}
			return false;
		}

		// Only fetch the app passwords that are valid for this protocol, so we never verify a
		// password that can't be used here anyway.
		foreach ($this->findAppPasswords($user->id, $protocol) as $appPassword) {
			if (!$appPassword->verifyPassword($password)) {
				continue;
			}

			go()->log("App password login success for " . $username);
			$this->clearThrottle($username, 'apppassword');
			$this->assertUserMayLogin($user);

			go()->getCache()->set($cacheKey, [$user->id, $appPassword->id], true, self::CACHE_PASSWORD_LOGIN);
			$this->touchAppPassword($appPassword);

			return $user;
		}

		if ($countFailure) {
			User::fireEvent(User::EVENT_BADLOGIN, $username, null);
			$this->logFailure($username, 'apppassword');
		}

		return false;
	}

	/**
	 * Find the app passwords of a user that are valid for the given protocol
	 *
	 * Only the properties needed for authentication are loaded.
	 *
	 * @return Query<AppPassword>
	 */
	private function findAppPasswords(int|string $userId, string $protocol): Query
	{
		return AppPassword::find(['id', 'userId', 'passwordHash', 'lastUsedAt', 'lastUsedIp'])
			->join('core_app_password_scope', 's', 's.appPasswordId = cap.id')
			->where(['cap.userId' => $userId, 's.protocol' => $protocol]);
	}

	/**
	 * Registers the use of an app password.
	 *
	 * To keep frequent DAV/ActiveSync requests cheap it only saves when the day or the IP changed.
	 */
	private function touchAppPassword(AppPassword $appPassword): void
	{
		$today = new DateTime();
		$ip = Request::get()->getRemoteIpAddress();

		if (isset($appPassword->lastUsedAt) && $appPassword->lastUsedAt->format('Y-m-d') === $today->format('Y-m-d')
			&& ($appPassword->lastUsedIp ?? null) === $ip) {
			return;
		}

		$appPassword->lastUsedAt = $today;
		$appPassword->lastUsedIp = $ip;

		if (!$appPassword->save()) {
			go()->warn("Could not save last usage of app password " . $appPassword->id);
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
		if ($primary && !($primary instanceof Password)) {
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
		if (!$token) {
			return false;
		}

		User::fireEvent(User::EVENT_LOGOUT, $token->getUser(), $token);

		$token->oldLogout();
		Token::delete($token->primaryKeyValues());
		Token::unsetCookie();

		go()->getLanguage()->unsetCookie();

		return true;
	}

	public function refreshToken($accessToken)
	{
		$token = Token::find()->where(['accessToken' => $accessToken])->single();
		if ($token && $token->isAuthenticated()) {
			$this->assertUserIdMayLogin($token->userId);
			$token->refresh();
		}
		return $token;
	}
}
