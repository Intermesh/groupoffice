<?php

namespace go\core;

use Exception;
use GO;
use GO\Base\Db\ActiveRecord;
use GO\Base\Exception\AccessDenied;
use GO\Base\Mail\Message;
use GO\Base\Model\Template;
use go\core\auth\ForcePasswordChange;
use go\core\auth\Password;
use go\core\auth\TemporaryState;
use go\core\cache\None;
use go\core\db\DbException;
use go\core\db\Query;
use go\core\db\Utils;
use go\core\fs\File;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Module as GoCoreModule;
use go\core\model\User;
use go\core\orm\Entity;
use go\core\util\ClassFinder;
use go\core\util\Lock;
use PDO;
use PDOException;

class Installer {
	
	use event\EventEmitterTrait;
	
	const MIN_UPGRADABLE_VERSION = "26.0.62";
	
	const EVENT_UPGRADE = 'upgrade';

	private static $isInstalling = false;
	private static $isUpgrading = false;

	/**
	 * Check if it's installing or upgrading
	 * 
	 * @return bool
	 */
	public static function isInProgress(): bool
	{
		return static::isUpgrading() || static::isInstalling();
	}

	/**
	 * Check if it's installing
	 * 
	 * @return bool
	 */
	public static function isInstalling(): bool
	{
		return self::$isInstalling || (basename(dirname($_SERVER['PHP_SELF'])) == 'install' && basename($_SERVER['PHP_SELF']) != 'upgrade.php');
	}

	/**
	 * Check if it's upgrading
	 * 
	 * @return bool
	 */
	public static function isUpgrading(): bool
	{
		return self::$isUpgrading || basename($_SERVER['PHP_SELF']) == 'upgrade.php';
	}

	/**
	 * Check if the web upgrade may run for the current request.
	 *
	 * When the database version differs from the code version, Group-Office can't be used until it's upgraded and
	 * login may not work with the old schema, so anyone may start it. When the database is up to date, only an
	 * administrator may run it again. Also used to protect install/license.php.
	 *
	 * @return bool
	 */
	public function isUpgradeAllowed(): bool
	{
		if (go()->getSettings()->databaseVersion != go()->getVersion()) {
			return true;
		}

		$state = go()->getAuthState();
		return $state !== null && $state->isAuthenticated() && $state->isAdmin();
	}

	/**
	 * @throws Exception
	 */
	public function enableGarbageCollection() {
		$job = model\CronJobSchedule::findByName("GarbageCollection", "core", "core");
		if(!$job) {
			$this->createGarbageCollection();
		}

	}

	/**
	 * @throws Exception
	 */
	private function createGarbageCollection(): model\CronJobSchedule
	{

		$module = model\Module::findByName("core", "core");

		$cron = new model\CronJobSchedule();
		$cron->moduleId = $module->id;
		$cron->name = "GarbageCollection";
		$cron->expression = "0 0 * * *";
		$cron->description = "Garbage collection";

		if(!$cron->save()) {
			throw new Exception("Failed to save cron job: " . var_export($cron->getValidationErrors(), true));
		}

		return $cron;
	}

	private function createEmailReminderCron() {

		$module = model\Module::findByName("core", "core");

		$cron = new model\CronJobSchedule();
		$cron->moduleId = $module->id;
		$cron->name = "EmailAlerts";
		$cron->expression = "* * * * *";
		$cron->description = "Email alerts";

		if(!$cron->save()) {
			throw new Exception("Failed to save cron job: " . var_export($cron->getValidationErrors(), true));
		}

		\go\core\cron\EmailReminders::install("*/5 * * * *");
	}

	/**
	 * 
	 * @param array $adminValues
	 * @param Module[]|null $installModules
	 * @throws Exception
	 */
	public function install(array $adminValues = [], array|null $installModules = null) {

		ini_set("max_execution_time", 0);
		

		//don't cache on install
		go()->clearCache();
		$cacheCls = get_class(go()->getCache());
		go()->setCache(new None());
		go()->disableEvents();


		self::$isInstalling = true;

		ActiveRecord::$log_enabled = false;
		
		jmap\Entity::$trackChanges = false;

		$database = go()->getDatabase();

		if (count($database->getTables())) {
			throw new Exception("Database is not empty");
		}

		$database->setUtf8();

		// set default engine to InnoDB
		go()->getDbConnection()->exec("SET default_storage_engine=InnoDB;");

		Utils::runSQLFile(Environment::get()->getInstallFolder()->getFile("go/core/install/install.sql"));
		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);

