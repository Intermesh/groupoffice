<?php

namespace go\modules\community\smime;

/**
 * The passwords of the certificates in the session, by e-mail account, so the user enters it once per session
 *
 * They're kept where the old smime module keeps them, so both modules share them. {@see \GO\Base\Session} only gives
 * the values of a session to the access token that the session belongs to, so another client with the same session
 * cookie doesn't get them. Without a session, like on the command line, they're kept for the request only.
 */
final class Passwords
{
	/**
	 * @var array<int, string> When there's no session
	 */
	private static array $request = [];

	public static function get(int $accountId): ?string
	{
		$values = self::values();
		$password = $values !== null ? ($values['smime']['passwords'][$accountId] ?? null) : (self::$request[$accountId] ?? null);
		return is_string($password) ? $password : null;
	}

	public static function set(int $accountId, string $password): void
	{
		$values = &self::values();
		if ($values !== null) {
			$values['smime']['passwords'][$accountId] = $password;
		} else {
			self::$request[$accountId] = $password;
		}
	}

	public static function forget(int $accountId): void
	{
		$values = &self::values();
		if ($values !== null) {
			unset($values['smime']['passwords'][$accountId]);
		}
		unset(self::$request[$accountId]);
	}

	/**
	 * The values of the session, or null without a session
	 */
	private static function &values(): ?array
	{
		$none = null;
		if (go()->getEnvironment()->isCli() || !go()->getUserId()) {
			return $none;
		}
		$session = \GO::session();
		if (!isset($session->values) || !is_array($session->values)) {
			return $none;
		}
		return $session->values;
	}
}
