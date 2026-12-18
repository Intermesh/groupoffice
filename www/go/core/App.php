<?php

namespace go\core {

	use Exception;
	use Faker\Generator;
	use GO\Base\Observable;
	use GO;
	use go\core\auth\State as AuthState;
	use go\core\cache\CacheInterface;
	use go\core\db\Connection;
	use go\core\db\Database;
	use go\core\db\DbException;
	use go\core\event\EventEmitterTrait;
	use go\core\event\Listeners;
	use go\core\fs\Blob;
	use go\core\fs\Folder;
	use go\core\http\PostResponseProcessor;
	use go\core\jmap\Capabilities;
	use go\core\mail\Mailer;
	use go\core\model\Group;
	use go\core\model\Module as ModuleModel;
	use go\core\orm\Entity;
	use go\core\orm\EntityType;
	use go\core\orm\exception\SaveException;
	use go\core\orm\SearchableTrait;
	use go\core\util\ArrayObject;
	use go\core\util\ClassFinder;
	use go\core\webclient\Extjs3;
	use go\core\model\User;
	use go\core\model\Settings;
	use InvalidArgumentException;
	use Throwable;
	use const GO_CONFIG_FILE;

	/**
	 * Application class.
	 * 
	 * A singleton instance that can be accessed from anywhere in the framework with:
	 * 
	 * ```
	 * App::get()
	 * ```
	 * 
	 * 
	 * 
	 */
	class App extends Module {
		
		//use SingletonTrait;

		use EventEmitterTrait;


		private $eventsEnabled = true;

		/**
		 * @throws Exception
		 */
		public function rebuildSearch()
		{
			$classFinder = new ClassFinder();
			$entities = $classFinder->findByTrait(SearchableTrait::class);

			foreach ($entities as $cls) {
				$cls::rebuildSearchForEntity();
				echo "\nDone\n\n";
			}
		}

		/**
		 * Disable events
		 *
		 * @return bool Old state
		 */
		public function disableEvents() : bool {
			$old = $this->eventsEnabled;
			$this->eventsEnabled = false;
			return $old;
		}

		/**
		 * Enable events
		 *
		 * @return bool Old state
		 */
		public function enableEvents(): bool {
			$old = $this->eventsEnabled;
			$this->eventsEnabled = true;
			return $old;
		}

		/**
		 * Check if events are enabled
		 *
		 * @return bool
		 */
		public function eventsEnabled() : bool {
			return $this->eventsEnabled;
		}

		/**
		 * Fires when the index page loads for the web client.
		 */
		const EVENT_INDEX = 'index';

		/**
		 * Fires when the application is loaded in the <head></head> section of the webclient.
		 * Can also be used to adjust the Content Security Policy
		 */
		const EVENT_HEAD = 'head';

		/**
		 * Fires after all scripts have been loaded
		 */
		const EVENT_SCRIPTS = 'scripts';

		/**
		 * Fires when a user mailer is requested.
		 *
		 * @param $mailer array{mailer}
		 */
		const EVENT_USER_MAILER = 'usermailer';

		/**
		 *
		 * @var Connection
		 */
		private $dbConnection;

		/**
		 *
		 * @var ErrorHandler 
		 */
		private $errorHandler;

		/**
		 * @var Mailer
		 */
		private $mailer;

		/**
		 *
		 * @var CacheInterface 
		 */
		private $cache;
		
		private $version;

    private $systemTimeZone;

		protected function __construct() {
			parent::__construct();

      $this->systemTimeZone = date_default_timezone_get();
			date_default_timezone_set("UTC");

			mb_internal_encoding("UTF-8");
			mb_regex_encoding("UTF-8");

			$this->errorHandler = new ErrorHandler();
			$this->initCompatibility();

			//more code to initialize at the bottom of this file as it depends on this class being constructed
		}

    /**
     * Get the PHP system timezone.
     *
     * The API works with UTC dates.
     *
     * @return string
     */
    public function getSystemTimeZone() : string {
        return $this->systemTimeZone;
    }

		/**
		 * Capabilities of core module
		 * @see SystemSettingsModuleGrid.js this array is duplicated because client doens't know core module
		 * @noinspection PhpUnused
		 */
		protected function rights(): array
		{
			return [
				'mayChangeUsers',
				'mayChangeGroups',
				'mayChangeCustomFields'
			];
		}

