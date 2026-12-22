<?php

namespace go\modules\community\email\sync;

use go\core\db\Criteria;
use go\core\db\Query;
use go\core\model\Group;
use go\core\model\Module;
use go\core\model\Token;
use go\core\util\DateTime;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\UserSettings;

/**
 * Which e-mail accounts are synced: only those of users who use this module
 *
 * The index of all accounts of a large installation costs a lot of space and time, while users of the old e-mail module
 * don't need it. A user uses this module when they chose it ({@see UserSettings::$mailClient}) or when the old module
 * isn't available to them.
 *
 * The cron job syncs the accounts that these users own or that are shared with them, and the accounts that a user picked
 * for an AI assistant, as its tools read the index. The access that administrators have to every account doesn't count,
 * otherwise one administrator would start the sync of all accounts.
 */
final class SyncedAccounts
{
	/**
	 * A user is online when their client used the API in the last minutes, see {@see Token::activity()}
	 */
	const ONLINE_MINUTES = 15;

	/**
	 * The IDs of the accounts to sync
	 *
	 * @param bool $online Only those of users who are online
	 */
	public static function ids(bool $online = false): Query
	{
		$shared = (new Query())
			->selectSingleValue('ag.aclId')
			->from('core_acl_group', 'ag')
			->join('core_user_group', 'ug', 'ug.groupId = ag.groupId')
			->where('ag.groupId', '!=', Group::ID_ADMINS)
			->andWhere('ug.userId', 'IN', self::userIds($online));

		$criteria = (new Criteria())
			->where('a.user_id', 'IN', self::userIds($online))
			->orWhere('a.acl_id', 'IN', $shared);

		if (!$online && go()->getModule('community', 'mcp')) {
			$criteria->orWhere('a.id', 'IN', (new Query())
				->selectSingleValue('CAST(ke.entityId AS UNSIGNED)')
				->from('mcp_key_entity', 'ke')
				->join('mcp_key', 'k', 'k.id = ke.keyId')
				->join('core_user', 'ku', 'ku.id = k.userId AND ku.enabled = 1')
				->where('ke.entityTypeId', '=', EmailAccount::entityType()->getId())
				->andWhere('k.expiresAt', '>', new DateTime()));
		}

		return (new Query())->selectSingleValue('a.id')->from('em_accounts', 'a')->where($criteria);
	}

	/**
	 * Whether a request of the current user may sync the account: they use this module, so also an account that they
	 * open as administrator, or the cron job syncs it too
	 */
	public static function mayRequest(int $accountId): bool
	{
		$userId = go()->getAuthState()?->getUserId();
		return ($userId && self::isUser((int) $userId))
			|| self::ids()->andWhere('a.id', '=', $accountId)->single() !== null;
	}

	/**
	 * Whether the user uses this module
	 */
	public static function isUser(int $userId): bool
	{
		return self::userIds()->andWhere('u.id', '=', $userId)->single() !== null;
	}

	/**
	 * The IDs of the users who use this module
	 */
	private static function userIds(bool $online = false): Query
	{
		$query = (new Query())
			->selectSingleValue('u.id')
			->from('core_user', 'u')
			->join('email_user_settings', 'eus', 'eus.userId = u.id', 'LEFT')
			->where('u.enabled', '=', 1)
			->andWhere((new Criteria())
				->where('u.id', 'IN', self::adminIds())
				->orWhere('u.id', 'IN', self::userIdsOfModule((int) Module::findByName('community', 'email', null)?->id)));

		$legacy = Module::findByName('legacy', 'email');
		if ($legacy && $legacy->isAvailable()) {
			$query->andWhere((new Criteria())
				->where('eus.mailClient', '=', UserSettings::CLIENT_EMAIL)
				->orWhere((new Criteria())
					->where('u.id', 'NOT IN', self::adminIds())
					->andWhere('u.id', 'NOT IN', self::userIdsOfModule((int) $legacy->id))));
		}

		if ($online) {
			$query->andWhere('u.id', 'IN', (new Query())
				->selectSingleValue('t.userId')
				->from('core_auth_token', 't')
				// every use of a token moves its expiry date to the lifetime from then
				->where('t.expiresAt', '>=', (new DateTime('-' . self::ONLINE_MINUTES . ' minutes'))->add(new \DateInterval(Token::LIFETIME))));
		}

		return $query;
	}

	/**
	 * Administrators have access to every module
	 */
	private static function adminIds(): Query
	{
		return (new Query())->selectSingleValue('ga.userId')->from('core_user_group', 'ga')->where('ga.groupId', '=', Group::ID_ADMINS);
	}

	private static function userIdsOfModule(int $moduleId): Query
	{
		return (new Query())
			->selectSingleValue('gp.userId')
			->from('core_user_group', 'gp')
			->join('core_permission', 'p', 'p.groupId = gp.groupId')
			->where('p.moduleId', '=', $moduleId);
	}
}
