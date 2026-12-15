<?php
namespace go\core\cli\controller;

use Exception;
use go\core\Controller;
use go\core\db\Column;
use go\core\db\Utils;
use go\core\event\EventEmitterTrait;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\jmap\Entity;
use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\model\Acl;
use go\core\model\Alert;
use go\core\http\Client;
use go\core\model\Alert as CoreAlert;
use go\core\model\CronJobSchedule;
use go\core\model\Module;
use Faker;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\orm\exception\SaveException;
use go\core\util\Cli;
use go\core\util\Crypt;
use go\core\util\DateTime;
use go\core\util\JSON;
use go\core\util\Markdown;
use go\core\util\PdfRenderer;
use go\modules\business\license\model\License;
use go\modules\community\history\Module as HistoryModule;
use JsonException;
use function GO;

class System extends Controller {

	use EventEmitterTrait;

	const EVENT_CLEANUP = 'cleanup';
	/**
	 * @var File[]|\go\core\fs\Folder[]
	 */
	private $installSqls;

	protected function authenticate()
	{
		// no auth because on upgrade it might fail and it's not needed on CLI anyway
	}


	/**
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/addPDFFont --file=/root/Downloads/Lato/Lato-Regular.ttf
	 * @param string $file
	 * @return void
	 */
	public function addPDFFont($params) {

		$f = new File($params['file']);
		if(!$f->exists()) {
			throw new NotFound($f->getPath());
		}

		// convert TTF font to TCPDF format and store it on the fonts folder
		$result = PdfRenderer::addTTFFont($params['file']);


		var_dump($result);
	}


	/**
	 * @throws Exception
	 * @throws JsonException
	 */
	public function jmap() {
		stream_set_blocking(STDIN, 0);
		$data = stream_get_contents(STDIN);
		$requests = JSON::decode($data, true);

		Response::get()->jsonOptions = JSON_PRETTY_PRINT;

		$router = new Router();
		$router->run($requests);
	}

	/**
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/deleteGroup --id=29
	 */
	public function deleteGroup($params) {
		$json = <<<JSON
[
  [
    "Group/set", {
      "destroy": [{$params['id']}]
    },
    "call-1"
  ]
]
JSON;

		$requests = JSON::decode($json, true);

		Response::get()->jsonOptions = JSON_PRETTY_PRINT;

		$router = new Router();
		$router->run($requests);

	}

	/**
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/deleteUser --id=1
	 */
	public function deleteUser($params) {
		$json = <<<JSON
[
  [
    "User/set", {
      "destroy": [{$params['id']}]
    },
    "call-1"
  ]
]
JSON;

		$requests = JSON::decode($json, true);

		Response::get()->jsonOptions = JSON_PRETTY_PRINT;

		$router = new Router();
		$router->run($requests);
	}

	/**
	 * @throws NotFound
	 */
	public function resetSyncState($params) {
		if(!isset($params['entity'])) {
			EntityType::resetAllSyncState();
		} else{
			$et = EntityType::findByName($params['entity']);
			if(!$et) {
				throw new NotFound("Entity '{$params['entity']}' not found");
			}
			$et->resetSyncState();
		}

		echo "Reset done!\n";
	}

	/**
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/runCron --module=ldapauthenticator --package=community --name=Sync
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/runCron --module=contracts --package=business --name=CreateInvoices
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/runCron --module=core --package=core --name=GarbageCollection
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/runCron --module=calendar --package=community --name=ScanEmailForInvites
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/runCron --module=newsletters --package=business --name=Mailer
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/runCron --module=automation --package=business --name=AutomationCron
	 * @throws NotFound
	 */
	public function runCron($params) {

        $name = $params['name'];
        $module = $params['module'] ?? 'core';
		$package = $params['package'] ?? 'core';

		$mod = Module::findByName($package, $module);
		if(!$mod) {
			throw new NotFound("Module '$package/$module' not found");
		}

		$schedule = new CronJobSchedule();
		$schedule->moduleId =$mod->id;
		$schedule->name = $name;
		$schedule->expression = "* * * * *";
		$schedule->description = "Temporary CLI job " . uniqid();

		$cls = $schedule->getCronClass();

		try {
			$o = new $cls;
			$o->run($schedule);
		} finally {
			CronJobSchedule::delete($schedule->primaryKeyValues());
		}

	}