		public function getCapabilities(model\Module $module): array
		{
			$capabilities = parent::getCapabilities($module);
			$capabilities['urn:ietf:params:jmap:core'] = Capabilities::get();
			// RFC 9425: an empty object
			$capabilities['urn:ietf:params:jmap:quota'] = new \stdClass();
			// RFC 9670: Principal/get and Principal/query, an empty object here and currentUserPrincipalId in the account
			$capabilities['urn:ietf:params:jmap:principals'] = new \stdClass();
			return $capabilities;
		}

		/**
		 * Required for app being a go\core extend
		 * 
		 * @return string
		 */
		public function getAuthor(): string
		{
			return "Intermesh BV";
		}

		/**
		 * Required for app being a go\core extend
		 * 
		 * @return string
		 */
		public static function getName(): string
		{
			return "core";
		}

		/**
		 * Required for app being a go\core extend
		 * 
		 * @return string
		 */
		public static function getPackage(): string
		{
			return "core";
		}

		/**
		 * Get version number
		 * 
		 * @return string eg. 6.4.1
		 */
		public function getVersion(): string
		{
			if(!isset($this->version)) {
				/** @noinspection PhpIncludeInspection */
				$this->version = require(Environment::get()->getInstallFolder()->getPath() . '/version.php');
			}
			return $this->version;
		}

		/**
		 * Major version
		 * 
		 * @return string eg. 6.4
		 */
		public function getMajorVersion(): string
		{
			
			return substr($this->getVersion(), 0, strrpos($this->getVersion(), '.') );
		}

		private function initCompatibility() {

			/** @noinspection PhpIncludeInspection */
			require(Environment::get()->getInstallPath() . "/go/GO.php");
			spl_autoload_register(array('GO', 'autoload'));
		}

		/**
		 * The mail object
		 * ```
		 * $message = App::getMailer()->compose();
		 * $message->setTo()->setFrom()->setBody()->send();
		 * ```
		 * @param string|null $fromEmail If given it will attempt to find an account that matches this sender e-mail. If
		 * 	not found it will use the system mailer with the system from address and this address as Reply-To header.
		 * @param string|null $fromName The from name to use in combination with the $fromEmail
		 *
		 * @return Mailer
		 */
		public function getMailer(string|null $fromEmail = null, string|null $fromName = null): Mailer
		{
			if(!isset($fromEmail)) {
				return new Mailer();
			} else {
				$mailer = App::fireEvent(self::EVENT_USER_MAILER, $fromEmail);
				if($mailer instanceof Mailer) {
					$mailer->fromEmail = $fromEmail;
					$mailer->fromName = $fromName;
					return $mailer;
				} else {
					$mailer = new Mailer();
					$mailer->fromEmail = go()->getSettings()->systemEmail;
					$mailer->fromName = $fromName;
					$mailer->replyTo = $fromEmail;
					return $mailer;
				}
			}
		}

		/**
		 * Get the installer object
		 * 
		 * @return Installer
		 */
		public function getInstaller(): Installer
		{
			if (!isset($this->installer)) {
				$this->installer = new Installer();
			}
			return $this->installer;
		}

		/**
		 * Get the data folder
		 *
		 * @return Folder
		 * @throws Exception
		 */
		public function getDataFolder(): Folder
		{
			return new Folder($this->getConfig()['file_storage_path']);
		}

		/**
		 * @var int
		 */
		private $storageQuota;

		/**
		 * Get total space of the data folder in bytes
		 *
		 * @return float
		 */
		public function getStorageQuota(): float
		{
			if(!isset($this->storageQuota)) {
				$this->storageQuota = $this->getConfig()['quota'];
				if(empty($this->storageQuota)) {
					try {
						$this->storageQuota = disk_total_space($this->getConfig()['file_storage_path']);
					}
					catch(Exception $e) {
						go()->warn("Could not determine total disk space: ". $e->getMessage());
						$this->storageQuota = 0;
					}
				}
			}
			
			return $this->storageQuota;
		}		

		private $storageFreeSpace;