		if(isset($adminValues['language'])) {
			go()->getSettings()->language = $adminValues['language'];
			go()->getLanguage()->setLanguage($adminValues['language']);
		}

		$this->installGroups();

		$admin = $this->installAdminUser($adminValues);



		$this->installCoreModule();
				
		$this->registerCoreEntities();		

		// Fix chicken / egg problem for acl->entityTypeId
		Group::check();
		GoCoreModule::check();

		// The principal of the admin could not be saved before the core entities were registered. Alerts and other
		// records that reference the creator need it.
		$admin->savePrincipal = true;
		if(!$admin->savePrincipal()) {
			throw new Exception("Failed to create the principal of the admin user");
		}

		$tempAuthState = new TemporaryState();
		$tempAuthState->setUserId(1);
		go()->setAuthState($tempAuthState);
		
		$this->installEmailTemplate();

		if(!isset($installModules)) {
			$installModules = $this->getAutoInstallModules();
		}

		foreach ($installModules as $installModule) {
			if(!$installModule->isInstalled()) {
				if(!$installModule->install()) {
					throw new Exception("Failed to install module " .get_class($installModule));
				}
			}
		}

		// set language again as the model above gets lost by clearing cache during install
		go()->getSettings()->language = $admin->language;
		go()->getSettings()->systemEmail = $admin->email;
		go()->getSettings()->databaseVersion = go()->getVersion();
		go()->getSettings()->setDefaultGroups([Group::ID_INTERNAL]);
		go()->getSettings()->save();

		go()->setCache(new $cacheCls);
		go()->rebuildCache();

		//phpunit tests will use change tracking after install
		jmap\Entity::$trackChanges = true;
		if($oldFKchecks) {
			go()->getDbConnection()->foreignKeyChecks(true);
		}
		self::$isInstalling = false;

