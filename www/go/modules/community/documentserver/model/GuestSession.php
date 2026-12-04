<?php

namespace go\modules\community\documentserver\model;

use go\core\util\Crypt;

/**
 * The cookie of a guest who opened the link of an invite
 *
 * After the guest entered the token of the link (and the password), the browser gets this cookie for the guest page
 * of that one invite. It's signed with a key derived from the private server key. It contains the token generation of
 * the invite, so it stops working when the link is sent again. The invite is checked on every request, so it also
 * stops working when the invite is revoked or expires.
 */
final class GuestSession
{
	public const COOKIE_NAME = 'go_ds_guest';

	/**
	 * Seconds that the cookie works
	 */
	public const LIFETIME = 12 * 3600;

	/**
	 * The cookie value for an invite
	 */
	public static function create(DocumentInvite $invite, ?int $expiresAt = null): string
	{
		$body = rtrim(strtr(base64_encode(json_encode([
			'i' => (int) $invite->id,
			'g' => $invite->getTokenGeneration(),
			'e' => $expiresAt ?? time() + self::LIFETIME
		], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

		return $body . '.' . self::sign($body);
	}

	/**
	 * Whether a cookie value is valid for an invite
	 */
	public static function verify(string $value, DocumentInvite $invite): bool
	{
		$parts = explode('.', $value);
		if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
			return false;
		}

		$data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
		return is_array($data)
			&& ($data['i'] ?? null) === (int) $invite->id
			&& is_string($data['g'] ?? null) && hash_equals($invite->getTokenGeneration(), $data['g'])
			&& is_int($data['e'] ?? null) && $data['e'] >= time();
	}

	private static function sign(string $body): string
	{
		return Crypt::hmac('documentserver-guest|' . $body);
	}
}