		/**
		 * Get free space in bytes
		 *
		 * @return float
		 */
		public function getStorageFreeSpace(): float
		{
			if(!isset($this->storageFreeSpace)) {
				$quota = (int) $this->getConfig()['quota'];
				if(empty($quota)) {
					try {
						$this->storageFreeSpace = disk_free_space($this->getConfig()['file_storage_path']);
					}
					catch(Exception $e) {
						go()->warn("Could not determine free disk space: ". $e->getMessage());
						$this->storageFreeSpace = 0;
					}
				} else
				{
					$usage = go()->getSettings()->fileStorageUsage;
					$this->storageFreeSpace = $quota - $usage;
				}
			}

			return $this->storageFreeSpace;
		}

		/**
		 * Get the temporary files folder
		 *
		 * @return Folder
		 * @throws InvalidArgumentException
		 */
		public function getTmpFolder(): Folder
		{
			return new Folder($this->getConfig()['tmpdir']);
		}

		private $config;
		
		/**
		 * Load configuration
		 * 
		 * ```
		 * "general" => [
		 * 	  "dataPath" => "/foo/bar"
		 * 	],
		 * 
		 * "db" => [
		 * 	  "dsn" => 'mysql:host=localhost;dbname=groupoffice,
		 * 	  "username" => "user",
		 * 	  "password" => "secret"
		 *   ]
		 * "limits" => [
		 * 		"maxUsers" => 0,
		 * 		"storageQuota" => 0,
		 * 		"allowedModules" => ""
		 * 	 ]
		 * ]
		 * 
		 * ```
		 * 
		 * @param array $config
		 * @return $this;
		 */
		public function setConfig(array $config): App
		{
			$this->config = $config;
			
			return $this;
		}
		
		private function getGlobalConfig(): array
		{
			try {
				$globalConfigFile = '/etc/groupoffice/globalconfig.inc.php';
				if (file_exists($globalConfigFile)) {
					require($globalConfigFile);
				}
			}catch(Exception $e) {
				//openbasedir might complain here. Ignore.
				
			}
			
			return $config ?? [];
		}

		/**
		 * @throws Throwable
		 */
		private function getInstanceConfig(): array
		{
			$configFile = $this->findConfigFile();
			if(!$configFile) {
				return [];
			}

			require($configFile);

			if(!isset($config)) {
				$config = [];
			}
			$config['configPath'] = $configFile;

			return $config;
		}


    /**
     * Get the configuration data from config.php and globalconfig.inc.php
     *
     * @return array
     */
		public function getConfig(): array
		{

			if (isset($this->config)) {
				return $this->config;
			}

			//defaults
			$config = new ArrayObject([
				"frameAncestors" => "",
				// IP addresses or CIDR ranges of reverse proxies / load balancers that set "X-Forwarded-For"
				"trustedProxies" => [],
				"wopiAllowInternal" => false, // Allow WOPI service URLs that resolve to private/loopback addresses
				"davclientAllowInternal" => false, // Allow DAV client accounts on servers that resolve to private/loopback addresses
				"searchMaxExecutionTime" => 10, // Seconds after which the database aborts a global search or links query. 0 for no limit.
				"passwordHashCost" => null, // bcrypt cost of user passwords, OAuth client secrets and remember me tokens. Null uses the PHP default. Only lower it for tests.
				"theme" => "Paper",
				"file_storage_path" => '/var/lib/groupoffice',
				"tmpdir" => sys_get_temp_dir() . '/groupoffice',
				"debug" => false,
				"debugEmail" => false,
				"mailerDebugLevel" => 0,
				"servermanager" => false,
				"sseEnabled" => true,
				"ssePushSpread" => 5,
				"max_users" => 0,
				'quota' => 0,
				"allowed_modules" => "",
				"product_name" => "GroupOffice",
				"lockWithFlock" => false,
				"checkForUpdates" => true,
				"coreImap" => false, // E-mail accounts connect with GO\Base\Mail\CoreImap, the IMAP client on top of go\core\imap. Accounts with other logins than a password, Google or Microsoft OAuth2 keep the old client.

				"db_host" => "localhost",
				"db_port" => 3306,
				"db_name" => "groupoffice",
				"db_user" => "groupoffice",
				"db_pass" => ""
			]);

			$config->mergeRecursive($this->getGlobalConfig());
			$config->mergeRecursive($this->getInstanceConfig());


			if(!isset($config['cache'])) {
				if(cache\Apcu::isSupported()) {
					$config['cache'] = cache\Apcu::class;
				} else
				{
					$config['cache'] = cache\Disk::class;
				}
			}

			if(!isset($config['debug_log'])) {
				$config['debug_log'] = true;
			}

			$this->config = $config->getArray();

			$this->initTCPDF();

			return $this->config;
		}