	/**
	 * docker compose exec --user www-data groupoffice-master php ./www/cli.php core/System/upgrade
	 * @throws Exception
	 */
	public function upgrade() {
//WHy was this needed? It made 6.5 upgrad fail.
//		Observable::cacheListeners();
//		Listeners::get()->init();

		go()->getInstaller()->isValidDb();
		go()->getDatabase()->clearCache();
		\GO::session()->runAsRoot();	
		date_default_timezone_set("UTC");
		go()->getInstaller()->upgrade();

		$this->clearCache();

		echo "Done!\n";
	}


	public function clearCache() {
		try {
			$http = new Client();
			$http->setOption(CURLOPT_SSL_VERIFYHOST, false);
			$http->setOption(CURLOPT_SSL_VERIFYPEER, false);

			$http->setHeader('X-GO-Cache-Token', Crypt::createInternalToken('clearcache'));
			$response = $http->get(go()->getSettings()->URL . '/install/clearcache.php');
			if($response['status'] != 200) {
				echo "Failed to clear cache. Please run: '" .go()->getSettings()->URL . "install/' in the browser.\n";
			} else{
				echo "Cache cleared via webserver\n";
			}
		} catch(Exception $e) {
			echo "Failed to clear cache. Please run: '" .go()->getSettings()->URL . "install/' in the browser.\n";
		}
	}


	/**
	 *  docker compose exec --user www-data groupoffice php ./www/cli.php core/System/cleanup
	 */
	public function cleanup() {

		echo "This script will delete unused data from your database.\n".
		 "Please confirm with 'y' that you have made a BACKUP and you wish to continue [y/N].\n";
		$confirm = trim(fgets(STDIN));     // Read the input
		if($confirm != "y") {
			echo "Aborted. $confirm\n";
			exit();
		}

		echo "Cleaning up....\n";
		Utils::runSQLFile(new File(__DIR__ . '/cleanup.sql'), true);

//		if(Module::isInstalled("legacy", "files")) {
//			$this->cleanupEmptyFolders();
//		}

		$this->cleanupAcls();

		$this->fireEvent(self::EVENT_CLEANUP);

		$this->reportUnknownTables();

	}

	private function cleanupEmptyFolders() {
		echo "Removing empty folders\n";
		$fc = new \GO\Files\Controller\FolderController();
		$fc->actionRemoveEmpty();
	}

	private function cleanupAcls() {
		echo "Cleaning up unused ACL's\n";
		CoreAlert::$enabled = false;

		// Speed things up.
		Entity::$trackChanges = false;

		\go\modules\community\history\Module::$enabled = false;
		Acl::delete(Acl::findStale());
		Acl::$lastDeleteStmt->rowCount();


		echo "Delete " . Acl::$lastDeleteStmt->rowCount() ." unused ACL's\n";

	}

	private function reportUnknownTables(){
		$unknown = $this->findUnknownTables();

		if(count($unknown)) {
			echo "Some unknown tables where found. Please consider removing these:\n\n";

			foreach ($unknown as $table) {
				echo "DROP TABLE `" . $table->getName() . "`;\n";
			}

			echo "\n\n---\n\n";
		}
	}

