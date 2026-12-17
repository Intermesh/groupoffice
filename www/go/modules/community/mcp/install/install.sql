CREATE TABLE `mcp_key`
(
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `userId`     INT(11)      NOT NULL,
    `name`       VARCHAR(190) NOT NULL,
    `secretHash` VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `oauthClientId` INT(11)  NULL,
    `createdAt`  DATETIME     NOT NULL,
    `expiresAt`  DATETIME     NOT NULL,
    `lastUsedAt` DATE         NULL,
    PRIMARY KEY (`id`),
    KEY `userId` (`userId`),
    UNIQUE KEY `userId_oauthClientId` (`userId`, `oauthClientId`),
    CONSTRAINT `mcp_key_core_oauth_client`
        FOREIGN KEY (`oauthClientId`)
            REFERENCES `core_oauth_client` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION,
    CONSTRAINT `mcp_key_core_user`
        FOREIGN KEY (`userId`)
            REFERENCES `core_user` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION
) ENGINE = InnoDB;

CREATE TABLE `mcp_key_entity`
(
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `keyId`        INT UNSIGNED NOT NULL,
    `entityTypeId` INT(11)      NOT NULL,
    `entityId`     VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
    `mayWrite`     TINYINT(1)   NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    UNIQUE KEY `keyId_entityTypeId_entityId` (`keyId`, `entityTypeId`, `entityId`),
    CONSTRAINT `mcp_key_entity_mcp_key`
        FOREIGN KEY (`keyId`)
            REFERENCES `mcp_key` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION,
    CONSTRAINT `mcp_key_entity_core_entity`
        FOREIGN KEY (`entityTypeId`)
            REFERENCES `core_entity` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION
) ENGINE = InnoDB;

CREATE TABLE `mcp_upload_token`
(
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `keyId`      INT UNSIGNED NOT NULL,
    `tokenHash`  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `name`       VARCHAR(190) NOT NULL,
    `type`       VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `expiresAt`  DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `tokenHash` (`tokenHash`),
    KEY `expiresAt` (`expiresAt`),
    CONSTRAINT `mcp_upload_token_mcp_key`
        FOREIGN KEY (`keyId`)
            REFERENCES `mcp_key` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION
) ENGINE = InnoDB;

CREATE TABLE `mcp_download_token`
(
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `keyId`      INT UNSIGNED NOT NULL,
    `tokenHash`  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `blobId`     BINARY(40)   NOT NULL,
    `name`       VARCHAR(190) NOT NULL,
    `type`       VARCHAR(129) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    `expiresAt`  DATETIME     NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `tokenHash` (`tokenHash`),
    KEY `expiresAt` (`expiresAt`),
    CONSTRAINT `mcp_download_token_mcp_key`
        FOREIGN KEY (`keyId`)
            REFERENCES `mcp_key` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION,
    CONSTRAINT `mcp_download_token_core_blob`
        FOREIGN KEY (`blobId`)
            REFERENCES `core_blob` (`id`)
            ON DELETE CASCADE
            ON UPDATE NO ACTION
) ENGINE = InnoDB;
