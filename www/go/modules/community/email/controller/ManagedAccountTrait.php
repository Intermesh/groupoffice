<?php

namespace go\modules\community\email\controller;

use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\SetError;
use go\core\model\Acl;
use go\modules\community\email\model\EmailAccount;

/**
 * Find the e-mail accounts whose settings, like the filters and the automatic reply, the user may change: those with
 * manage permission
 */
trait ManagedAccountTrait
{
	/**
	 * An account the user may manage
	 *
	 * @throws InvalidArguments When it isn't found or may not be managed
	 */
	private static function account(mixed $accountId): EmailAccount
	{
		$account = self::findAccount($accountId, $error);
		if (!$account) {
			throw new InvalidArguments((string) $error?->description);
		}
		return $account;
	}

	/**
	 * Find an account the user may manage
	 *
	 * @param SetError|null $error Set when it isn't found or may not be managed. An account the user may not read is
	 *   reported as not found, so the error doesn't tell whether it exists.
	 */
	private static function findAccount(mixed $accountId, ?SetError &$error): ?EmailAccount
	{
		$error = null;
		$account = is_scalar($accountId) && ctype_digit((string) $accountId) ? EmailAccount::findById($accountId) : null;
		if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
			$error = new SetError('invalidProperties', "emailAccountId must be the ID of an e-mail account", ['emailAccountId']);
			return null;
		}
		if (!$account->hasPermissionLevel(Acl::LEVEL_MANAGE)) {
			$error = new SetError('forbidden', go()->t("Permission denied"));
			return null;
		}
		return $account;
	}
}
