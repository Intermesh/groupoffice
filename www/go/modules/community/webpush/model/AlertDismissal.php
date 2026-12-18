<?php

namespace go\modules\community\webpush\model;

use go\core\auth\TemporaryState;
use go\core\model\Alert;
use go\core\util\Crypt;

/**
 * Dismiss an alert when the user closes its push notification
 *
 * The service worker has no access token for the API. Every pushed alert carries a token that is signed with the
 * server key for that alert and its user, and the service worker sends it back when the notification is closed.
 */
final class AlertDismissal
{
	/**
	 * The token that allows dismissing this alert of this user
	 *
	 * @param int|string $alertId
	 * @param int|string $userId the user of the alert
	 * @return string
	 */
	public static function createToken(int|string $alertId, int|string $userId): string
	{
		return Crypt::hmac('webpush-dismiss|' . $alertId . '|' . $userId);
	}

	/**
	 * Dismiss an alert with a token of {@see createToken()}
	 *
	 * The alert is deleted as its user, like when the user dismisses it in GroupOffice, so the entity of the alert can
	 * react to it. For example, a recurring event schedules its next alert.
	 *
	 * @param int|string $alertId
	 * @param int|string $userId the user the token was created for
	 * @param string $token
	 * @return bool false when the token isn't valid for the alert and user. True when the alert was dismissed or was
	 *  already gone, because the user may have dismissed it elsewhere.
	 */
	public static function dismiss(int|string $alertId, int|string $userId, string $token): bool
	{
		$alertId = (string) $alertId;
		$userId = (string) $userId;
		if (!ctype_digit($alertId) || !ctype_digit($userId) || !hash_equals(self::createToken($alertId, $userId), $token)) {
			return false;
		}

		$alertUserId = go()->getDbConnection()
			->selectSingleValue('userId')
			->from('core_alert')
			->where('id', '=', $alertId)
			->single();

		if ($alertUserId === null || $alertUserId === false) {
			return true;
		}

		// The token was created for this user, so this can only happen when an alert ID is reused
		if ((string) $alertUserId !== $userId) {
			return false;
		}

		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState((int) $userId));
		try {
			return Alert::delete(['id' => $alertId]);
		} finally {
			// The public page has no authentication state
			go()->setAuthState($authState ?? new TemporaryState());
		}
	}
}
