<?php

// The tables of JMAP FileNode, for installations where the module was installed before they existed
$updates['202612181000'][] = "CREATE TABLE `files_node` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `parentId` int(11) DEFAULT NULL,
  `type` enum('Directory','File') NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `blobId` binary(40) DEFAULT NULL,
  `size` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `mediaType` varchar(129) DEFAULT NULL,
  `aclId` int(11) NOT NULL,
  `hasOwnAcl` tinyint(1) NOT NULL DEFAULT 0,
  `role` varchar(30) DEFAULT NULL,
  `quotaUserId` int(11) DEFAULT NULL,
  `entityTypeId` int(11) DEFAULT NULL,
  `entityId` int(11) DEFAULT NULL,
  `comment` text DEFAULT NULL,
  `expiresAt` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  `accessed` datetime NOT NULL,
  `changed` datetime NOT NULL,
  `createdBy` int(11) DEFAULT NULL,
  `modifiedBy` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `files_node_parent_name` (`parentId`, `name`),
  KEY `files_node_acl` (`aclId`),
  KEY `files_node_role` (`role`, `quotaUserId`),
  KEY `files_node_entity` (`entityTypeId`, `entityId`),
  KEY `files_node_blob` (`blobId`),
  CONSTRAINT `files_node_parent` FOREIGN KEY (`parentId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`),
  CONSTRAINT `files_node_acl` FOREIGN KEY (`aclId`) REFERENCES `core_acl` (`id`),
  CONSTRAINT `files_node_quota_user` FOREIGN KEY (`quotaUserId`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_node_entity_type` FOREIGN KEY (`entityTypeId`) REFERENCES `core_entity` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_created_by` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_node_modified_by` FOREIGN KEY (`modifiedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

$updates['202612181000'][] = "CREATE TABLE `files_node_tree` (
  `ancestorId` int(11) NOT NULL,
  `nodeId` int(11) NOT NULL,
  `depth` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`ancestorId`, `nodeId`),
  KEY `files_node_tree_node` (`nodeId`, `depth`),
  CONSTRAINT `files_node_tree_ancestor` FOREIGN KEY (`ancestorId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_tree_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB";

// Earlier versions of the content of files
$updates['202612181100'][] = "CREATE TABLE `files_version` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nodeId` int(11) NOT NULL,
  `version` int(11) NOT NULL,
  `blobId` binary(40) NOT NULL,
  `size` bigint(20) UNSIGNED NOT NULL DEFAULT 0,
  `mediaType` varchar(129) DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `createdBy` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `files_version_node` (`nodeId`, `version`),
  KEY `files_version_blob` (`blobId`),
  CONSTRAINT `files_version_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_version_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`),
  CONSTRAINT `files_version_created_by` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// Locks of files: a user's own lock, or the lock that editors share by its ID
$updates['202612181200'][] = "ALTER TABLE `files_node` ADD `lockId` varchar(192) DEFAULT NULL AFTER `modifiedBy`, ADD `lockedBy` int(11) DEFAULT NULL AFTER `lockId`, ADD `lockExpiresAt` datetime DEFAULT NULL AFTER `lockedBy`, ADD CONSTRAINT `files_node_locked_by` FOREIGN KEY (`lockedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL";

// Where nodes in the trash came from. originalParentId has no foreign key: the folder may be gone when it's restored.
$updates['202612181300'][] = "CREATE TABLE `files_trash` (
  `nodeId` int(11) NOT NULL,
  `originalParentId` int(11) DEFAULT NULL,
  `originalName` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `originalPath` text DEFAULT NULL,
  `deletedBy` int(11) DEFAULT NULL,
  `deletedAt` datetime NOT NULL,
  PRIMARY KEY (`nodeId`),
  CONSTRAINT `files_trash_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_trash_deleted_by` FOREIGN KEY (`deletedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// Links that give anyone who has them a file or folder, until they expire
$updates['202612181500'][] = "CREATE TABLE `files_share_link` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `nodeId` int(11) NOT NULL,
  `token` varchar(64) NOT NULL,
  `expiresAt` datetime NOT NULL,
  `deleteWhenExpired` tinyint(1) NOT NULL DEFAULT 0,
  `createdAt` datetime NOT NULL,
  `createdBy` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `files_share_link_token` (`token`),
  KEY `files_share_link_expires` (`expiresAt`),
  CONSTRAINT `files_share_link_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_share_link_created_by` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612181500'][] = function () {
	\go\modules\community\files\cron\DeleteExpiredShareLinks::install("0 * * * *");
};

// Users who get an e-mail when something changes in a folder, and the changes that wait to be sent
$updates['202612181600'][] = "CREATE TABLE `files_node_user` (
  `nodeId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `modSeq` int(11) NOT NULL DEFAULT 0,
  `notify` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`nodeId`,`userId`),
  KEY `files_node_user_user` (`userId`),
  CONSTRAINT `files_node_user_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_user_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612181600'][] = "CREATE TABLE `files_notification` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `userId` int(11) NOT NULL,
  `type` varchar(20) NOT NULL,
  `folderId` int(11) DEFAULT NULL,
  `path` text NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `oldName` varchar(255) COLLATE utf8mb4_bin DEFAULT NULL,
  `toFolderId` int(11) DEFAULT NULL,
  `toPath` text DEFAULT NULL,
  `changedBy` int(11) DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `files_notification_user` (`userId`),
  CONSTRAINT `files_notification_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_notification_folder` FOREIGN KEY (`folderId`) REFERENCES `files_node` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_notification_to_folder` FOREIGN KEY (`toFolderId`) REFERENCES `files_node` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_notification_changed_by` FOREIGN KEY (`changedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612181600'][] = function () {
	\go\modules\community\files\cron\SendNotifications::install("*/15 * * * *");
};

