<?php

namespace go\modules\community\email\install;

/**
 * Copies the order of the accounts of each user from the old e-mail module, see EmailAccount::$sortOrder
 *
 * When an upgrade installs this module. The old module numbered the accounts from the bottom. An order that a user has
 * already isn't changed.
 */
final class CopyLegacyAccountOrder
{
	public static function run(): void
	{
		if (!go()->getDatabase()->hasTable('em_accounts_sort')) {
			return;
		}

		go()->getDbConnection()->exec("INSERT IGNORE INTO `email_account_user` (`emailAccountId`, `userId`, `sortOrder`)
			SELECT s.`account_id`, s.`user_id`, ROW_NUMBER() OVER (PARTITION BY s.`user_id` ORDER BY s.`order` DESC, s.`account_id`)
			FROM `em_accounts_sort` s
			INNER JOIN `em_accounts` a ON a.`id` = s.`account_id`
			INNER JOIN `core_user` u ON u.`id` = s.`user_id`");
	}
}
