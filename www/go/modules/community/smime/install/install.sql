-- The tables of the old smime module, which depends on this module and uses them too. They exist already when the
-- old module was installed before.
CREATE TABLE IF NOT EXISTS `smi_pkcs12` (
	`id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`account_id` INT(11) NOT NULL,
	`cert` MEDIUMBLOB NULL,
	`serial` VARCHAR(100) NOT NULL,
	`valid_until` DATETIME NOT NULL,
	`valid_since` DATETIME NOT NULL,
	`provided_by` VARCHAR(128) NOT NULL,
	PRIMARY KEY (`id`),
	INDEX `fk_pks_cert_account_id_email_account_idx` (`account_id` ASC),
	CONSTRAINT `fk_pks_cert_account_id_email_account`
		FOREIGN KEY (`account_id`)
			REFERENCES `em_accounts` (`id`)
			ON DELETE CASCADE
			ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `smi_certs` (
	`id` INT(11) NOT NULL AUTO_INCREMENT,
	`user_id` INT(11) NOT NULL,
	`email` VARCHAR(255) NOT NULL,
	`cert` TEXT NOT NULL,
	PRIMARY KEY (`id`),
	KEY `user_id` (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `smi_account_settings` (
	`account_id` INT(11) NOT NULL,
	`always_sign` TINYINT(1) NOT NULL,
	PRIMARY KEY (`account_id`),
	CONSTRAINT `fk_account_id_to_email_account`
		FOREIGN KEY (`account_id`)
			REFERENCES `em_accounts` (`id`)
			ON DELETE CASCADE
			ON UPDATE NO ACTION
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
