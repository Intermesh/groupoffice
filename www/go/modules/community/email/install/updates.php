<?php

// The index of the mailboxes and messages, the same as in install.sql
$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_mailbox` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `emailAccountId` int(11) NOT NULL,
  `parentId` int(10) unsigned DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `imapName` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `delimiter` varchar(1) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `serverId` varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `role` varchar(20) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `sortOrder` int(10) unsigned NOT NULL DEFAULT 0,
  `isSubscribed` tinyint(1) NOT NULL DEFAULT 0,
  `noSelect` tinyint(1) NOT NULL DEFAULT 0,
  `imapRights` varchar(30) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `totalEmails` int(10) unsigned NOT NULL DEFAULT 0,
  `unreadEmails` int(10) unsigned NOT NULL DEFAULT 0,
  `uidValidity` int(10) unsigned DEFAULT NULL,
  `uidNext` int(10) unsigned DEFAULT NULL,
  `highestModSeq` bigint(20) unsigned DEFAULT NULL,
  `syncedAt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emailAccountId_imapName` (`emailAccountId`, `imapName`),
  KEY `parentId` (`parentId`),
  CONSTRAINT `email_mailbox_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_mailbox_parent` FOREIGN KEY (`parentId`) REFERENCES `email_mailbox` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_thread` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `emailAccountId` int(11) NOT NULL,
  `serverId` varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emailAccountId_serverId` (`emailAccountId`, `serverId`),
  CONSTRAINT `email_thread_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_email` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `emailAccountId` int(11) NOT NULL,
  `threadId` int(10) unsigned DEFAULT NULL,
  `serverId` varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `receivedAt` datetime NOT NULL,
  `sentAt` datetime DEFAULT NULL,
  `subject` varchar(255) NOT NULL DEFAULT '',
  `size` int(10) unsigned NOT NULL DEFAULT 0,
  `hasAttachment` tinyint(1) NOT NULL DEFAULT 0,
  `preview` varchar(256) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emailAccountId_serverId` (`emailAccountId`, `serverId`),
  KEY `threadId` (`threadId`),
  KEY `emailAccountId_receivedAt` (`emailAccountId`, `receivedAt`),
  CONSTRAINT `email_email_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_email_thread` FOREIGN KEY (`threadId`) REFERENCES `email_thread` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_map` (
  `mailboxId` int(10) unsigned NOT NULL,
  `uid` int(10) unsigned NOT NULL,
  `emailId` int(10) unsigned NOT NULL,
  `modSeq` bigint(20) unsigned DEFAULT NULL,
  `receivedAt` datetime NOT NULL,
  PRIMARY KEY (`mailboxId`, `uid`),
  KEY `emailId` (`emailId`),
  KEY `mailboxId_receivedAt` (`mailboxId`, `receivedAt`),
  CONSTRAINT `email_map_mailbox` FOREIGN KEY (`mailboxId`) REFERENCES `email_mailbox` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_map_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_keyword` (
  `emailId` int(10) unsigned NOT NULL,
  `keyword` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`emailId`, `keyword`),
  KEY `keyword` (`keyword`),
  CONSTRAINT `email_keyword_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_address` (
  `emailId` int(10) unsigned NOT NULL,
  `type` tinyint(3) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `email` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`emailId`, `type`, `position`),
  KEY `email` (`email`),
  CONSTRAINT `email_address_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_message_id` (
  `emailId` int(10) unsigned NOT NULL,
  `type` tinyint(3) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL,
  `messageId` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`emailId`, `type`, `position`),
  KEY `messageId` (`messageId`),
  CONSTRAINT `email_message_id_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_mailbox_user` (
  `mailboxId` int(10) unsigned NOT NULL,
  `userId` int(11) NOT NULL,
  `isFavorite` tinyint(1) NOT NULL DEFAULT 0,
  `favoriteName` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`mailboxId`, `userId`),
  KEY `userId` (`userId`),
  CONSTRAINT `email_mailbox_user_mailbox` FOREIGN KEY (`mailboxId`) REFERENCES `email_mailbox` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_mailbox_user_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612171700'][] = "CREATE TABLE IF NOT EXISTS `email_account_sync` (
  `emailAccountId` int(11) NOT NULL,
  `status` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ok',
  `lastError` text DEFAULT NULL,
  `failCount` int(10) unsigned NOT NULL DEFAULT 0,
  `nextAttemptAt` datetime DEFAULT NULL,
  `lastSyncAt` datetime DEFAULT NULL,
  `failingSince` datetime DEFAULT NULL,
  PRIMARY KEY (`emailAccountId`),
  KEY `nextAttemptAt` (`nextAttemptAt`),
  CONSTRAINT `email_account_sync_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// The UIDs below fillUid still have to be indexed: the first sync of a large mailbox continues in the next run
$updates['202612171800'][] = "ALTER TABLE `email_mailbox` ADD `fillUid` int(10) unsigned DEFAULT NULL AFTER `highestModSeq`";
// The owner was told once that the sync of the account fails
$updates['202612171800'][] = "ALTER TABLE `email_account_sync` ADD `alertSent` tinyint(1) NOT NULL DEFAULT 0 AFTER `failingSince`";

// The cron job that syncs the index
$updates['202612171900'][] = function () {
	\go\modules\community\email\Module::createSyncCronJob(\go\modules\community\email\Module::get()->getModel(['id'])->id);
};

// The login settings at the last failure: when they change, an account that needs attention is tried again
$updates['202612172000'][] = "ALTER TABLE `email_account_sync` ADD `fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `alertSent`";

