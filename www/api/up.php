<?php
/**
 * Checks if system is OK. Can be used for uptime monitoring
 */
use go\core\App;
use go\core\ErrorHandler;
use go\core\fs\Folder;
use go\core\http\Response;

require("../vendor/autoload.php");

$minSpace = 1024 * 1024 * 1024; // start erroring on 1G disk space left

/**
 * Responds with status 500, logs the error and stops
 */
function fail(string $msg): never {
	Response::get()->setStatus(500);
	ErrorHandler::log($msg);
	exit();
}

/**
 * Checks that the folder has enough free space and can be written to
 */
function checkFolder(Folder $folder, string $testFile, int $minSpace): void {
	$free = disk_free_space($folder->getPath());
	if($free === false) {
		fail("Can't read free disk space of " . $folder->getPath());
	}

	if($free < $minSpace) {
		fail("Out of disk space in " . $folder->getPath());
	}

	if(!$folder->getFile($testFile)->putContents(date("c"))) {
		fail("Can't write to " . $folder->getPath());
	}
}

try {
	// check read db
	$settings = App::get()->getDbConnection()->select()->from("core_setting")->limit(1)->single();

	checkFolder(go()->getDataFolder(), "log/up.txt", $minSpace);
	checkFolder(go()->getTmpFolder(), "up.txt", $minSpace);

	echo "All OK";

} catch(Throwable $e) {
	Response::get()->setStatus(500);
	echo "Internal Server Error";
	ErrorHandler::logException($e);
}