	/**
	 * Finds tables not present in any of the install.sql files.
	 *
	 * @return array
	 */
	private function findUnknownTables() {
		$sqls = go()->getEnvironment()->getInstallFolder()->find('/.*\.sql/', false, true);
		$installSql = "";
		foreach($sqls as $s) {
			$installSql .= $s->getContents() ."\n\n";
		}
		$unknown = [];

		foreach(go()->getDatabase()->getTables() as $table) {
			//Custom fields create tables for multiselect
			if(strstr($table->getName(), 'core_customfields_multiselect') === false && strstr($installSql, $table->getName()) === false) {
				$unknown[] = $table;
			}
		}

		return $unknown;
	}

	public function checkLicense() {
		$key = go()->getSettings()->license;

		if(empty($key)) {
			echo "No license key installed\n";
		}

		echo "Key: " . $key ."\n\n";

		$data = License::getLicenseData();

		print_r($data);

		echo "----\n";
	}


	public function setLicense($params) {
		if(!isset($params['key'])) {
			throw new \InvalidArgumentException("Parameter 'key' is required");
		}

		go()->getSettings()->license = $params['key'];
		go()->getSettings()->save();

		$this->checkLicense();
	}


	/**
	 * Installs GroupOffice in the empty database of the config file, like the web installer does.
	 *
	 * Without --adminPassword the administrator gets a random password that isn't shown. Set one later with
	 * core/System/setPassword. With --license the licensed modules are installed too.
	 *
	 * @param array $params adminEmail, adminUsername (admin), adminPassword, language (en), license, url
	 * @return void
	 * @throws Exception
	 * @example
	 * ```
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/install --adminEmail=admin@example.com --url=https://groupoffice.example.com
	 *
	 * php cli.php core/System/install -c=/etc/groupoffice/multi_instance/demo.example.com/config.php --adminEmail=admin@example.com --license=<key>
	 * ```
	 */
	public function install(array $params): void
	{
		$params = $this->checkParams($params, ['adminEmail', 'adminUsername' => 'admin', 'adminPassword' => null, 'language' => 'en', 'license' => null, 'url' => null]);

		if (go()->isInstalled()) {
			throw new Exception("GroupOffice is already installed in database '" . go()->getDatabase()->getName() . "'");
		}

		if (!preg_match(User::USERNAME_REGEX, $params['adminUsername'])) {
			throw new \InvalidArgumentException("Invalid characters in --adminUsername");
		}

		if (!\go\core\mail\Util::validateEmail($params['adminEmail'])) {
			throw new \InvalidArgumentException("Invalid e-mail address in --adminEmail");
		}

		// The license classes are encoded and can't be loaded without the loader. See Module::isLicensed().
		if (isset($params['license']) && !go()->getEnvironment()->hasIoncube()) {
			throw new Exception("--license needs the SourceGuardian loader");
		}

		// The CLI acts as the administrator, who doesn't exist yet. Like install/install.php.
		go()->setAuthState(new \go\core\auth\TemporaryState());

		$installer = go()->getInstaller();
		$installer->install([
			'displayName' => "System Administrator",
			'username' => $params['adminUsername'],
			'password' => $params['adminPassword'] ?? bin2hex(random_bytes(16)),
			'email' => $params['adminEmail'],
			'language' => $params['language']
		]);
		$installer->installLegacy();

		if (isset($params['url'])) {
			go()->getSettings()->URL = rtrim($params['url'], '/');
		}

		if (isset($params['license'])) {
			go()->getSettings()->license = $params['license'];
		}
		go()->getSettings()->save();

		if (isset($params['license'])) {
			if (!License::validate(License::getLicenseData(), true)) {
				throw new Exception("Invalid license: " . License::$validationError);
			}
			License::installModules();
		}

		go()->rebuildCache();

		echo "GroupOffice is installed in database '" . go()->getDatabase()->getName() . "'\n";
	}