// The number of the content goes up also when versions aren't kept. It continues after the versions that are kept.
$updates['202612181700'][] = "ALTER TABLE `files_node` ADD `version` int(11) NOT NULL DEFAULT 1 AFTER `lockExpiresAt`";
$updates['202612181700'][] = "UPDATE `files_node` n JOIN (SELECT `nodeId`, MAX(`version`) AS `last` FROM `files_version` GROUP BY `nodeId`) v ON v.`nodeId` = n.`id` SET n.`version` = v.`last` + 1";

// State of the migration from the old files module, see go\modules\community\files\migration\Migrator
$updates['202612191000'][] = "CREATE TABLE `files_migration` (
  `name` varchar(64) NOT NULL,
  `value` text DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// Favourite folders per user, like the favourite mailboxes of the email module
$updates['202612211600'][] = "ALTER TABLE `files_node_user` ADD `isFavorite` tinyint(1) NOT NULL DEFAULT 0 AFTER `notify`, ADD `favoriteName` varchar(255) DEFAULT NULL AFTER `isFavorite`";

// The list of expired files
$updates['202612222200'][] = "ALTER TABLE `files_node` ADD KEY `files_node_expires` (`expiresAt`)";

// Templates for new documents, with those of the old files module and the old documenttemplates module
$updates['202612231200'][] = "CREATE TABLE `files_template` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(190) NOT NULL,
  `groupName` varchar(100) DEFAULT NULL,
  `fileName` varchar(190) DEFAULT NULL,
  `blobId` binary(40) NOT NULL,
  `extension` varchar(20) NOT NULL,
  `hasTags` tinyint(1) NOT NULL DEFAULT 0,
  `aclId` int(11) NOT NULL,
  `createdBy` int(11) DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `modifiedBy` int(11) DEFAULT NULL,
  `modifiedAt` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `files_template_acl` (`aclId`),
  KEY `files_template_blob` (`blobId`),
  CONSTRAINT `files_template_acl` FOREIGN KEY (`aclId`) REFERENCES `core_acl` (`id`),
  CONSTRAINT `files_template_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`),
  CONSTRAINT `files_template_created_by` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_template_modified_by` FOREIGN KEY (`modifiedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
$updates['202612231200'][] = function () {
	\go\modules\community\files\migration\TemplateMigrator::run();
};

// The file of a template that programs edit, in the folder of the template
$updates['202612232200'][] = "ALTER TABLE `files_template` ADD `filesFolderId` int(11) DEFAULT NULL AFTER `hasTags`, ADD `fileId` int(11) DEFAULT NULL AFTER `filesFolderId`, ADD KEY `files_template_file` (`fileId`), ADD CONSTRAINT `files_template_file` FOREIGN KEY (`fileId`) REFERENCES `files_node` (`id`) ON DELETE SET NULL";

// Custom fields of files and folders
$updates['202612241100'][] = "CREATE TABLE `files_node_custom_fields` (
  `id` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `files_node_custom_fields_ibfk_1` FOREIGN KEY (`id`) REFERENCES `files_node` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

// The paths that custom fields of the type "File" had in the old module, for a reset of the migration
$updates['202612241500'][] = "CREATE TABLE `files_migration_path` (
  `fieldId` int(11) NOT NULL,
  `entityId` int(11) NOT NULL,
  `path` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `nodeId` int(11) DEFAULT NULL,
  PRIMARY KEY (`fieldId`, `entityId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
