<?php
$updates['201906171103'][] = 'update core_entity set name = "WopiService" where name="Service" and moduleId = (select id from core_module where package="business" and name="wopi")';
$updates['201906171103'][] = 'ALTER TABLE `wopi_service` DROP INDEX `type`;';
$updates['201906171103'][] = 'ALTER TABLE `wopi_service` ADD UNIQUE(`type`);';
$updates['202006251434'][] = 'ALTER TABLE `wopi_service` ADD `wopiClientUri` TEXT NULL DEFAULT NULL AFTER `type`;';
$updates['202012211721'][] = "ALTER TABLE `fs_files` ADD `version` INT UNSIGNED NOT NULL DEFAULT '1' AFTER `content_expire_date`;";

$updates['202101161516'][] = function() {
	\go\modules\community\wopi\Module::configureIntermeshCloud();
};


$updates['202105181215'][] = "update core_acl_group set level = 30 where aclId in (select aclId from wopi_service);";


$updates['202405310855'][] = "alter table wopi_service modify aclId int null;";
$updates['202405310855'][] = "update wopi_service set aclId = null where aclId not in (select id from core_acl);";
$updates['202405310855'][] = "alter table wopi_service add constraint wopi_service_core_acl_id_fk foreign key (aclId) references core_acl (id);";


$updates['202405310855'][] = function() {
	// fixes missing acl's that were cleaned up by garbage collection because foreign key was missing
	\go\modules\community\wopi\model\Service::check();
};

$updates['202405310855'][] = "alter table wopi_service modify aclId int not null;";

$updates['202601151128'][] = "UPDATE fs_filehandlers
SET cls = 'go\\\\modules\\\\community\\\\wopi\\\\filehandler\\\\Collabora' where cls = 'go\\\\modules\\\\business\\\\wopi\\\\filehandler\\\\Collabora';";
$updates['202601151128'][] = "UPDATE fs_filehandlers
SET cls = 'go\\\\modules\\\\community\\\\wopi\\\\filehandler\\\\Office365' where cls = 'go\\\\modules\\\\business\\\\wopi\\\\filehandler\\\\Office365';";

// WOPI tokens are bound to one file. Existing tokens were valid for all files of the user, so they are removed.
$updates['202611101200'][] = "DELETE FROM wopi_token;";
$updates['202611101200'][] = "ALTER TABLE `wopi_token` ADD `fileId` int(11) NOT NULL AFTER `userId`;";
$updates['202611101200'][] = "ALTER TABLE `wopi_token` ADD CONSTRAINT `wopi_token_fileId_fk` FOREIGN KEY (`fileId`) REFERENCES `fs_files` (`id`) ON DELETE CASCADE;";

// A token for a blob, like an e-mail attachment, that opens read-only. No foreign key to core_blob: a reference would
// keep the blob and let users read it through the token (see Blob::mayRead()).
$updates['202612221500'][] = "ALTER TABLE `wopi_token` MODIFY `fileId` int(11) NULL, ADD `blobId` binary(40) NULL AFTER `fileId`, ADD `blobName` varchar(190) NULL AFTER `blobId`;";