	/**
	 * Generates demo data
	 *
	 * @return void
	 * @throws Forbidden
	 * @example
	 * ```
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/demo
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/demo --package=business --module=catalog
	 * ```
	 */
	public function demo($params = []) {

		$faker = Faker\Factory::create();

		Entity::$trackChanges = false;
		HistoryModule::$enabled = false;
		Alert::$enabled = false;

		$modules = Module::find();

		if(isset($params['package'])) {
			if($params['package'] == "legacy") {
				$params['package'] = null;
			}
			$modules->andWhere('package', '=', $params['package']);
		}

		if(isset($params['module'])) {
			$modules->andWhere('name', '=', $params['module']);
		}

//		$modules = [Module::findByName("community", "tasks")];

		foreach($modules as $module) {
			if(!$module->isAvailable()) {
				continue;
			}
			echo "Creating demo for module ". ($module->package ?? "legacy") . "/" .$module->name ."\n";
			$module->module()->demo($faker);

			echo "\n\nDone\n\n";
		}

		\go\core\demo\Scenario::grantModuleAccess();

		go()->getSettings()->demoDataAsked = true;
		go()->getSettings()->save();

		// for resyncing
		go()->rebuildCache();

		Entity::$trackChanges = true;
		HistoryModule::$enabled = true;
		Alert::$enabled = true;

		echo "\n\nAll done!\n\n";
	}


	public function alert($params) {
		$user = User::find()->where('username', '=', $params['username'])->single();

		/* @var \go\core\model\User $user */

		$alert = $user->createAlert(new DateTime());

		if(!$alert->save()) {
			throw new SaveException($alert);
		}
	}