		/**
		 * The TCPDF cache path must be set before autoloading it from vendor.
		 * @noinspection PhpUnused
		 */
		private function initTCPDF() {

			define("K_PATH_CACHE", $this->config['tmpdir'] . "/");

//			define("K_PATH_FONTS",go()->getDataFolder()->getFolder("tcpdf/fonts")->getPath() . "/");
		}

		/**
		 * Creates new DB
		 * @return Connection
		 */
		private function createDbConnection() : Connection{
			$config = $this->getConfig();
			$dsn = $this->createDsn($config['db_name']);
			return new Connection(
				$dsn, $config['db_user'], $config['db_pass']
			);
		}

		/**
		 * Create PDO database DSN string
		 *
		 * @param string|null $dbName
		 * @param array|null $config
		 * @return string
		 */
		public function createDsn(string|null $dbName = null, array|null $config = null): string {

			if(!isset($config)) {
				$config = $this->getConfig();
			}

			$dsn = 'mysql:';

			if(!empty($config['db_socket'])) {
				$dsn .= 'unix_socket=' . $config['db_socket'];
			} else{
				$dsn .= 'host=' . ($config['db_host'] ?? "localhost");

				if(isset($config['db_port'])) {
					$dsn .= ';port=' . $config['db_port'];
				}
			}

			if(isset($dbName)) {
				$dsn .= ';dbname=' . $dbName;
			}

			$dsn .= ';charset=utf8mb4';

			return $dsn;
		}

		/**
		 * Get the database connection
		 *
		 * @return Connection
		 */
		public function getDbConnection(): Connection
		{
			if (!isset($this->dbConnection)) {
				$this->dbConnection = $this->createDbConnection();
			}
			return $this->dbConnection;
		}

		public function isInstalled(bool $andEnabled = true): bool
		{
			try {
				return go()->getDatabase()->hasTable('core_module');
			} catch(DbException $e) {

				go()->debug("Check isInstalled failed with : " . $e->getMessage());

				$pdoMessage = $e->getPrevious()->getMessage();
				if(strpos($pdoMessage, '1049') !== false || strpos($pdoMessage,  '1146') !== false) {
					// database does not exists or table does not exist

					return false;
				}
				throw $e;
			}
		}

		/**
		 *
		 * @var Database
		 */
		private $database;

		/**
		 * Get the database object
		 * 
		 * @return Database
		 */
		public function getDatabase(): Database
		{
			if (!isset($this->database)) {
				$this->database = new Database();
			}

			return $this->database;
		}

		/**
		 *
		 * @var Installer
		 */
		private $installer;

		/**
		 * Get a simple key value caching object
		 *
		 * @return CacheInterface
		 */
		public function getCache(): CacheInterface
		{
			if (!isset($this->cache)) {				
				$cls = $this->getConfig()['cache'];
				$this->cache = new $cls;
			}
			return $this->cache;
		}


		/**
		 * Get a module
		 *
		 * return the module if it's installed and available.
		 *
		 * @param ?string $package Set to null for legacy modules
		 * @param string $name
		 * @return ModuleModel | false
		 * @throws Exception
		 */
		public function getModule(?string $package, string $name)
		{
			$cacheKey = 'getModule-' . $package .'-'.$name;

			$model = go()->getCache()->get($cacheKey);

			if(isset($model)) {
				return $model;
			}

			$model = ModuleModel::find()->where(['package' => $package == "legacy" ? null : $package, 'name' => $name, 'enabled' => true])->single();
			if(!$model || !$model->isAvailable()) {
				$model = false;
			}

			go()->getCache()->set($cacheKey, $model);
			
			return $model;
		}
		
		/**
		 * Set the cache provider
		 * 
		 * @param CacheInterface $cache
		 * @return $this
		 */
		public function setCache(CacheInterface $cache): App
		{
			$this->cache = $cache;
			
			return $this;
		}
		