// Messages sent with EmailSubmission/set
$updates['202612172100'][] = "CREATE TABLE IF NOT EXISTS `email_submission` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `emailAccountId` int(11) NOT NULL,
  `identityId` int(11) DEFAULT NULL,
  `emailId` int(10) unsigned DEFAULT NULL,
  `threadId` int(10) unsigned DEFAULT NULL,
  `envelope` text DEFAULT NULL,
  `sendAt` datetime NOT NULL,
  `undoStatus` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'final',
  `createdBy` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `emailAccountId_sendAt` (`emailAccountId`, `sendAt`),
  KEY `emailId` (`emailId`),
  KEY `threadId` (`threadId`),
  KEY `identityId` (`identityId`),
  CONSTRAINT `email_submission_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_submission_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE SET NULL,
  CONSTRAINT `email_submission_thread` FOREIGN KEY (`threadId`) REFERENCES `email_thread` (`id`) ON DELETE SET NULL,
  CONSTRAINT `email_submission_user` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// The program that writes e-mail started from other modules, with the choice for the desktop program of the old module
$updates['202612181400'][] = "CREATE TABLE IF NOT EXISTS `email_user_settings` (
  `userId` int(11) NOT NULL,
  `mailClient` enum('legacy','email','desktop') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'legacy',
  PRIMARY KEY (`userId`),
  CONSTRAINT `email_user_settings_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612181400'][] = function () {
	\go\modules\community\email\model\UserSettings::copyLegacyChoice();
};

// The e-mail templates of the old module become e-mail templates of this module, with the default templates
$updates['202612181800'][] = "ALTER TABLE `email_user_settings` ADD COLUMN `defaultTemplateId` int(11) DEFAULT NULL,
  ADD KEY `defaultTemplateId` (`defaultTemplateId`),
  ADD CONSTRAINT `email_user_settings_template` FOREIGN KEY (`defaultTemplateId`) REFERENCES `core_email_template` (`id`) ON DELETE SET NULL";
$updates['202612181800'][] = "CREATE TABLE IF NOT EXISTS `email_legacy_template` (
  `legacyTemplateId` int(11) NOT NULL,
  `templateId` int(11) DEFAULT NULL,
  PRIMARY KEY (`legacyTemplateId`),
  KEY `templateId` (`templateId`),
  CONSTRAINT `email_legacy_template_template` FOREIGN KEY (`templateId`) REFERENCES `core_email_template` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612181800'][] = "CREATE TABLE IF NOT EXISTS `email_account_template` (
  `accountId` int(11) NOT NULL,
  `templateId` int(11) DEFAULT NULL,
  PRIMARY KEY (`accountId`),
  KEY `templateId` (`templateId`),
  CONSTRAINT `email_account_template_account` FOREIGN KEY (`accountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_account_template_template` FOREIGN KEY (`templateId`) REFERENCES `core_email_template` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612181800'][] = function () {
	\go\modules\community\email\install\MigrateLegacyTemplates::run();
};

// Favourite mailboxes per user, which replace the emailfavorites module: user properties need a modSeq, and the name of
// a favourite can be as long as in the old module
$updates['202612191200'][] = "ALTER TABLE `email_mailbox_user` ADD COLUMN `modSeq` int(11) NOT NULL DEFAULT 0,
  MODIFY `favoriteName` varchar(255) DEFAULT NULL";
$updates['202612191200'][] = function () {
	\go\modules\community\email\install\CopyLegacyFavorites::run();
	// clients keep mailboxes without the new properties
	\go\modules\community\email\model\Mailbox::entityType()->resetSyncState();
};

