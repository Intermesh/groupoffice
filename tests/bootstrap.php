<?php


ini_set('error_reporting', E_ALL); 
ini_set('display_errors', '1');
ini_set('display_startup_errors', '1');

use go\core;
use go\core\App;
use go\core\cli\State;
use GO\Base\Model\Module;
use go\core\model\User;
use go\core\orm\Property;

const INSTALL_NEW = 0;
const INSTALL_UPGRADE = 1;
const INSTALL_NONE = 2;

$autoLoader = require(__DIR__ . "/../www/vendor/autoload.php");
$autoLoader->add('go\\', __DIR__);

$dataFolder = new \go\core\fs\Folder( '/tmp/phpunit');

require(__DIR__ . "/config.php");
if (!preg_match('/^[a-zA-Z0-9_]+$/', $config['db_name'])) {
	throw new Exception("Invalid test database name: " . $config['db_name']);
}
$dbName = $config['db_name'];
$config['file_storage_path'] = $dataFolder->getPath();
$config['tmpdir'] = $dataFolder->getFolder('tmp')->getPath();

try {
	//for autoload
	App::get();

	// debugger
	//go()->getDebugger()->enabled = true;
	//go()->getDebugger()->output = true;

	$c = new core\util\ArrayObject(go()->getConfig());
	$c->mergeRecursive($config);
	go()->setConfig($c->getArray());
	// The legacy config always ends these with a slash, and legacy code appends paths to them
	\GO::config()->file_storage_path = rtrim($config['file_storage_path'], '/') . '/';
	\GO::config()->tmpdir = rtrim($config['tmpdir'], '/') . '/';

	// Install new if db doesn't exist otherwise use existing
	if(!isset($installDb)) {
		$installDb = !go()->isInstalled() ? INSTALL_NEW : INSTALL_NONE;
	}
	// PHPUnit loads the bootstrap in a function, so tests can't read $installDb
	define('TEST_INSTALL_DB', $installDb);

	if($installDb == INSTALL_NEW || $installDb == INSTALL_UPGRADE) {
		core\fs\FileSystemObject::allowRootFolderDelete();
		$dataFolder->delete();
		core\fs\FileSystemObject::allowRootFolderDelete(false);
		$dataFolder->create();


		//connect to server without database
		echo "MySQL host: ".  $config['db_host'] ."\n\n";

		$pdo = new PDO('mysql:host='. $config['db_host'], $config['db_user'], $config['db_pass']);

		try {

			// only for testing. It speeds up but never use this for production.
			$pdo->exec("SET GLOBAL innodb_flush_log_at_trx_commit = 2");
		} catch (\Exception $e) {
			echo "Could not relax InnoDB flushing: " . $e->getMessage() . "\n";
		}

		try {
			echo "Dropping database '" . $dbName . "'\n";
			$pdo->query("DROP DATABASE `" . $dbName . "`");
		}catch(\Exception $e) {
			echo $e->getMessage() ."\n";
		}

		GO::clearCache(); //legacy

		go()->getCache()->flush(false);
		go()->getDatabase()->clearCache();
		Property::clearCache();
		Property::clearCachedRelationStmts();


		echo "Creating database '" . $dbName . "'\n";
		$pdo->query("CREATE DATABASE `" . $dbName . "`");
		$pdo = null;
	}


	if($installDb == INSTALL_NEW) {

	  echo "Running install\n";
		$admin = [
			'displayName' => "System Administrator",
			'username' => "admin",
			'password' => "adminsecret",
			'email' => "admin@intermesh.mailserver",
			'language' => 'nl'
		];

		try {

			// only for testing. It speeds up but never use this for production.
			go()->getDbConnection()->exec("SET GLOBAL innodb_flush_log_at_trx_commit = 2");
		} catch (\Exception $e) {
			echo "Could not relax InnoDB flushing: " . $e->getMessage() . "\n";
		}

		$installer = go()->getInstaller();
		$installer->install($admin);

		$success = \go\modules\community\test\Module::get()->install();
		if(!$success) {
			throw new Exception("Could not install test module");
		}
		//install not yet refactored modules
		GO::$ignoreAclPermissions = true;
		$modules = GO::modules()->getAvailableModules();

		foreach ($modules as $moduleClass) {

			$moduleController = $moduleClass::get();
			if ($moduleController instanceof core\Module) {
				continue;
			}
			if ($moduleController->autoInstall() && $moduleController->isInstallable()) {
				Module::install($moduleController->name());
			}
		}

		GO::$ignoreAclPermissions = false;

		// Installer::installLegacy() does this for a real installation
		go()->getSettings()->databaseVersion = go()->getVersion();
		go()->getSettings()->save();

		echo "Done\n\n";
	} else if($installDb == INSTALL_UPGRADE) {
        echo "Running upgrade: ";
		// The data with the professional modules is in the private business repository. Without it only the free modules
		// are upgraded. UPGRADE_DATA selects another folder.
		$upgradeData = getenv('UPGRADE_DATA');
		if (!$upgradeData) {
			$upgradeData = __DIR__ . '/../www/go/modules/business/tests/upgradetest';
			if (!is_dir($upgradeData)) {
				$upgradeData = __DIR__ . '/upgradetest';
			}
		}
		if (!is_file($upgradeData . '/go260.sql')) {
			throw new Exception("No upgrade data in " . $upgradeData);
		}
		define('TEST_UPGRADE_DUMP', $upgradeData . '/go260.sql');
		$importCmd = 'mysql --skip-ssl -h ' .  escapeshellarg($config['db_host']) . ' -u '.escapeshellarg($config['db_user']) . ' -p'.escapeshellarg($config['db_pass']).' ' . escapeshellarg($dbName) . ' < ' . escapeshellarg(TEST_UPGRADE_DUMP);
        echo "Running: " . $importCmd . "\n";
	  system($importCmd);

	  $copyCmd = 'cp -r ' . escapeshellarg($upgradeData . '/260data') . '/* ' . $dataFolder->getPath();
	  echo "Running: " . $copyCmd . "\n";
	  system($copyCmd);

	  // The empty folders of the database dump, which git can't store
	  foreach (['trash', 'log', 'tmp'] as $folder) {
		  $dataFolder->getFolder($folder)->create();
	  }

	  system('chown -R www-data:www-data ' . $dataFolder->getPath());

		// for moving wopi module
		go()->getDbConnection()->exec("update core_module set package='community' where name='wopi'");

		// Prepares the test database for the professional modules
		if (is_file($upgradeData . '/prepare.php')) {
			require($upgradeData . '/prepare.php');
		}

	  go()->getInstaller()->upgrade();

    $mod = \go\modules\community\test\Module::get();
    if(!$mod->isInstalled(false)) {
	    $success = $mod->install();

			if(!$success) {
				throw new Exception("Could not install test module");
			}
    }

  } else {
		echo "Using existing database '" . $dbName . "'\n";
	}
	// The pwned module checks every new password with an online service, which makes tests slow and dependent on the network
	$pwned = \go\core\model\Module::findByName('community', 'pwned');
	if($pwned) {
		$pwned->enabled = false;
		if(!$pwned->save()) {
			throw new Exception("Could not disable the pwned module");
		}
	}

	// The install runs in Dutch, so the translated install is tested too, but the tests check English messages. Tests that
	// act as the admin would otherwise switch the language to Dutch for the tests after them.
	go()->getDbConnection()->update('core_user', ['language' => 'en'], ['id' => User::ID_SUPER_ADMIN])->execute();
	// The session still has the admin of the Dutch install, and sets the language of that user when a test acts as the admin
	GO::session()->setCurrentUser(\GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN, false, true, true));
	go()->getLanguage()->setLanguage('en');

	go()->rebuildCache();

	go()->setAuthState(new State());


	go()->getSettings()->systemEmail = 'admin@intermesh.localhost';
	go()->getSettings()->smtpHost = 'mailserver';
	go()->getSettings()->smtpPort = 25;
	go()->getSettings()->smtpEncryption = null;
	// Fake URL. Saved, because the CLI has no request to take the host from and rebuildCache() reloads the settings.
	go()->getSettings()->URL = "http://localhost/";
	go()->getSettings()->save();
	// The request caches the host, which it took from the URL setting before it was set
	core\http\Request::destroy();

} catch (Exception $e) {
	echo $e;
	throw $e;
}



echo "Done\n\n\n";