		private $rebuildCacheOnDestruct = false;

		/**
		 * Destroys all cache and re-initializes event listeners and sync state.
		 *
		 * @param boolean $onDestruct
		 * @noinspection PhpDocMissingThrowsInspection
		 */
		public function rebuildCache(bool $onDestruct = false): void
		{
			
			if($onDestruct) {				
				$this->rebuildCacheOnDestruct = $onDestruct;
				return;
			}

			$this->rebuildCacheOnDestruct = false;

			$this->clearCache();

			Observable::cacheListeners();

			Listeners::get()->init();

			EntityType::resetAllSyncState();

			go()->getSettings()->cacheClearedAt = time();
			/** @noinspection PhpUnhandledExceptionInspection */
			go()->getSettings()->save();
			
		}

		/**
		 * Clears all caches
		 *
		 * @return void
		 */
		public function clearCache() {
			App::get()->getCache()->flush( false);
			go()->getDatabase()->clearCache();
			Settings::flushCache();
			Entity::clearCache();
			GO::clearCache();
			Listeners::get()->clear();
			Observable::$listeners = [];
			$webclient = Extjs3::get();
			$webclient->flushCache();
		}
		
		public function __destruct() {

			try {
				PostResponseProcessor::get()->runTasks();

				EntityType::push();

				if ($this->rebuildCacheOnDestruct) {
					$this->rebuildCache();
				}
			} catch(Exception $e) {
				ErrorHandler::logException($e, "Error occurred in App destructor");
			}
		}

		/**
		 * @var Debugger
		 */

		private $debugger;

		/**
		 * Get a simple key value caching object
		 * 
		 * @return Debugger
		 */
		public function getDebugger(): Debugger
		{
			if (!isset($this->debugger)) {
				$this->debugger = new Debugger();
			}

			return $this->debugger;
		}

		/**
		 * Add debug output
		 * 
		 * {@see Debugger::debug()}
		 * 
		 * @todo calls that happen in jsonSerialize() are never sent to output
		 * 
		 * @param string|callable|array|object $msg
		 */
		public function debug($msg, $traceBackSteps = 0) {
			$this->getDebugger()->log($msg, $traceBackSteps );
		}
		
		public function log($msg, $traceBackSteps = 0) {
			$this->getDebugger()->log($msg, $traceBackSteps );
		}
		
		public function warn($msg, $traceBackSteps = 0) {
			$this->getDebugger()->warn($msg, $traceBackSteps );
		}
		
		public function error($msg, $traceBackSteps = 0) {
			$this->getDebugger()->error($msg, $traceBackSteps );
		}
		
		public function info($msg, $traceBackSteps = 0) {
			$this->getDebugger()->info($msg, $traceBackSteps);
		}

		private $authState;

		/**
		 * Set the authentication state
		 * 
		 * @param AuthState $authState
		 * @return $this
		 */
		public function setAuthState(AuthState $authState): App
		{
			$this->authState = $authState;
			
			return $this;
		}

		/**
		 * Get the authentication handler
		 * 
		 * @return ?AuthState
		 */
		public function getAuthState(): ?AuthState
		{
			return $this->authState;
		}
		
		/**
		 * Get the server environment
		 * 
		 * @return Environment
		 */
		public function getEnvironment(): Environment
		{
			return Environment::get();
		}

		/**
		 * Get the authenticated user ID
		 * 
		 * If you need to get the full user use:
		 * 
		 * ```
		 * go()->getAuthState()->getUser();
		 * ```
		 * @return ?string
		 */
		public function getUserId(): ?string
		{
			if ($this->getAuthState() instanceof AuthState) {
				return $this->authState->getUserId();
			}
			return null;
		}

        /**
         * @return \go\core\model\Settings
         */
		public function getSettings()
		{
			return Settings::get();
		}

		/**
		 * Translates a language variable name into the local language.
		 * 
		 * @param string $str String to translate
		 * @param string|null $package The module package name. Defaults to {@see Language::$defaultPackage}
		 * @param string|null $module Name of the module. Defaults to {@see Language::$defaultModule}
		 */
		public function t(string $str, string|null $package = null, string|null $module = null) {
			return $this->getLanguage()->t($str, $package, $module);
		}
		