		go()->enableEvents();
	}

	/**
	 * Completes a new installation after install(): installs the legacy modules that install automatically, adds the
	 * default cron jobs and caches the legacy event listeners.
	 *
	 * Used by the web installer and the core/System/install command.
	 *
	 * @throws Exception
	 */
	public function installLegacy(): void
	{
		// Fresh install: the modules are installed for the whole system. The ACL bypass is restored below.
		// nosemgrep: go-acl-bypass-not-restored
		GO::$ignoreAclPermissions = true;
		try {
			foreach (GO::modules()->getAvailableModules() as $moduleClass) {
				$moduleController = $moduleClass::get();
				if ($moduleController instanceof Module) {
					continue;
				}
				if ($moduleController->autoInstall() && $moduleController->isInstallable()) {
					try {
						\GO\Base\Model\Module::install($moduleController->name(), false, $moduleController::getDefaultSortOrder());
					} catch (Exception $e) {
						//could be a license error due to an unlicensed module depending
						//on a licensed module
						ErrorHandler::logException($e);
					}
				}
			}
		} finally {
			GO::$ignoreAclPermissions = false;
		}

		$this->installLegacyCronJob('Email Reminders', '*/5', '*', 'GO\Base\Cron\EmailReminders');
		$this->installLegacyCronJob('Calculate disk usage', '1', '1', 'GO\Base\Cron\CalculateDiskUsage');

		\GO\Base\Observable::cacheListeners();

		User::findById(1)->legacyOnSave();
	}

	/**
	 * @throws Exception
	 */
	private function installLegacyCronJob(string $name, string $minutes, string $hours, string $job): void
	{
		$cron = new \GO\Base\Cron\CronJob();
		$cron->setAttributes([
			'name' => $name,
			'active' => true,
			'runonce' => false,
			'minutes' => $minutes,
			'hours' => $hours,
			'monthdays' => '*',
			'months' => '*',
			'weekdays' => '*',
			'job' => $job,
		], false);

		if (!$cron->save()) {
			throw new Exception("Could not save cron job '" . $name . "': " . var_export($cron->getValidationErrors(), true));
		}
	}

	/**
	 * @return Module[]
	 */
	private function getAutoInstallModules(): array
	{
		$availableModules = Module::findAvailable();
		$installModules = [];
		foreach($availableModules as $modCls) {
			$mod = $modCls::get();
			if($mod->autoInstall() && $mod->isInstallable()) {
				$installModules[] = $mod;
			}
		}

		return $installModules;
	}


	/**
	 * @throws orm\exception\SaveException
	 * @throws Exception
	 * @throws Exception
	 * @throws Exception
	 */
	private function registerCoreEntities() {
		$classFinder = new ClassFinder(false);
		$classFinder->addNamespace("go\\core");

		$entities = $classFinder->findByParent(Entity::class);

		foreach ($entities as $entity) {
			if (!$entity::entityType()) {
				return;
			}
		}

		//Allow people to read filters by default
		model\EntityFilter::entityType()->setDefaultAcl([Group::ID_EVERYONE => Acl::LEVEL_READ]);
		//Allow people to read custom fieldsets by default
		model\FieldSet::entityType()->setDefaultAcl([Group::ID_EVERYONE => Acl::LEVEL_WRITE]);
		//groups readble to everyone
		Group::entityType()->setDefaultAcl([Group::ID_EVERYONE => Acl::LEVEL_READ]);
	}

	/**
	 * @throws Exception
	 */
	private function installCoreModule() {

		$module = new model\Module();
		$module->name = 'core';
		$module->package = 'core';
		$module->version = go()->getUpdateCount();

		//Share core with everyone
		$module->permissions[Group::ID_EVERYONE] = (new model\Permission($module))
			->setRights(['mayRead' => true]);
		if(!$module->save()) {
			throw new Exception("Could not save core module: " . var_export($module->getValidationErrors(), true));
		}


		$this->createGarbageCollection();
		$this->createEmailReminderCron();

		if(!Password::register()) {
			throw new Exception("Failed to register Password authenticator");
		}

		if(!ForcePasswordChange::register()) {
			throw new Exception("Failed to register Password authenticator");
		}
	}

	/**
	 * @throws Exception
	 */
	private function installAdminUser($adminValues): User
	{
		$admin = new User();
		$admin->savePrincipal = false;
		$admin->id = 1; //fixed ID for clustered setups
		$admin->displayName = "System administrator";
		$admin->username = "admin";
		$admin->email = "admin@localhost.localdomain";
		$admin->setPassword("admin");

		$admin->setValues($adminValues);

		if (!isset($admin->recoveryEmail)) {
			$admin->recoveryEmail = $admin->email;
		}

		$admin->groups[] = Group::ID_ADMINS;		

		if (!$admin->save()) {
			throw new Exception("Failed to create admin user: " . var_export($admin->getValidationErrors(), true));
		}

		return $admin;
	}

	/**
	 * @throws Exception
	 */
	private function installGroups() {
		$id = 1;
		foreach (["Admins", "Everyone", "Internal"] as $groupName) {
			$group = new Group();
			//fixed ID for cluster setups. See https://github.com/Intermesh/groupoffice/issues/742
			$group->id = $id++;
			$group->name = go()->t($groupName);
			if (!$group->save()) {
				throw new Exception("Could not create group: " . $group->getValidationErrorsAsString());
			}
		}
	}

	/**
	 * @throws AccessDenied
	 */
	private function installEmailTemplate() {
		$message = new Message();
		$message->setHtmlAlternateBody('Hi<gotpl if="contact:firstName"> {contact:firstName},</gotpl><br />
<br />
{body}<br />
<br />
'. go()->t("Best regards").'<br />
<br />
<br />
{user:displayName}<br />');
		
		$template = new Template();
		$template->setAttributes(array(
			'content' => $message->toString(),
			'name' => go()->t("Default"),
			'type' => Template::TYPE_EMAIL,
			'user_id' => 1
		));
		$template->save(true);
		/** @noinspection PhpUndefinedFieldInspection */
		$template->acl->addGroup(GO::config()->group_internal);
	}


	/**
	 * @throws Exception
	 */
	public function isValidDb() {
		if (!go()->getDatabase()->hasTable("core_module")) {
			throw new Exception("This is not a Group-Office 6.3+ database. Please upgrade to " . self::MIN_UPGRADABLE_VERSION . " first.");
		}

		if(!go()->getSettings()->databaseVersion) {
			throw new Exception("It looks like a previous installation attempt failed. Please try to reinstall with an empty database. If the problem persists please report the error.");
		}

		if (version_compare(go()->getSettings()->databaseVersion, self::MIN_UPGRADABLE_VERSION) === -1) {
			throw new Exception("Your version is " . go()->getSettings()->databaseVersion . ". Please upgrade to " . self::MIN_UPGRADABLE_VERSION . " first.");
		}

		$clientVersion = go()->getDbConnection()->getPDO()->getAttribute(PDO::ATTR_CLIENT_VERSION);
		if (strpos($clientVersion, 'mysqlnd') === false) {
			throw new Exception("PDO is not using the mysqlnd driver. Please make sure PDO uses mysqlnd. It's now using: " . $clientVersion);

		}
	}

	private function removeObsoleteModules() {
		$stmt = go()->getDbConnection()->delete('core_module',
			['name' =>
				[
					'cron',
					'tools',
					'log',
					'calexceptiongrid',
					'calignoreuuid',
					'displaypermissions'
				],
				'package' => null
			]);

		$stmt->execute();

	}

	/**
	 *
	 * @param bool|null $enabled
	 * @return array {name:string, package:string, version:int, enabled:bool}[]
	 */
	/**
	 * Modules that were renamed: [old package, old name, new package, new name]
	 */
	private const RENAMED_MODULES = [
		['business', 'onlyoffice', 'community', 'documentserver'],
		// Development versions had it in business before it moved to community
		['business', 'documentserver', 'community', 'documentserver'],
	];

	/**
	 * Rename the modules of {@see RENAMED_MODULES} in the database
	 *
	 * Runs before unavailable modules are disabled, because the old module folder doesn't exist anymore. The settings,
	 * permissions and ACL are linked by module ID, so they're kept. A module that is already installed with the new name
	 * isn't renamed: then the old one is disabled like any other unavailable module.
	 *
	 * @return int The number of renamed modules
	 */
	public function renameModules(): int
	{
		$count = 0;
		foreach (self::RENAMED_MODULES as [$oldPackage, $oldName, $newPackage, $newName]) {
			$exists = (new Query)
				->selectSingleValue('id')
				->from('core_module')
				->where(['package' => $newPackage, 'name' => $newName])
				->single();

			if ($exists) {
				continue;
			}

			$stmt = go()->getDbConnection()->update('core_module',
				['package' => $newPackage, 'name' => $newName],
				['package' => $oldPackage, 'name' => $oldName]);
			$stmt->execute();
			$count += $stmt->rowCount();
		}

		return $count;
	}

	public function getUnavailableModules(bool|null $enabled = true): array
	{
		$this->removeObsoleteModules();
		$this->renameModules();

		$modules = (new Query)
						->select('*')
						->from('core_module')					;


		if(isset($enabled)) {
			$modules->where('enabled', '=', $enabled);
		}


		$unavailable = [];
		foreach ($modules as $module) {

			//core modules from 6.3 are removed. Only core/core remains but is not at the usual location.
			if($module['package'] == "core") {
				continue;
			}

			if (isset($module['package']) && $module['package'] != 'legacy') {
				// The class map of an optimized autoloader still has the class of a removed module, so class_exists() would
				// fail on the include.
				if (!go()->getEnvironment()->getInstallFolder()->getFile("go/modules/" . $module['package'] . "/" . $module['name'] . "/Module.php")->exists()) {
					$unavailable[] = $module;
					continue;
				}
				$moduleCls = "go\\modules\\" . $module['package'] . "\\" . $module['name'] . "\\Module";
			} else
			{
				$moduleCls = "GO\\" . ucfirst($module['name']) . "\\" . ucfirst($module['name']) . "Module";
			}
			if (!class_exists($moduleCls)) {
				$unavailable[] = $module;
				continue;
			}

			$mod = $moduleCls::get();

			if (!$mod->isAvailable()) {
				$unavailable[] = $module;
			}
		}
		
		return $unavailable;
		
	}

	/**
	 * Disable modules that are no longer available
	 *
	 * @return bool true if modules were disabled
	 * @throws Exception
	 */
	public function disableUnavailableModules(): bool
	{

		$unavailable = $this->getUnavailableModules();
		if(count($unavailable)) {

			$where = (new Query);
			foreach($unavailable as $m) {
				$where->orWhere(['id' => $m['id']]);
			}
			$stmt = go()->getDbConnection()->update("core_module", ['enabled' => false], $where);
			$stmt->execute();

			return $stmt->rowCount() > 0;
		}

		return false;
	}

	/**
	 * @throws Exception
	 */
	private function initLogFile() {
		$logDir = go()->getDataFolder()->getFolder('log/upgrade/')->create();


		static::$logFile = $logDir->getFile(date('Ymd_His') . '.log');

		if(!static::$logFile->isWritable()){
			throw new Exception('Fatal error: Could not write to log file');
		}

		echo "Upgrade output will be logged into: " . static::$logFile->getRelativePath(go()->getDataFolder()) ."\n\n";
	}


	/**
	 * @var File
	 */
	private static $logFile;


	private static function upgradeLog($buffer)
	{
		self::$logFile->putContents($buffer, FILE_APPEND);
		return $buffer;
	}

	/**
	 * @throws Exception
	 */
	public function upgrade() {
		self::$isUpgrading = true;

		go()->setAuthState((new TemporaryState())->setUserId(1));
		GO::session()->runAsRoot();
		$oldIgnoreAcl = GO::$ignoreAclPermissions;
		GO::$ignoreAclPermissions = true;

		go()->disableEvents();

		$this->isValidDb();
		go()->getCache()->flush(true, false);
		GO::clearCache(); //legacy framework
		go()->setCache(new None());
		\GO\Base\Db\Columns::$forceLoad = true;
		
		$this->disableUnavailableModules();

		$lock = new Lock("upgrade", false);
		$lock->timeout = 0;
		if (!$lock->lock()) {
			throw new Exception("Upgrade is already in progress");
		}

		$this->initLogFile();
		ob_start([static::class, 'upgradeLog'], 128);
		
		ini_set("max_execution_time", 0);
		ini_set("memory_limit", -1);

		//don't be strict in upgrade
		go()->getDbConnection()->exec("SET sql_mode=''");

		jmap\Entity::$trackChanges = false;

		ActiveRecord::$log_enabled = false;

		// for moving wopi module. remove later.
		go()->getDbConnection()->exec("update core_module set package='community' where name='wopi'");

		$database = go()->getDatabase();
		$database->setUtf8();
		go()->getDbConnection()->exec("SET default_storage_engine=InnoDB;");
		
		go()->getDbConnection()->delete("core_entity", ['name' => 'GO\\Projects\\Model\\Project'])->execute();

		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);
		while (!$this->upgradeModules()) {
			echo "\n\nA module was refactored. Rerunning...\n\n";			
		}
		if($oldFKchecks) {
			go()->getDbConnection()->foreignKeyChecks(true);
		}

		echo "Rebuilding cache\n";

		//reset new cache
		$cls = go()->getConfig()['cache'];
		go()->setCache(new $cls);


		if(go()->getSettings()->databaseVersion != go()->getVersion()) {
			go()->getSettings()->upgradedFrom = go()->getSettings()->databaseVersion;
		}
		go()->getSettings()->databaseVersion = go()->getVersion();
		go()->getSettings()->save();

		go()->rebuildCache();

		echo "Registering all entities\n";		
		$modules = model\Module::find(['id', 'name', 'package', 'version', 'enabled'])->where(['enabled' => true])->all();
		foreach($modules as $module) {
			if($module->isAvailable()) {
				$module->module()->registerEntities();
			}
		}
	
		// Make sure core module is accessible for everyone
		$module  = GoCoreModule::findByName("core", "core");
		if(!isset($module->permissions[Group::ID_EVERYONE])) {
			$everyone = new model\Permission($module);
			$module->permissions[Group::ID_EVERYONE] = $everyone;
			$module->save();
		}

		go()->enableEvents();

		$this->fireEvent(static::EVENT_UPGRADE);

		//phpunit tests will use change tracking after install
		jmap\Entity::$trackChanges = true;

		self::$isUpgrading = false;

		$this->enableGarbageCollection();
		$this->enableDiskUsage();
		GO::$ignoreAclPermissions = $oldIgnoreAcl;

		// old framework messes it up somewhere
		date_default_timezone_set("UTC");

		echo "Done!\n";

		ob_flush();
		flush();

		ob_end_clean();
	}

    private function enableDiskUsage() {
	    $job = model\CronJobSchedule::findByName("CalculateDiskUsage", "core", "core");
	    if($job) {
		    return;
	    }

	    $module = model\Module::findByName("core", "core");

	    $cron = new model\CronJobSchedule();
	    $cron->moduleId = $module->id;
	    $cron->name = "CalculateDiskUsage";
	    $cron->expression = "1 1 * * *";
	    $cron->description = "Calculate disk usage";

	    if(!$cron->save()) {
		    throw new Exception("Failed to save cron job: " . var_export($cron->getValidationErrors(), true));
	    }
    }
	
	/**
	 * Use full for dev when you want to check what's going to happen.
	 * You can use this in /install/upgrade.php
	 */
	public function checkVersions() {
		$modules = model\Module::find()->all();

		/* @var $module model\Module */
		foreach ($modules as $module) {

			if (!$module->isAvailable()) {
				//echo "Skipping module " . $module->name . " because it's not available.\n";
				continue;
			}
			
			$updatesFile = $this->getUpdatesFile($module);
			if(!$updatesFile) {
				continue;
			}
			
			$updates = array();
			require($updatesFile);			

			//put the updates in an extra array dimension so we know to which module
			//they belong too.
			$all = [];
			foreach ($updates as $updatequeries) {
				$all = array_merge($all, $updatequeries);
			}
			
			echo ($module->package ?? "legacy") . "/" . $module->name .': ' . $module->version . '/' .count($all);
			
			$next = $module->version + 1;
			if(isset($all[$next])) {
				echo ". Next: ".str_replace("\n", "\n\t\t", $all[$next]) ."\n";
			}
			
			echo "\n";
		}
	}
	
	private function getUpdatesFile(model\Module $module) {
		if ($module->package == null) {
			$root = go()->getEnvironment()->getInstallFolder();
			//old not refactored yet
			$file = $root->getFile('modules/' . $module->name . '/install/updates.php');
			if (!$file->exists()) {
				$file = $root->getFile('modules/' . $module->name . '/install/updates.inc.php');
			}
		} else {
			$file = $module->module()->getFolder()->getFile('install/updates.php');
		}	

		if (!$file->exists()) {
			return false;
		}
		
		return $file;
	}

	/**
	 * @throws Exception
	 */
	private function upgradeModules() {
		$u = [];

		$modules = model\Module::find(['id', 'name', 'package', 'version', 'enabled'])->all();

		$modulesById = [];
		/* @var $module model\Module */
		foreach ($modules as $module) {

			if (!$module->isAvailable()) {
				//echo "Skipping module " . $module->name . " because it's not available.\n";
				continue;
			}

			$modulesById[$module->id] = $module;

			$updatesFile = $this->getUpdatesFile($module);
			if (!$updatesFile) {
				continue;
			}

			$updates = array();
			require($updatesFile);


			//put the updates in an extra array dimension so we know to which module
			//they belong too.
			$count = 0;
			foreach ($updates as $timestamp => $updatequeries) {
				//somehow this doesn't always match on some installations with Ioncube !?
				if (go()->getDebugger()->enabled && !preg_match("/^[0-9]{12}$/", $timestamp)) {
					throw new Exception("Invalid timestamp '$timestamp' in file '$updatesFile'");
				}
				$u["$timestamp"][$module->id] = $updatequeries;
				$count += count($updatequeries);
			}

			if (go()->getDebugger()->enabled && $count < $module->version) {
				$modStr = '[' . ($module->package ?? "legacy") . '/' . $module->name . '] ';
				throw new Exception("Fewer queries than version for module " . $modStr . " " . $count . ' < ' . $module->version);
			}
		}

		ksort($u);

		$counts = array();

		$aModuleWasUpgradedToNewBackend = false;
		
		foreach ($u as $updateQuerySet) {

			foreach ($updateQuerySet as $moduleId => $queries) {

				//echo "Getting updates for ".$module."\n";
				$module = $modulesById[$moduleId];
				$modStr = '[' . ($module->package ?? "legacy") .'/'. $module->name .'] ';

				if (!is_array($queries)) {
					exit("Invalid queries in module: " . $module->name);
				}

				if (!isset($counts[$moduleId])) {
					$counts[$moduleId] = 0;
				}

				foreach ($queries as $query) {
					$counts[$moduleId] ++;
					if ($counts[$moduleId] <= $module->version) {
						continue;
					}

					if (is_callable($query)) {
						
						//upgrades may have modified tables so rebuild model and table cache
						go()->getDatabase()->clearCache();
						go()->getCache()->flush(true, false);
										
						echo $modStr . "Running callable function\n";
						call_user_func($query);
					} else if (substr($query, 0, 7) == 'script:') {
						
						//upgrades may have modified tables so rebuild model and table cache
						go()->getDatabase()->clearCache();
						go()->getCache()->flush(true, false);
						
						$root = go()->getEnvironment()->getInstallFolder();
						$updateScript = $root->getFile('modules/' . $module->name . '/install/updatescripts/' . substr($query, 7));
						
						if (!$updateScript->exists()) {	
							die($updateScript . ' not found!');
						}

						//if(!$quiet)
						echo $modStr . 'Running ' . $updateScript . "\n";
						call_user_func(function() use ($updateScript) {
							require_once($updateScript);
						});
					} else {
						echo $modStr . 'Executing query: ' . $query . "\n";
						flush();
						try {
							if (!empty($query))
								go()->getDbConnection()->query($query);
						} catch (DbException $e) {

							if (
								$e->getPrevious()->getCode() == '23000' ||
								$e->getPrevious()->getCode() == '42S21' || //duplicate col
								$e->getPrevious()->getCode() == '42S01' || //table exists
								$e->getPrevious()->getCode() == '42S02' || //table doesn't exist
								$e->getPrevious()->getCode() == '42S22' || //col not found
								strstr($e->getPrevious()->getMessage(), 'errno: 121 ') || // (errno: 121 "Duplicate key on write or update")
								strstr($e->getPrevious()->getMessage(), ' 1826 ') || //HY000: SQLSTATE[HY000]: General error: 1826 Duplicate foreign key constraint
								strstr($e->getPrevious()->getMessage(), ' 1091 ')  || //42000: SQLSTATE[42000]: Syntax error or access violation: 1091 Can't DROP 'type'; check that column/key exists
								strstr($e->getPrevious()->getMessage(), ' 1022 ')  || //Integrity constraint violation: 1022 Can't write; duplicate key in table '#sql-509_19b'/
								strstr($e->getPrevious()->getMessage(), ' 1061 ') ||  //  SQLSTATE[42000]: Syntax error or access violation: 1061 Duplicate key name
								strstr($e->getPrevious()->getMessage(), ' 1068 ') //  1068 Multiple primary key defined
								) {

								//duplicate and drop errors. Ignore those on updates.
								echo "IGNORE: " . $e->getPrevious()->getMessage() ."\n";

							} else {

								$msg = $e->getPrevious()->getCode() . ': '.$e->getPrevious()->getMessage() . "\n".
								  "Query: " . $query . "\n".
								  "Package: " . ($module->package ?? "legacy") . "\n".
								  "Module: " . $module->name . "\n".
								  "Module installed version: " . $module->version . "\n".
								  "Module source version: " . $counts[$moduleId] . "\n".
									"ABORTING: Please contact support";

								throw new Exception($msg);
							}
						}
					}

					flush();

					echo ($module->package ?? "legacy") . "/" . $module->name . ' updated from ' . $module->version . ' to ' . $counts[$moduleId] . "\n";


					//$moduleModel = GO\Base\Model\Module::model()->findByName($module);
					//refetch module to see if package was updated
					if (!$module->package) {
						$module = model\Module::findById($moduleId, ['id', 'name', 'package', 'version', 'enabled']);
						$newBackendUpgrade = $module->package != null;
						if ($newBackendUpgrade) {
							$module->version = $counts[$moduleId] = 0;
							$aModuleWasUpgradedToNewBackend = true;
							
						} else {
							$module->version = $counts[$moduleId];
						}
					} else {
						$module->version = $counts[$moduleId];
					}

					//exit();

					if (!$module->save()) {
						throw new Exception("Failed to save module");
					}
					if($aModuleWasUpgradedToNewBackend) {
						return false;
					}
				}
			}
		}

		return true;//!$aModuleWasUpgradedToNewBackend;
	}

