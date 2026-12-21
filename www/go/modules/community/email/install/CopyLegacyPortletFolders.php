<?php

namespace go\modules\community\email\install;

use go\core\db\Utils;

/**
 * Copies the folders of the start page portlet of the old e-mail module (em_portlet_folders) to the mailboxes of the
 * start page of this module (Mailbox::$showOnStartPage of each user)
 *
 * The old folders stay, for the old module. A mailbox is in the index only after its account is synced, so this runs
 * once for the mailboxes that are there, in the update that adds the property, and for each mailbox that the sync adds
 * ({@see \go\modules\community\email\sync\AccountSync}). In both cases the user didn't choose for the mailbox yet, so a
 * record of the user, like a favourite, gets the property too.
 */
final class CopyLegacyPortletFolders
{
	/**
	 * Whether the old e-mail module left the table
	 */
	public static function isAvailable(): bool
	{
		return Utils::tableExists('em_portlet_folders');
	}

	/**
	 * Copy the folders of all users, of all mailboxes or of one
	 *
	 * @param int|null $mailboxId Only this mailbox, eg. one that the sync added
	 * @return int The number of records that were added or changed
	 */
	public static function run(?int $mailboxId = null): int
	{
		if (!self::isAvailable()) {
			return 0;
		}
		// names are compared as they're written: both modules keep the decoded name of the IMAP server. The old table
		// can have folders of users that were deleted.
		$sql = "INSERT INTO email_mailbox_user (mailboxId, userId, showOnStartPage)
			SELECT m.id, p.user_id, 1
			FROM em_portlet_folders p
			JOIN core_user u ON u.id = p.user_id
			JOIN email_mailbox m ON m.emailAccountId = p.account_id
				AND m.imapName COLLATE utf8mb4_bin = p.folder_name COLLATE utf8mb4_bin";
		$params = [];
		if ($mailboxId !== null) {
			$sql .= " WHERE m.id = ?";
			$params[] = $mailboxId;
		}
		$sql .= " ON DUPLICATE KEY UPDATE showOnStartPage = 1";
		$statement = go()->getDbConnection()->getPDO()->prepare($sql);
		$statement->execute($params);
		return $statement->rowCount();
	}
}