// The mailboxes of the start page portlet per user, which replaces the portlet of the old e-mail module
$updates['202612211200'][] = "ALTER TABLE `email_mailbox_user` ADD COLUMN `showOnStartPage` tinyint(1) NOT NULL DEFAULT 0 AFTER `favoriteName`";
$updates['202612211200'][] = function () {
	\go\modules\community\email\install\CopyLegacyPortletFolders::run();
	// clients keep mailboxes without the new property
	\go\modules\community\email\model\Mailbox::entityType()->resetSyncState();
};

// The Sieve scripts of the accounts as the ManageSieve server has them, for SieveScript (RFC 9661). The names are
// case sensitive, like on the server.
$updates['202612211400'][] = "CREATE TABLE IF NOT EXISTS `email_sieve_script` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `emailAccountId` int(11) NOT NULL,
  `name` varchar(512) NOT NULL,
  `blobId` binary(40) NOT NULL,
  `isActive` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emailAccountId_name` (`emailAccountId`, `name`),
  KEY `blobId` (`blobId`),
  CONSTRAINT `email_sieve_script_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_sieve_script_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin";

// The automatic reply of the accounts as the active Sieve script has it, for VacationResponse (RFC 8621). The ID is
// the ID of the account.
$updates['202612211600'][] = "CREATE TABLE IF NOT EXISTS `email_vacation_response` (
  `id` int(11) NOT NULL,
  `isEnabled` tinyint(1) NOT NULL DEFAULT 0,
  `fromDate` datetime DEFAULT NULL,
  `toDate` datetime DEFAULT NULL,
  `subject` text DEFAULT NULL,
  `textBody` mediumtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `email_vacation_response_account` FOREIGN KEY (`id`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612211800'][] = "ALTER TABLE `email_user_settings` ADD COLUMN `collapseThreads` tinyint(1) NOT NULL DEFAULT 1";

$updates['202612211900'][] = "ALTER TABLE `email_user_settings` ADD COLUMN `listView` enum('compact','table') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'compact'";

$updates['202612212100'][] = "ALTER TABLE `email_account_sync` ADD COLUMN `rightsCheckedAt` datetime DEFAULT NULL";

// whether the IMAP server searches the bodies with a full-text index, see AccountSync::hasFullTextSearch()
$updates['202612221500'][] = "ALTER TABLE `email_account_sync` ADD COLUMN `fullTextSearch` tinyint(1) DEFAULT NULL";

// The order of the accounts per user, see EmailAccount::$sortOrder. It starts as the order of the old module, which
// numbered the accounts from the bottom.
$updates['202612221800'][] = "CREATE TABLE IF NOT EXISTS `email_account_user` (
  `emailAccountId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `sortOrder` int(11) DEFAULT NULL,
  `modSeq` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`emailAccountId`, `userId`),
  KEY `userId` (`userId`),
  CONSTRAINT `email_account_user_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_account_user_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612221800'][] = "INSERT IGNORE INTO `email_account_user` (`emailAccountId`, `userId`, `sortOrder`)
  SELECT s.`account_id`, s.`user_id`, ROW_NUMBER() OVER (PARTITION BY s.`user_id` ORDER BY s.`order` DESC, s.`account_id`)
  FROM `em_accounts_sort` s
  INNER JOIN `em_accounts` a ON a.`id` = s.`account_id`
  INNER JOIN `core_user` u ON u.`id` = s.`user_id`";
$updates['202612221800'][] = function () {
	// clients keep accounts without the new property
	\go\modules\community\email\model\EmailAccount::entityType()->resetSyncState();
};

// the mailbox that a user opened while the account syncs, see AccountSync::requestSync()
$updates['202612221900'][] = "ALTER TABLE `email_account_sync` ADD COLUMN `wantedMailboxId` int(10) unsigned DEFAULT NULL";

// a notification of new mail, as the old module's notify_new_email, see UserSettings::$notifyNewMail
$updates['202612222000'][] = "ALTER TABLE `email_user_settings` ADD COLUMN `notifyNewMail` tinyint(1) NOT NULL DEFAULT 0";
$updates['202612222000'][] = function () {
	\go\modules\community\email\model\UserSettings::copyLegacyNotify();
};

// offer to add unknown recipients to an address book, see UserSettings::$askUnknownRecipients
$updates['202612222130'][] = "ALTER TABLE `email_user_settings` ADD COLUMN `askUnknownRecipients` tinyint(1) NOT NULL DEFAULT 1";
$updates['202612222130'][] = function () {
	\go\modules\community\email\model\UserSettings::copyLegacySkipUnknown();
};

// the autocomplete of recipients finds names that start with the text, see controller\Email::addresses()
$updates['202612231000'][] = "ALTER TABLE `email_address` ADD INDEX `name` (`name`)";