//	private function setDefaultCollation() {
//		$sql = "ALTER DATABASE `".go()->getConfig()['db_name']."` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci";
//		go()->getDbConnection()->exec($sql);
//	}

	public static function fixCollations() {
		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);
		$stmt = go()->getDbConnection()->query("SHOW TABLE STATUS");	
		
		foreach($stmt as $record){

			if(!isset($record['Engine'])) {
				//Skip views.
				continue;
			}
			
			if($record['Row_format'] != 'Dynamic' || $record['Engine'] != 'InnoDB' && $record["Name"] != 'fs_filesearch' && $record["Name"] != 'cms_files') {
				echo "Converting ". $record["Name"] . " to InnoDB and row format = Dynamic\n";
				flush();
				$sql = "ALTER TABLE `".$record["Name"]."` ENGINE=InnoDB, ROW_FORMAT=Dynamic;";
				go()->getDbConnection()->query($sql);	
			}
			
			if($record["Collation"] != "utf8mb4_unicode_ci" ) {
				echo "Converting ". $record["Name"] . " to utf8mb4\n";
				flush();

				if($record['Name'] == 'fs_files') {
					go()->getDbConnection()->exec("ALTER TABLE `fs_files` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;");
					go()->getDbConnection()->query("ALTER TABLE `fs_files` CHANGE `name` `name` VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;");
					go()->getDbConnection()->query("ALTER TABLE `fs_files` CHANGE `comment` `comment` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL;");
					go()->getDbConnection()->query("ALTER TABLE `fs_files` CHANGE `extension` `extension` VARCHAR(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL;");
					go()->getDbConnection()->query("ALTER TABLE `fs_files` CHANGE `random_code` `random_code` CHAR(11) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL;");

					continue;
				}

				if($record['Name'] == 'fs_folders') {
					go()->getDbConnection()->exec("ALTER TABLE `fs_folders` DEFAULT CHARSET=utf8mb4 COLLATE utf8mb4_unicode_ci;");					
					go()->getDbConnection()->query("ALTER TABLE `fs_folders` CHANGE `name` `name` VARCHAR(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL;");
					go()->getDbConnection()->query("ALTER TABLE `fs_folders` CHANGE `comment` `comment` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL;");
					go()->getDbConnection()->query("ALTER TABLE `fs_folders` CHANGE `cm_state` `cm_state` TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL;");
					
					continue;
				}
				
				if($record['Name'] === 'em_links') {
					go()->getDbConnection()->query("ALTER TABLE `em_links` DROP INDEX `uid`");
				}			
				$sql = "ALTER TABLE `".$record["Name"]."` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;";
				go()->getDbConnection()->query($sql);	
				
				if($record['Name'] === 'em_links') {
					go()->getDbConnection()->query("ALTER TABLE `em_links` CHANGE `uid` `uid` VARCHAR(350) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '';");
					go()->getDbConnection()->query("ALTER TABLE `em_links` ADD INDEX(`uid`);");
				}
			}	
		}
		if($oldFKchecks) {
			go()->getDbConnection()->foreignKeyChecks(true);
		}
	}

}
