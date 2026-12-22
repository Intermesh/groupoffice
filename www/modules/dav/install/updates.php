<?php
$updates["201507270954"][]="CREATE TABLE dav_locks (
    id INTEGER UNSIGNED NOT NULL PRIMARY KEY AUTO_INCREMENT,
    owner VARCHAR(100),
    timeout INTEGER UNSIGNED,
    created INTEGER,
    token VARBINARY(100),
    scope TINYINT,
    depth TINYINT,
    uri VARBINARY(1000),
    INDEX(token),
    INDEX(uri(100))
);";

// WebDAV uses the locks of the files module, see go/modules/community/files/dav/LockPlugin.php
$updates["202612221200"][]="DROP TABLE IF EXISTS dav_locks;";
