-- The tables that this module shares with the old e-mail module (legacy "email"). They're the same as the ones the
-- old module created, after all its updates. On an existing installation they already exist, so only use
-- "CREATE TABLE IF NOT EXISTS" with the keys inline here: this file runs against the existing tables when the module is
-- installed by an upgrade. Change them in install/updates.php.

CREATE TABLE IF NOT EXISTS `em_accounts` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `acl_id` int(11) NOT NULL DEFAULT 0,
  `host` varchar(100) DEFAULT NULL,
  `port` int(11) NOT NULL DEFAULT 0,
  `deprecated_use_ssl` tinyint(1) NOT NULL DEFAULT 0,
  `novalidate_cert` tinyint(1) NOT NULL DEFAULT 0,
  `username` varchar(190) DEFAULT NULL,
  `password` varchar(512) DEFAULT NULL,
  `imap_encryption` char(3) NOT NULL,
  `imap_allow_self_signed` tinyint(1) NOT NULL DEFAULT 1,
  `mbroot` varchar(30) NOT NULL DEFAULT '',
  `sent` varchar(100) DEFAULT 'Sent',
  `drafts` varchar(100) DEFAULT 'Drafts',
  `trash` varchar(100) NOT NULL DEFAULT 'Trash',
  `spam` varchar(100) NOT NULL DEFAULT 'Spam',
  `smtp_host` varchar(100) DEFAULT NULL,
  `smtp_port` int(11) NOT NULL,
  `smtp_encryption` char(10) NOT NULL,
  `smtp_allow_self_signed` tinyint(1) NOT NULL DEFAULT 0,
  `smtp_username` varchar(190) DEFAULT NULL,
  `smtp_password` varchar(512) NOT NULL DEFAULT '',
  `password_encrypted` tinyint(4) NOT NULL DEFAULT 0,
  `ignore_sent_folder` tinyint(1) NOT NULL DEFAULT 0,
  `save_sent` tinyint(1) NOT NULL DEFAULT 1,
  `sieve_port` int(11) NOT NULL,
  `sieve_usetls` tinyint(1) NOT NULL DEFAULT 1,
  `check_mailboxes` text DEFAULT NULL,
  `do_not_mark_as_read` tinyint(1) NOT NULL DEFAULT 0,
  `signature_below_reply` tinyint(1) NOT NULL DEFAULT 0,
  `full_reply_headers` tinyint(1) NOT NULL DEFAULT 0,
  `force_smtp_login` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `em_aliases` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `account_id` int(11) NOT NULL,
  `name` varchar(100) NOT NULL,
  `email` varchar(100) NOT NULL,
  `signature` text DEFAULT NULL,
  `default` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `account_id` (`account_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `em_links` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` int(11) NOT NULL DEFAULT 0,
  `from` varchar(255) DEFAULT NULL,
  `to` text DEFAULT NULL,
  `subject` varchar(255) DEFAULT NULL,
  `time` int(11) NOT NULL DEFAULT 0,
  `path` varchar(255) DEFAULT NULL,
  `has_attachments` tinyint(1) DEFAULT 0,
  `ctime` int(11) NOT NULL,
  `mtime` int(11) NOT NULL DEFAULT 0,
  `muser_id` int(11) NOT NULL DEFAULT 0,
  `acl_id` int(11) NOT NULL,
  `uid` varchar(350) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `account_id` (`user_id`),
  KEY `uid` (`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `em_labels` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(100) NOT NULL,
  `flag` varchar(100) NOT NULL,
  `color` varchar(6) NOT NULL,
  `account_id` int(11) NOT NULL,
  `default` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The index of the mailboxes and messages on the IMAP servers, see the classes in the namespace sync.
-- Bodies, attachments and full headers stay on the IMAP server.

CREATE TABLE IF NOT EXISTS `email_mailbox` (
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
  `fillUid` int(10) unsigned DEFAULT NULL,
  `syncedAt` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emailAccountId_imapName` (`emailAccountId`, `imapName`),
  KEY `parentId` (`parentId`),
  CONSTRAINT `email_mailbox_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_mailbox_parent` FOREIGN KEY (`parentId`) REFERENCES `email_mailbox` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_thread` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `emailAccountId` int(11) NOT NULL,
  `serverId` varchar(100) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `emailAccountId_serverId` (`emailAccountId`, `serverId`),
  CONSTRAINT `email_thread_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_email` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_map` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_keyword` (
  `emailId` int(10) unsigned NOT NULL,
  `keyword` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`emailId`, `keyword`),
  KEY `keyword` (`keyword`),
  CONSTRAINT `email_keyword_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_address` (
  `emailId` int(10) unsigned NOT NULL,
  `type` tinyint(3) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL,
  `name` varchar(255) DEFAULT NULL,
  `email` varchar(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`emailId`, `type`, `position`),
  KEY `email` (`email`),
  KEY `name` (`name`),
  CONSTRAINT `email_address_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_message_id` (
  `emailId` int(10) unsigned NOT NULL,
  `type` tinyint(3) unsigned NOT NULL,
  `position` smallint(5) unsigned NOT NULL,
  `messageId` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`emailId`, `type`, `position`),
  KEY `messageId` (`messageId`),
  CONSTRAINT `email_message_id_email` FOREIGN KEY (`emailId`) REFERENCES `email_email` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_mailbox_user` (
  `mailboxId` int(10) unsigned NOT NULL,
  `userId` int(11) NOT NULL,
  `isFavorite` tinyint(1) NOT NULL DEFAULT 0,
  `favoriteName` varchar(255) DEFAULT NULL,
  `showOnStartPage` tinyint(1) NOT NULL DEFAULT 0,
  `modSeq` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`mailboxId`, `userId`),
  KEY `userId` (`userId`),
  CONSTRAINT `email_mailbox_user_mailbox` FOREIGN KEY (`mailboxId`) REFERENCES `email_mailbox` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_mailbox_user_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_account_user` (
  `emailAccountId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `sortOrder` int(11) DEFAULT NULL,
  `modSeq` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`emailAccountId`, `userId`),
  KEY `userId` (`userId`),
  CONSTRAINT `email_account_user_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_account_user_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_account_sync` (
  `emailAccountId` int(11) NOT NULL,
  `status` varchar(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'ok',
  `lastError` text DEFAULT NULL,
  `failCount` int(10) unsigned NOT NULL DEFAULT 0,
  `nextAttemptAt` datetime DEFAULT NULL,
  `lastSyncAt` datetime DEFAULT NULL,
  `failingSince` datetime DEFAULT NULL,
  `alertSent` tinyint(1) NOT NULL DEFAULT 0,
  `fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `rightsCheckedAt` datetime DEFAULT NULL,
  `fullTextSearch` tinyint(1) DEFAULT NULL,
  `wantedMailboxId` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`emailAccountId`),
  KEY `nextAttemptAt` (`nextAttemptAt`),
  CONSTRAINT `email_account_sync_account` FOREIGN KEY (`emailAccountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Messages sent with EmailSubmission/set. The identity is in em_aliases of the old module, without a foreign key.
CREATE TABLE IF NOT EXISTS `email_submission` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The e-mail settings of a user, see model\UserSettings
CREATE TABLE IF NOT EXISTS `email_user_settings` (
  `userId` int(11) NOT NULL,
  `mailClient` enum('legacy','email','desktop') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'legacy',
  `defaultTemplateId` int(11) DEFAULT NULL,
  `collapseThreads` tinyint(1) NOT NULL DEFAULT 1,
  `listView` enum('compact','table') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'compact',
  `notifyNewMail` tinyint(1) NOT NULL DEFAULT 0,
  `askUnknownRecipients` tinyint(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`userId`),
  KEY `defaultTemplateId` (`defaultTemplateId`),
  CONSTRAINT `email_user_settings_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_user_settings_template` FOREIGN KEY (`defaultTemplateId`) REFERENCES `core_email_template` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The e-mail templates of the old module that were copied to e-mail templates of this module, see
-- install\MigrateLegacyTemplates. A template that couldn't be read has no copy.
CREATE TABLE IF NOT EXISTS `email_legacy_template` (
  `legacyTemplateId` int(11) NOT NULL,
  `templateId` int(11) DEFAULT NULL,
  PRIMARY KEY (`legacyTemplateId`),
  KEY `templateId` (`templateId`),
  CONSTRAINT `email_legacy_template_template` FOREIGN KEY (`templateId`) REFERENCES `core_email_template` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The template of new e-mail of an account. A record without a template is the choice for none; without a record the
-- default template of the user applies.
CREATE TABLE IF NOT EXISTS `email_account_template` (
  `accountId` int(11) NOT NULL,
  `templateId` int(11) DEFAULT NULL,
  PRIMARY KEY (`accountId`),
  KEY `templateId` (`templateId`),
  CONSTRAINT `email_account_template_account` FOREIGN KEY (`accountId`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `email_account_template_template` FOREIGN KEY (`templateId`) REFERENCES `core_email_template` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `email_sieve_script` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS `email_vacation_response` (
  `id` int(11) NOT NULL,
  `isEnabled` tinyint(1) NOT NULL DEFAULT 0,
  `fromDate` datetime DEFAULT NULL,
  `toDate` datetime DEFAULT NULL,
  `subject` text DEFAULT NULL,
  `textBody` mediumtext DEFAULT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `email_vacation_response_account` FOREIGN KEY (`id`) REFERENCES `em_accounts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
