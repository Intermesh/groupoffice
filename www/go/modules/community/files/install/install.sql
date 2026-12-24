-- Folders and files of JMAP FileNode. Change them in install/updates.php too.

CREATE TABLE `files_node` (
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
  `lockId` varchar(192) DEFAULT NULL,
  `lockedBy` int(11) DEFAULT NULL,
  `lockExpiresAt` datetime DEFAULT NULL,
  `version` int(11) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  UNIQUE KEY `files_node_parent_name` (`parentId`, `name`),
  KEY `files_node_acl` (`aclId`),
  KEY `files_node_role` (`role`, `quotaUserId`),
  KEY `files_node_entity` (`entityTypeId`, `entityId`),
  KEY `files_node_blob` (`blobId`),
  KEY `files_node_expires` (`expiresAt`),
  CONSTRAINT `files_node_parent` FOREIGN KEY (`parentId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`),
  CONSTRAINT `files_node_acl` FOREIGN KEY (`aclId`) REFERENCES `core_acl` (`id`),
  CONSTRAINT `files_node_quota_user` FOREIGN KEY (`quotaUserId`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_node_entity_type` FOREIGN KEY (`entityTypeId`) REFERENCES `core_entity` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_created_by` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_node_locked_by` FOREIGN KEY (`lockedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_node_modified_by` FOREIGN KEY (`modifiedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Closure table: a row for every node and each of its ancestors, and one for the node itself with depth 0
CREATE TABLE `files_node_tree` (
  `ancestorId` int(11) NOT NULL,
  `nodeId` int(11) NOT NULL,
  `depth` smallint(5) UNSIGNED NOT NULL,
  PRIMARY KEY (`ancestorId`, `nodeId`),
  KEY `files_node_tree_node` (`nodeId`, `depth`),
  CONSTRAINT `files_node_tree_ancestor` FOREIGN KEY (`ancestorId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_tree_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Earlier content of a file. createdAt and createdBy are when and by whom it was the content.
CREATE TABLE `files_version` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `files_trash` (
  `nodeId` int(11) NOT NULL,
  `originalParentId` int(11) DEFAULT NULL,
  `originalName` varchar(255) COLLATE utf8mb4_bin NOT NULL,
  `originalPath` text DEFAULT NULL,
  `deletedBy` int(11) DEFAULT NULL,
  `deletedAt` datetime NOT NULL,
  PRIMARY KEY (`nodeId`),
  CONSTRAINT `files_trash_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_trash_deleted_by` FOREIGN KEY (`deletedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `files_share_link` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `files_node_user` (
  `nodeId` int(11) NOT NULL,
  `userId` int(11) NOT NULL,
  `modSeq` int(11) NOT NULL DEFAULT 0,
  `notify` tinyint(1) NOT NULL DEFAULT 0,
  `isFavorite` tinyint(1) NOT NULL DEFAULT 0,
  `favoriteName` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`nodeId`,`userId`),
  KEY `files_node_user_user` (`userId`),
  CONSTRAINT `files_node_user_node` FOREIGN KEY (`nodeId`) REFERENCES `files_node` (`id`) ON DELETE CASCADE,
  CONSTRAINT `files_node_user_user` FOREIGN KEY (`userId`) REFERENCES `core_user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `files_notification` (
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
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- State of the migration from the old files module, see go\modules\community\files\migration\Migrator
CREATE TABLE `files_migration` (
  `name` varchar(64) NOT NULL,
  `value` text DEFAULT NULL,
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Files that users copy to start a new document
CREATE TABLE `files_template` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(190) NOT NULL,
  `groupName` varchar(100) DEFAULT NULL,
  `fileName` varchar(190) DEFAULT NULL,
  `blobId` binary(40) NOT NULL,
  `extension` varchar(20) NOT NULL,
  `hasTags` tinyint(1) NOT NULL DEFAULT 0,
  `filesFolderId` int(11) DEFAULT NULL,
  `fileId` int(11) DEFAULT NULL,
  `aclId` int(11) NOT NULL,
  `createdBy` int(11) DEFAULT NULL,
  `createdAt` datetime NOT NULL,
  `modifiedBy` int(11) DEFAULT NULL,
  `modifiedAt` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `files_template_acl` (`aclId`),
  KEY `files_template_blob` (`blobId`),
  KEY `files_template_file` (`fileId`),
  CONSTRAINT `files_template_acl` FOREIGN KEY (`aclId`) REFERENCES `core_acl` (`id`),
  CONSTRAINT `files_template_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`),
  CONSTRAINT `files_template_file` FOREIGN KEY (`fileId`) REFERENCES `files_node` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_template_created_by` FOREIGN KEY (`createdBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL,
  CONSTRAINT `files_template_modified_by` FOREIGN KEY (`modifiedBy`) REFERENCES `core_user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Custom fields of files and folders
CREATE TABLE `files_node_custom_fields` (
  `id` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  CONSTRAINT `files_node_custom_fields_ibfk_1` FOREIGN KEY (`id`) REFERENCES `files_node` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The paths that custom fields of the type "File" had in the old module, for a reset of the migration
CREATE TABLE `files_migration_path` (
  `fieldId` int(11) NOT NULL,
  `entityId` int(11) NOT NULL,
  `path` varchar(512) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `nodeId` int(11) DEFAULT NULL,
  PRIMARY KEY (`fieldId`, `entityId`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