	/**
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/checkBlobs --delete
	 *
	 * Lists blob files without a core_blob row. With --delete it removes those older than --minAgeHours (default 24),
	 * so that a file whose row is still being written is left alone.
	 *
	 * @param array $params
	 * @throws \InvalidArgumentException
	 *
	 * @return void
	 * @throws Exception
	 */
	public function checkBlobs($params = []) {
		$delete = filter_var($params['delete'] ?? false, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if ($delete === null) {
			throw new \InvalidArgumentException("--delete must be true or false");
		}
		$minAgeHours = $params['minAgeHours'] ?? 24;
		// A bare --minAgeHours arrives as true, which FILTER_VALIDATE_INT would accept as 1.
		$minAgeHours = is_bool($minAgeHours) ? false : filter_var($minAgeHours, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
		if ($minAgeHours === false) {
			throw new \InvalidArgumentException("--minAgeHours must be a whole number of hours, 0 or more");
		}
		Blob::removeMissingFromFilesystem($delete, $minAgeHours);
	}


	/**
	 * Prints blob usage count per table and size on disk
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/blobReport
	 *
	 * @return void
	 * @throws \go\core\db\DbException
	 */
	public function blobReport() {
		$sql = "SELECT CONCAT(
               GROUP_CONCAT(
                       CONCAT(
                               'SELECT ''', TABLE_NAME,
                               ''' AS referencing_table, COUNT(b.id) as refs, IFNULL(sum(b.size),0) AS size FROM `',
                               TABLE_NAME, '` INNER JOIN core_blob b on b.id = `', COLUMN_NAME, '`'
                       )
                       SEPARATOR ' UNION ALL '
               ),
           ' ORDER BY size DESC') AS generated_sql
FROM information_schema.KEY_COLUMN_USAGE
WHERE REFERENCED_TABLE_SCHEMA = DATABASE()
  AND REFERENCED_TABLE_NAME = 'core_blob'
  AND REFERENCED_COLUMN_NAME = 'id';";

		$genSql = go()->getDbConnection()->query($sql)->fetch(\PDO::FETCH_COLUMN, 0);

		$rows = go()->getDbConnection()->query($genSql)->fetchAll(\PDO::FETCH_ASSOC);

		$totalRefs = ['referencing_table' => 'REF TOTAL', 'refs' => 0, 'size' => 0];
		foreach($rows as $row) {
			$totalRefs['refs'] += $row['refs'];
			$totalRefs['size'] += $row['size'];
		}

		$rows[] = $totalRefs;

		$totals = go()->getDbConnection()->query("SELECT 'DISK TOTAL' as referencing_table, count(*) as refs, sum(size) as size from core_blob")->fetch(\PDO::FETCH_ASSOC);

		$rows[] = $totals;

		echo "\n" . Markdown::createTable($rows) . "\n";
	}

	/**
	 * Make keys unsigned
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/convertInts
	 *
	 * @return void
	 */
	public function convertInts() {

		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);



		$this->installSqls = go()->getEnvironment()->getInstallFolder()->find([
			'regex' => '/^install\.sql$/'
		], false);

//		array_map(function($file) {
//			echo $file->getPath() ."\n";
//		},$installSqls);


		foreach(go()->getDatabase()->getTables() as $table) {

			//skip old framework with short prefix
			if(explode("_", $table->getName())[0] != "core") {
				continue;
			}

			foreach($table->getColumns() as $column) {
				if($column->autoIncrement) {

					$this->convertAlterCol($column);

					$refs = $table->getReferences($column->name);

					foreach($refs as $ref) {
						$refTable = go()->getDatabase()->getTable($ref['table']);
						$refCol = $refTable->getColumn($ref['column']);
						$this->convertAlterCol($refCol);
					}


				}
			}
		}

		if($oldFKchecks) {
			go()->getDbConnection()->foreignKeyChecks(true);
		}
	}

	private function convertAlterCol(Column $column) {
		if($column->unsigned) {
			return;
		}
		$column->unsigned = true;
		$sql = "alter table `" . $column->getTable()->getName() . "` modify `" . $column->name . "` ".
			str_replace("11", "10", $column->getCreateSQL() ) . ";\n";
		try {
			echo $sql;
			$this->replaceInSQL($column);
			go()->getDbConnection()->exec($sql);
		} catch(Exception $e) {
			echo $e ."\n\n";
		}
	}

	private function replaceInSQL(Column $column) {

		$count = 0;

		$search = "/\b". preg_quote($column->name) ."(`?\s+)INT[^\s]*/i";
		$replace = $column->name."$1INT(10) UNSIGNED";

		echo "\n\n======\n\n";
		echo $search."\n";
		echo $replace."\n";

		foreach($this->installSqls as $file) {
			$contents = $file->getContents();

			$tableSearch  = '/create table[^\n]+`?' . preg_quote($column->getTable()->getName()).'`?[\s\n]*\((.*);/Usi';
			$contents = preg_replace_callback($tableSearch, function($matches) use ($column, &$count, $file, $search, $replace) {

				return preg_replace(
					$search,
					$replace, $matches[0] ,-1, $count
				);
			}, $contents);

			if($count > 1) {
				throw new Exception($count. " Could not update ".$column->getTable()->getName().".". $column->name ." in ". $file->getPath());
			}

			if($count == 1) {

				$file->putContents($contents);

				echo $column->getTable()->getName().".". $column->name ." replaced in " . $file->getPath() ."\n";

				break;
			}




		}
		if($count != 1) {
			throw new Exception($count. " Could not update ".$column->getTable()->getName().".". $column->name);
		}
	}


	/**
	 * Set password for user
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php  core/System/setPassword --username=admin
	 *
	 * @throws SaveException
	 * @throws Exception
	 */
	public function setPassword(array $params): void
	{

		$this->checkParams($params, ['username']);

		$user = User::find()->where('username', '=', $params['username'])->single();

		if(!$user) {
			echo "User '" . $params['username'] ."' not found";
			exit(1);
		}

		$password1 = Cli::prompt("Enter new password for user '" . $params['username'] . "':", true);
		$password2 = Cli::prompt("Confirm new password:", true);

		if($password2 !== $password1) {
			echo "Passwords didn't match\n";
			exit(1);
		}

		$user->setPassword($password1);
		if(!$user->save()) {
			throw new SaveException($user);
		}

		echo "Password changed successfully\n";
	}



	/**
	 * Generates an opcache preload script with the core and vendor classes that are used by typical JMAP requests.
	 *
	 * UNTESTED>, problematic with multiple version on the same fpm master
	 *
	 * Preloaded classes are linked once and shared between all PHP processes, which saves heap memory in every request.
	 * Module classes are not included because modules can be installed or upgraded at runtime and preloaded code is not
	 * reloaded until PHP is restarted. Legacy GO\ classes can't be preloaded because their autoloader only exists after
	 * the application has booted.
	 *
	 * docker compose exec --user www-data groupoffice ./www/cli.php core/System/generatePreload --out=/path/to/preload.php
	 *
	 * Then set opcache.preload=/path/to/preload.php (and opcache.preload_user=www-data when starting as root) in php.ini
	 * and restart PHP. Generate it again after every upgrade.
	 *
	 * @param array $params ['out' => path of the script to write, defaults to the system temp folder]
	 * @return void
	 * @throws Exception
	 */
	public function generatePreload(array $params = []): void
	{
		$out = $params['out'] ?? go()->getEnvironment()->getInstallPath() . '/preload.php';

		// Load the classes that typical requests use: query and get for all core entities.
		$requests = [];
		foreach (EntityType::findAll() as $entityType) {
			if (!str_starts_with($entityType->getClassName(), 'go\\core\\')) {
				continue;
			}
			$name = $entityType->getName();
			$requests[] = [$name . '/query', ['limit' => 5], $name . '-q'];
			$requests[] = [$name . '/get', ['#ids' => ['resultOf' => $name . '-q', 'name' => $name . '/query', 'path' => '/ids']], $name . '-g'];
		}
		(new Router())->run($requests, false);
		JSON::encode(Response::get()->getData());

		$installPath = realpath(go()->getEnvironment()->getInstallPath());
		$roots = [$installPath . '/go/core/', $installPath . '/vendor/'];

		$names = [];
		foreach (array_merge(get_declared_classes(), get_declared_interfaces(), get_declared_traits()) as $name) {
			if (str_starts_with($name, 'GO\\') || str_starts_with($name, 'go\\core\\cli\\') || str_starts_with($name, 'Composer') || str_contains($name, '@anonymous')) {
				continue;
			}

			$file = (new \ReflectionClass($name))->getFileName();
			if (!$file) {
				continue; // internal class
			}

			$file = realpath($file);
			foreach ($roots as $root) {
				if ($file && str_starts_with($file, $root)) {
					$names[] = $name;
					break;
				}
			}
		}

		$script = "<?php\n" .
			"// Generated by core/System/generatePreload on " . date('c') . ". Set opcache.preload to this file.\n" .
			"// Regenerate it after every upgrade and restart PHP.\n" .
			"require " . var_export($installPath . '/vendor/autoload.php', true) . ";\n\n" .
			"foreach (" . var_export($names, true) . " as \$name) {\n" .
			"\ttry {\n" .
			"\t\tclass_exists(\$name) || interface_exists(\$name) || trait_exists(\$name);\n" .
			"\t} catch (\\Throwable) {\n" .
			"\t\t// Not loadable without the booted application. Skip it.\n" .
			"\t}\n" .
			"}\n";

		if (file_put_contents($out, $script) === false) {
			throw new Exception("Could not write to " . $out);
		}

		echo "Wrote " . count($names) . " classes to " . $out . "\n";
	}

	public function import(array $params) {


		$importParams = JSON::decode($params['importParams'], true);


		$blob = Blob::findById($importParams['blobId']);

		$cls = $params['entityCls'];

		$extension = (new File($blob->name))->getExtension();
		$converter = $cls::findConverter($extension);

		if($extension == 'csv') {
			$file = $blob->getFile()->copy(File::tempFile($extension));
			$file->convertToUtf8();
		} else{
			$file = $blob->getFile();
		}

		$response = $converter->importFile($file, $importParams);

		if(!$response) {
			throw new Exception("Invalid response from import converter");
		}
	}
}