		private Language $language;
		
		/**
		 * 
		 * @return Language
		 */
		public function getLanguage(): Language
		{
			if(!isset($this->language)) {
				$this->language = new Language();
			}
			
			return $this->language;
		}

		/**
		 * Find the config.php file location.
		 * 
		 * It will search for:
		 * 
		 * - 'GO_CONFIG_FILE' constant or environment variable ($_SERVER['GO_CONFIG_FILE']).
		 * - /etc/groupoffice/multi_instance/<HOSTNAME>/config.php
		 * - <GROUPOFFICEDIR>/config.php
		 * - /etc/groupoffice/config.php
		 * 
		 * @param string $name
		 * @return boolean|string
		 */
		public static function findConfigFile(string $name = 'config.php') {
			
			if(defined("GO_CONFIG_FILE")) {
				return GO_CONFIG_FILE;
			}
			
			//environment variable
			if(isset($_SERVER['GO_CONFIG_FILE'])) {
				return $_SERVER['GO_CONFIG_FILE'];
			}

			if (!empty($_SERVER['HTTP_HOST'])) {
				$domain = explode(':', $_SERVER['HTTP_HOST'])[0];

				//hack for wopi subdomain
				$domain = str_replace('.wopi.', '.', $domain);

				$root = '/etc/groupoffice/multi_instance/';

				// make sure HTTP_HOST is not doing path traversal
				try {
					$workingFile = realpath($root . $domain . '/' . $name);
				}  catch(Exception $e) {
					//ignore open_basedir error
				}
				if($workingFile) {
					if (!str_starts_with($workingFile, $root)) {
						throw new Exception("Invalid config file location: " . $workingFile . ' => ' . $root);
					}

					return $workingFile;
				}

			}
			
			$workingFile = dirname(__DIR__, 2) . '/' . $name;
			try {
				if (file_exists($workingFile)) {
					return $workingFile;
				}
			}
			catch(Exception $e) {
				//ignore open_basedir error
			}

			$workingFile = '/etc/groupoffice/' . $name;
			try {
				if (file_exists($workingFile)) {
					return $workingFile;
				}
			}
			catch(Exception $e) {
				//ignore open_basedir error
			}
			
			return false;
		}
		


		/**
		 * Download method for module icons
		 *
		 * /api/download.php?blob=core/moduleIcon/community/addressbook
		 * @throws Exception
		 * @noinspection PhpUnused
		 */
		public function downloadModuleIcon($package, $name) {

			if($package == "legacy") {
				$file = go()->getEnvironment()->getInstallFolder()->getFile('modules/' . $name .'/themes/Default/images/'.$name.'.png');
				if(!$file->exists()) {
					$file = go()->getEnvironment()->getInstallFolder()->getFile('modules/' . $name .'/views/Extjs3/themes/Default/images/'.$name.'.png');
				}	

				if(!$file->exists()) {
					$file = go()->getEnvironment()->getInstallFolder()->getFile('modules/' . $name .'/themes/Default/'.$name.'.png');
				}	

				

			} else {
				$file = go()->getEnvironment()->getInstallFolder()->getFile('go/modules/' . $package . '/' . $name .'/icon.png');
				if(!$file->exists()) {
					$file = go()->getEnvironment()->getInstallFolder()->getFile('go/modules/' . $package . '/' . $name . '/icon.svg');
				}
			}

			if(!$file->exists()) {
				$file = go()->getEnvironment()->getInstallFolder()->getFile('views/Extjs3/themes/Paper/img/default-app-icon.svg');
				$file->output(true, true, ['Content-Disposition' => 'inline; filename="module.svg"']);
			} else {
				$file->output(true, true, ['Content-Disposition' => 'inline; filename="module.png"']);
			}

		}

		public function downloadModuleImg($package, $name) {
			$file = go()->getEnvironment()->getInstallFolder()->getFile('go/modules/community/calendar/calendar.png');
			$file->output(true, true, ['Content-Disposition' => 'inline; filename="module.svg"']);
		}


