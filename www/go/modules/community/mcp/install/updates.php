<?php
// Schema changes after the first release go here, keyed by timestamp: $updates['YYYYMMDDHHMM'][] = "SQL";

// An AI assistant connected with OAuth gets a key without a secret, linked to its OAuth client
$updates['202611131600'][] = "ALTER TABLE mcp_key MODIFY secretHash VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL";
$updates['202611131600'][] = "ALTER TABLE mcp_key ADD oauthClientId INT(11) NULL AFTER secretHash, ADD UNIQUE KEY userId_oauthClientId (userId, oauthClientId), ADD CONSTRAINT mcp_key_core_oauth_client FOREIGN KEY (oauthClientId) REFERENCES core_oauth_client (id) ON DELETE CASCADE ON UPDATE NO ACTION";

// Single items of a tool provider, like one e-mail account, next to whole entity types
$updates['202611161200'][] = "ALTER TABLE mcp_key_entity ADD entityId VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER entityTypeId, DROP INDEX keyId_entityTypeId, ADD UNIQUE KEY keyId_entityTypeId_entityId (keyId, entityTypeId, entityId)";

// E-mail accounts hold passwords: they're only picked one by one through the e-mail tools, never as a whole entity type
$updates['202611161300'][] = "DELETE mke FROM mcp_key_entity mke JOIN core_entity e ON e.id = mke.entityTypeId JOIN core_module m ON m.id = e.moduleId WHERE mke.entityId IS NULL AND e.name = 'Account' AND m.name = 'email' AND m.package IS NULL";

// Short-lived tokens to upload a file with curl instead of base64 in a tool call
$updates['202612081200'][] = "CREATE TABLE `mcp_upload_token` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `keyId` INT UNSIGNED NOT NULL, `tokenHash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `name` VARCHAR(190) NOT NULL, `type` VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `expiresAt` DATETIME NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `tokenHash` (`tokenHash`), KEY `expiresAt` (`expiresAt`), CONSTRAINT `mcp_upload_token_mcp_key` FOREIGN KEY (`keyId`) REFERENCES `mcp_key` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION) ENGINE = InnoDB";

// Short-lived tokens to download the original file of a blob with curl, like an e-mail attachment
$updates['202612091200'][] = "CREATE TABLE `mcp_download_token` (`id` INT UNSIGNED NOT NULL AUTO_INCREMENT, `keyId` INT UNSIGNED NOT NULL, `tokenHash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `blobId` BINARY(40) NOT NULL, `name` VARCHAR(190) NOT NULL, `type` VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL, `expiresAt` DATETIME NOT NULL, PRIMARY KEY (`id`), UNIQUE KEY `tokenHash` (`tokenHash`), KEY `expiresAt` (`expiresAt`), CONSTRAINT `mcp_download_token_mcp_key` FOREIGN KEY (`keyId`) REFERENCES `mcp_key` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION, CONSTRAINT `mcp_download_token_core_blob` FOREIGN KEY (`blobId`) REFERENCES `core_blob` (`id`) ON DELETE CASCADE ON UPDATE NO ACTION) ENGINE = InnoDB";
