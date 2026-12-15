<?php
$updates = [];
$updates['202105181215'][] = "update core_acl_group set level = 50 where aclId in (select aclId from core_module where name='onlyoffice' and package='business');";
$updates['202110141434'][] = "update core_setting set value='markup' where value='original' and name='customizationReviewDisplay'";

$updates['202204051355'][] = 'update core_permission set rights = 2 where rights =1 and moduleId = (select id from core_module where name="onlyoffice" and package="business")';

// The module was renamed from business/onlyoffice to community/documentserver. Core renames the module (see
// Installer::renameModules()).
$updates['202612041200'][] = "UPDATE fs_filehandlers SET cls = 'go\\\\modules\\\\community\\\\documentserver\\\\filehandler\\\\DocumentServer' WHERE cls = 'go\\\\modules\\\\business\\\\onlyoffice\\\\filehandler\\\\Onlyoffice';";
$updates['202612041200'][] = "UPDATE fs_files SET lock_id = 'documentserver' WHERE lock_id = 'onlyoffice';";

// The settings form stored the zoom as a switch (0 or 1), which the editor takes as a percentage.
$updates['202612041300'][] = "UPDATE core_setting SET value = '100' WHERE name = 'customizationZoom' AND value IN ('0', '1') AND moduleId IN (SELECT id FROM core_module WHERE name IN ('documentserver', 'onlyoffice') AND package IN ('business', 'community'));";

// Editing sessions, so everyone who opens a file gets the same document key, and the authors of saved versions
$updates['202612041400'][] = "CREATE TABLE `documentserver_session` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`fileId` INT(11) NOT NULL,
	`docKey` VARCHAR(128) NOT NULL,
	`fileMtime` INT NOT NULL,
	`createdAt` DATETIME NOT NULL,
	`savedAt` DATETIME NULL DEFAULT NULL,
	`closedAt` DATETIME NULL DEFAULT NULL,
	`isOpen` TINYINT(1) NULL DEFAULT 1,
	PRIMARY KEY (`id`),
	UNIQUE KEY `docKey` (`docKey`),
	UNIQUE KEY `fileOpen` (`fileId`, `isOpen`),
	KEY `closedAt` (`closedAt`),
	CONSTRAINT `documentserver_session_file` FOREIGN KEY (`fileId`) REFERENCES `fs_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612041400'][] = "CREATE TABLE `documentserver_session_user` (
	`sessionId` INT UNSIGNED NOT NULL,
	`authorId` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`connectedAt` DATETIME NOT NULL,
	`disconnectedAt` DATETIME NULL DEFAULT NULL,
	PRIMARY KEY (`sessionId`, `authorId`),
	CONSTRAINT `documentserver_session_user_session` FOREIGN KEY (`sessionId`) REFERENCES `documentserver_session` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612041400'][] = "CREATE TABLE `documentserver_version_author` (
	`fileId` INT(11) NOT NULL,
	`mtime` INT NOT NULL,
	`authorId` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`authorName` VARCHAR(190) NOT NULL DEFAULT '',
	PRIMARY KEY (`fileId`, `mtime`, `authorId`),
	CONSTRAINT `documentserver_version_author_file` FOREIGN KEY (`fileId`) REFERENCES `fs_files` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// Guests who are invited to edit a file without a GroupOffice account, and the audit log of guest access
$updates['202612041500'][] = "CREATE TABLE `documentserver_invite` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`fileId` INT(11) NOT NULL,
	`email` VARCHAR(190) NOT NULL,
	`permission` VARCHAR(16) NOT NULL,
	`expiresAt` DATETIME NULL DEFAULT NULL,
	`passwordHash` VARCHAR(255) NULL DEFAULT NULL,
	`tokenHash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`createdBy` INT(11) NOT NULL,
	`createdAt` DATETIME NOT NULL,
	`modifiedAt` DATETIME NOT NULL,
	`revokedAt` DATETIME NULL DEFAULT NULL,
	`lastAccessAt` DATETIME NULL DEFAULT NULL,
	`guestName` VARCHAR(100) NULL DEFAULT NULL,
	PRIMARY KEY (`id`),
	KEY `fileId` (`fileId`),
	KEY `createdBy` (`createdBy`),
	CONSTRAINT `documentserver_invite_file` FOREIGN KEY (`fileId`) REFERENCES `fs_files` (`id`) ON DELETE CASCADE,
	CONSTRAINT `documentserver_invite_user` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612041500'][] = "CREATE TABLE `documentserver_audit` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`createdAt` DATETIME NOT NULL,
	`action` VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`fileId` INT(11) NULL DEFAULT NULL,
	`inviteId` INT UNSIGNED NULL DEFAULT NULL,
	`userId` INT(11) NULL DEFAULT NULL,
	`authorId` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
	`ip` VARCHAR(45) NULL DEFAULT NULL,
	`details` TEXT NULL DEFAULT NULL,
	PRIMARY KEY (`id`),
	KEY `fileId` (`fileId`),
	KEY `inviteId` (`inviteId`),
	KEY `createdAt` (`createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// Jobs of AI assistants that work in documents, see model\AgentJob
$updates['202612041600'][] = "CREATE TABLE `documentserver_agent_job` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`fileId` INT(11) NOT NULL,
	`userId` INT(11) NOT NULL,
	`keyId` INT UNSIGNED NULL DEFAULT NULL,
	`sessionId` INT UNSIGNED NULL DEFAULT NULL,
	`authorId` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`label` VARCHAR(190) NOT NULL,
	`path` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`operations` MEDIUMTEXT NOT NULL,
	`status` VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
	`result` MEDIUMTEXT NULL DEFAULT NULL,
	`changesDocument` TINYINT(1) NOT NULL DEFAULT 0,
	`tabId` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
	`createdAt` DATETIME NOT NULL,
	`modifiedAt` DATETIME NOT NULL,
	`finishedAt` DATETIME NULL DEFAULT NULL,
	PRIMARY KEY (`id`),
	KEY `fileStatus` (`fileId`, `status`),
	KEY `userId` (`userId`),
	KEY `sessionId` (`sessionId`),
	CONSTRAINT `documentserver_agent_job_file` FOREIGN KEY (`fileId`) REFERENCES `fs_files` (`id`) ON DELETE CASCADE,
	CONSTRAINT `documentserver_agent_job_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// Development versions had the module in business
$updates['202612041700'][] = "UPDATE fs_filehandlers SET cls = 'go\\\\modules\\\\community\\\\documentserver\\\\filehandler\\\\DocumentServer' WHERE cls = 'go\\\\modules\\\\business\\\\documentserver\\\\filehandler\\\\DocumentServer';";