		/**
		 * Display's logo without authentication via /api/page.php/core/logo
		 *
		 * /api/page.php/core/logo/dark shows the logo for the dark theme, or the normal logo when there's none.
		 *
		 * @param string $theme "dark" for the logo of the dark theme
		 * @throws Exception
		 * @noinspection PhpUnused
		 */
		public function pageLogo(string $theme = "") {
			$settings = App::get()->getSettings();
			$blobId = $theme == "dark" && isset($settings->logoIdDark) ? $settings->logoIdDark : $settings->logoId;
			$blob = isset($blobId) ? Blob::findById($blobId) : null;

			if (!$blob) {
				echo "Not found";
				http_response_code(404);
				exit();
			}

			// the logo is only used as an image
			$blob->output(true, 'image');
		}


		/**
		 * @throws Exception
		 */
		public function demo(Generator $faker) {

			go()->getSettings()->passwordMinLength = 4;
			go()->getSettings()->title = \go\core\demo\Scenario::COMPANY;
			go()->getSettings()->save();
			\go\core\demo\Scenario::logoInDefaultEmailTemplate();

			// The team of the demo scenario. "demo" / "demo" is the login of the online demo.
			foreach(\go\core\demo\Scenario::team() as [$username, $displayName]) {
				if(User::find()->where('username', '=', $username)->single()) {
					continue;
				}
				echo ".";
				$user = new User();
				$user->username = $username;
				$user->displayName = $displayName;
				$user->email = $user->recoveryEmail = \go\core\demo\Scenario::email($username);
				$user->validatePasswordEnabled(false);
				$user->setPassword($username == 'demo' ? 'demo' : bin2hex(random_bytes(16)));

				if (!$user->save()) {
					throw new SaveException($user);
				}

				// Generates tasklists, notebooks etc.
				$user->toArray();
			}
		}

		public function checkDatabase()
		{
			echo "Setting core module permissions\n";

			$module = ModuleModel::findByName("core", "core");
			$module->permissions[Group::ID_EVERYONE] = (new model\Permission($module))
				->setRights(['mayRead' => true]);

			parent::checkDatabase();
		}


		private $optimizerSearchDepthSet = false;

		/**
		 * Used for global search queries to optimize execution plan
		 * Queries could hang in 'Statistics' state when inputing a large string resulting in many joins.
		 *
		 * Also see: https://mariadb.com/resources/blog/setting-optimizer-search-depth-in-mysql/
		 */
		public function setOptimizerSearchDepth() {

			if($this->optimizerSearchDepthSet) {
				return;
			}

			try {
				go()->getDbConnection()->exec("SET SESSION optimizer_search_depth=4;");

			} catch(Exception $e) {
				ErrorHandler::log("Could not set 'optimizer_search_depth' on mysql. Please configure manually. " . $e->getMessage());
			}

			$this->optimizerSearchDepthSet = true;
		}

		public function checkAcls()
		{
			//one legacy model that needs checking
			$stmt = GO\Base\Model\Template::model()->find(['ignoreAcl'=>true]);
			$stmt->callOnEach('checkAcl', true);

			parent::checkAcls();
		}


		/**
		 * Start session
		 *
		 * @return void
		 */
		public function sessionStart() {

			//without cookie_httponly the cookie can be accessed by malicious scripts
			//injected to the site and its value can be stolen. Any information stored in
			//session tokens may be stolen and used later for identity theft or
			//user impersonation.
			ini_set("session.cookie_httponly",1);

			//Avoid session id in url's to prevent session hijacking.
			ini_set('session.use_only_cookies',1);

			// Don't accept session ID's that weren't created by the server. Otherwise somebody could choose the ID of
			// another user's session.
			ini_set('session.use_strict_mode', 1);

			session_set_cookie_params([
				'httponly' => true,
				'samesite' => 'Lax'
			]);

			ini_set('session.cookie_secure', \go\core\http\Request::get()->isHttps());

			session_name('groupoffice');

			// prevents altering headers. This caused a security issue where the expires header would be different on lost
			// password requests when a valid email address was used.
			session_cache_limiter("");
			header('Cache-Control: no-cache, no-store, must-revalidate');
			header('Pragma: no-cache');
			header('Expires: 01-07-2003 12:00:00 GMT');
			session_start();
		}


	}


}

namespace {

	use go\core\App;
	/**
	 * @return go\core\App
	 */
	function go(): App
	{
		return App::get();
	}
	
}

