<?php

namespace go\modules\community\email\install;

use go\core\model\Module;

/**
 * Copies the favourite folders of the emailfavorites module (em_folders_favorites) to the favourite mailboxes of this
 * module (Mailbox::$isFavorite and $favoriteName of each user)
 *
 * The old favourites stay, for the old module. A mailbox is in the index only after its account is synced, so this runs
 * once for the mailboxes that are there, in the update, and for each mailbox that the sync adds
 * ({@see \go\modules\community\email\sync\AccountSync}). A mailbox that has a favourite record of the user already,
 * also one that isn't a favourite anymore, keeps it.
 */
final class CopyLegacyFavorites
{
	/**
	 * Whether the emailfavorites module is installed, which has the table
	 */
	public static function isAvailable(): bool
	{
		return Module::isInstalled('community', 'emailfavorites');
	}

	/**
	 * Copy the favourites of all users, of all mailboxes or of one
	 *
	 * @param int|null $mailboxId Only this mailbox, eg. one that the sync added
	 * @return int The number of favourites that were copied
	 */
	public static function run(?int $mailboxId = null): int
	{
		if (!self::isAvailable()) {
			return 0;
		}
		// names are compared as they're written: both modules keep the decoded name of the IMAP server
		$sql = "INSERT IGNORE INTO email_mailbox_user (mailboxId, userId, isFavorite, favoriteName)
			SELECT m.id, f.userId, 1, f.name
			FROM em_folders_favorites f
			JOIN email_mailbox m ON m.emailAccountId = f.account_id
				AND m.imapName COLLATE utf8mb4_bin = CONVERT(f.mailbox USING utf8mb4) COLLATE utf8mb4_bin";
		$params = [];
		if ($mailboxId !== null) {
			$sql .= " WHERE m.id = ?";
			$params[] = $mailboxId;
		}
		$statement = go()->getDbConnection()->getPDO()->prepare($sql);
		$statement->execute($params);
		return $statement->rowCount();
	}
}
