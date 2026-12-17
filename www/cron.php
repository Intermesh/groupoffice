#!/usr/bin/env php
<?php
/**
 * CRON script
 * Runs scheduled tasks for the system like garbage collection, sending of newsletters etc. *
 *
 * sudo -u www-data php ./cli.php core/System/runCron --module='something' --package='community' --name='GarbageCollection' --debug
 *
 */
use GO\Base\Cron\CronJob;
use GO\Base\Db\FindCriteria;
use GO\Base\Db\FindParams;
use GO\Base\Util\Date\DateTime as DateTimeAlias;
use go\core\App;
use go\core\cli\State;
use go\core\model\CronJobSchedule;
use go\core\util\Lock;

if(!empty($argv[1])) {
	define('GO_CONFIG_FILE', $argv[1]);
}

require_once(__DIR__ . '/vendor/autoload.php');

//The server manager calls cron via HTTP because it doesn't know the document root when running
//multiple versions of GO.v It passes ?exec=1 to make it run on the command line.
//Run it with the CLI binary of the PHP version that serves this request, which can differ from the default "php".
if(!empty($_GET['exec'])) {
	$php = App::get()->getEnvironment()->getPhpCliBinary();
	$cmd = ($php ? escapeshellarg($php) . " " : "") . escapeshellarg(__FILE__) . " " . escapeshellarg(App::findConfigFile()) . " > /dev/null 2>/dev/null &";
    //echo $cmd . "\n";
	exec($cmd, $output, $result);
	if($result !==  0) {
	    throw new Exception("Failed to run CRON with command: " . $cmd );
    }
	exit();
}

App::get()->setAuthState(new State());

//for debugging
//go()->getDebugger()->enable();
go()->getDebugger()->output = true;
//go()->getDbConnection()->debug = true;

if(go()->getSettings()->databaseVersion != go()->getVersion()) {
    echo "Aborting CRON because an update is needed: " . go()->getSettings()->databaseVersion . " -> " . go()->getVersion() . "\n";
	exit();
}
$date = new go\core\util\DateTime();

go()->getSettings()->cronLastRun = $date;
go()->getSettings()->save();

$lock = new Lock("cron", false);

if(!$lock->lock()) {
    go()->debug("cron.php is locked (already running)");
    exit();
}


CronJobSchedule::runNext();

