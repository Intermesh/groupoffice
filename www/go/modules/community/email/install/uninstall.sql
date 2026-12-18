-- Only the tables of the index, which belong to this module alone. The tables it shares with the old e-mail module are
-- dropped in Module::beforeUninstall(), because this file also runs when an installation fails.
DROP TABLE IF EXISTS `email_account_template`;
DROP TABLE IF EXISTS `email_legacy_template`;
DROP TABLE IF EXISTS `email_submission`;
DROP TABLE IF EXISTS `email_account_sync`;
DROP TABLE IF EXISTS `email_mailbox_user`;
DROP TABLE IF EXISTS `email_message_id`;
DROP TABLE IF EXISTS `email_address`;
DROP TABLE IF EXISTS `email_keyword`;
DROP TABLE IF EXISTS `email_map`;
DROP TABLE IF EXISTS `email_email`;
DROP TABLE IF EXISTS `email_thread`;
DROP TABLE IF EXISTS `email_mailbox`;
