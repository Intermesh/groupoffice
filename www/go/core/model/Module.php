<?php
namespace go\core\model;

use Exception;
use GO;
use GO\Base\Model\AbstractSettingsCollection;
use GO\Base\Module as LegacyModule;
use go\core;
use go\core\db\Criteria;
use go\core\db\Expression;
use go\core\fs\File;
use go\core\fs\Folder;
use go\core\jmap\Entity;
use go\core\App;
use go\core\orm\exception\SaveException;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\Settings;
use go\core\util\ArrayObject;
use go\core\validate\ErrorCode;
use stdClass;
use Throwable;

class Module extends Entity {
	public ?string $id;
	public string $name;
	public ?string $package;
	public int $version;
	public bool $enabled = true;

	/**
	 * The permissions of this module indexed per group
	 *
	 * ```
	 * if(!isset($module->permissions[Group::ID_EVERYONE])) {
	 *    $everyone = new model\Permission($module);
	 *    $module->permissions[Group::ID_EVERYONE] = $everyone;
	 *    $module->save();
	 * }
	 * ```
	 *
	 * @var Permission[]
	 */
	public array|null $permissions = [];


	// for backwards compatibility
	protected function internalGetPermissionLevel($userId = null): int
	{

		$rights = $this->getUserRights($userId);

		if (!$rights->mayRead) {
			return 0;
		}

		if($this->name == 'projects2' && $rights->mayFinance && !$rights->mayManage) { // a single exception for this compat method
			return 45;
		}

		return !empty($rights->mayManage) ? 50 : 10;
	}

	protected function canCreate(): bool
	{
		return go()->getAuthState()->isAdmin();
	}
	
	protected static function textFilterColumns(): array
	{
		return ['name', 'package'];
	}

	public $checkDepencencies = true;


	protected function internalSave(): bool
	{
		if($this->isModified(['enabled']) || $this->isNew()) {
			if($this->enabled && $this->isAvailable()) {
				if($this->checkDepencencies) {
					core\Module::installDependencies($this->module());
				}
			}else
			{
				if ($this->checkDepencencies && $this->isAvailable()) {
					$mods = core\Module::getModulesThatDependOn($this->module());
					if (!empty($mods)) {
						$this->setValidationError('name', ErrorCode::DEPENDENCY_NOT_SATISFIED, sprintf(GO::t("You cannot delete the current module, because the following (installed) modules depend on it: %s."), implode(', ', $mods)));

						return false;
					}
				}
			}
		}

		if($this->isModified(['permissions'])) {
			$this->updateShadowAcl();
		}
		
		if(!parent::internalSave()) {
			return false;
		}
		$this->saveEntities();

		go()->getCache()->set('module-' . $this->package.'/'.$this->name, $this);

		if ($this->enabled && $settings = $this->getSettings()) {
			if (!$settings->save()) {
				return false;
			}
		}

		if ($this->isModified(['enabled']) || $this->isNew()) {
			go()->rebuildCache();
		}

		return true;
	}


	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('core_module', 'm')
			->addMap('permissions', Permission::class, ['id'=>'moduleId']);
	}

	private function adminRights(): object
	{
		$rights = ["mayRead" => true];
		foreach($this->module()->getRights() as $name => $bit){
			$rights[$name] = true;
		}
		return (object) $rights;
	}

	private static $userRightsCache = [];

	/**
	 * Get's the rights of a user
	 *
	 * @param int|null $userId The user ID to query. defaults to current authorized user.
	 * @return stdClass For example ['mayRead' => true, 'mayManage'=> true, 'mayHaveSuperCowPowers' => true]
	 * @noinspection DuplicatedCode
	 */
	public function getUserRights(int|null $userId = null) : stdClass
	{
		if(!isset($userId)) {
			$userId = go()->getAuthState()->getUserId();
			$isAdmin = go()->getAuthState()->isAdmin();
		} else{
			$isAdmin = User::isAdminById($userId);
		}

		if(!isset(self::$userRightsCache[$this->id])) {
			self::$userRightsCache[$this->id] = [];
		}

		if(isset(self::$userRightsCache[$this->id][$userId])) {
			return self::$userRightsCache[$this->id][$userId];
		}

		if(!$this->isAvailable()) {
			self::$userRightsCache[$this->id][$userId] = (object) ['mayRead' => $isAdmin];
			return self::$userRightsCache[$this->id][$userId];
		}

		if($isAdmin) {
			self::$userRightsCache[$this->id][$userId] = $this->adminRights();
			return self::$userRightsCache[$this->id][$userId];
		}

		self::$userRightsCache[$this->id][$userId] = $this->userRights($userId);
		return self::$userRightsCache[$this->id][$userId];
	}

	private function userRights($userId): object
	{
		$r = Permission::findUserRights($this->id, $userId);

		if($r === null) {
			$rights = ["mayRead" => false];
			foreach($this->module()->getRights() as $name => $bit){
				$rights[$name] = false;
			}
			return (object) $rights;
		}

		$rights = ["mayRead" => true];

		foreach ($this->module()->getRights() as $name => $bit) {
			$rights[$name] = !!($r & $bit);
		}

		return (object) $rights;
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add("enabled", function (Criteria $criteria, $value) {
				if ($value === null) {
					return;
				}
				$criteria->andWhere('enabled', '=', (bool)$value);
			})
			->add("hideCore", function (Criteria $criteria, $value) {
				$criteria->andWhere('name', '!=', "core");
			})
			->add('groupIsAllowed', function (Criteria $criteria, $value, Query $query) {
				//this filter doesn't actually filter but sorts the selected members on top
				$query->join('core_permission', 'p_sort', 'p_sort.moduleId = m.id AND p_sort.groupId = ' . (int)$value, 'LEFT');
				$query->orderBy(array_merge([new Expression('ISNULL(p_sort.groupId) ASC')], $query->getOrderBy()));
				$query->groupBy(['m.id']);
			})
			->add("name", function (Criteria $criteria, $value) {

				$criteria->andWhere('name', '=', $value);
			})
			->add("package", function (Criteria $criteria, $value) {

				$criteria->andWhere('package', '=', $value);
			});
	}


	private $module;

	
	/**
	 * Get the module base file object
	 * 
	 * @return core\Module|LegacyModule
	 */
	public function module()
	{
		if($this->package == "core" && $this->name == "core") {
			return App::get();
		}
		
		if(!isset($this->module)) {
			$cls = $this->getModuleClass();
			/** @var core\Module|LegacyModule $cls */
			$this->module = $cls::get();
		}
		
		return $this->module;
	}

	public function getTitle() : string {
		return static::module()->getTitle();
	}

	public function getLocalizedPackage() : string {
		return static::module()->getLocalizedPackage();
	}

	/**
	 * URL of the page about this module in the user documentation, or null when it has none. The web client opens it
	 * with "Documentation" in the account menu while the module is open.
	 *
	 * @return string|null
	 */
	public function getDocumentationUrl() : ?string {
		$module = static::module();
		return method_exists($module, 'getDocumentationURL') ? $module->getDocumentationURL() : null;
	}

	public function getCapabilities() : array {
		$p = $this->getUserRights();

		return $p->mayRead ?
			static::module()->getCapabilities($this) :
			[];
	}

	public function getIcon() : string{
		return static::module()->getIcon();
	}

	/**
	 * @return class-string<self>|class-string<LegacyModule>
	 */
	private function getModuleClass(): string
	{
		if(!isset($this->package)) {
			//legacy module
			return "GO\\" . $this->name ."\\" . $this->name ."Module";
		}
		return "\\go\\modules\\" . $this->package ."\\" . $this->name ."\\Module";
	}

	/**
	 * Get the folder of the module
	 *
	 * @return Folder
	 */
	public function folder(): Folder
	{
		$root = go()->getEnvironment()->getInstallFolder();
		if(!isset($this->package)) {
			return $root->getFolder("/modules/" . $this->name . "/");
		} else {
			return $root->getFolder("/go/modules/" . $this->package . "/" . $this->name . "/");
		}
	}	
	
	/**
	 * Get the file with the module class: Module.php, or <Name>Module.php for a legacy module
	 *
	 * @return File
	 */
	public function moduleFile(): File
	{
		return $this->folder()->getFile(isset($this->package) ? "Module.php" : ucfirst($this->name) . "Module.php");
	}

	/**
	 * Check if the code of this module is on disk, without loading it and without checking the license
	 *
	 * Check this before loading the module class of a module that might have been removed: the class map of an optimized
	 * autoloader still has the class, so loading it fails instead of returning false.
	 *
	 * @return bool
	 */
	public function codeExists(): bool
	{
		if ($this->package == "core" && $this->name == "core") {
			return true;
		}
		return $this->moduleFile()->exists();
	}

	/**
	 * Check if this module is available and licensed
	 * 
	 * @return bool
	 */
	public function isAvailable(): bool
	{
		try {
			if (!isset($this->package)) {
				$moduleFile = $this->moduleFile();
				if (!$moduleFile->exists() || !core\util\ClassFinder::canBeDecoded($moduleFile)) {
					return false;
				}

				//if module has not been refactored yet package is not set.
				//handle this with old class
				$cls = "GO\\" . ucfirst($this->name) . "\\" . ucfirst($this->name) . 'Module';
				if (!class_exists($cls)) {
					return false;
				}

				return (new $cls)->isAvailable();
			} else {
				if ($this->package == "core" && $this->name == "core") {
					return true;
				}

				$moduleFile = $this->moduleFile();
				if (!$moduleFile->exists() || !core\util\ClassFinder::canBeDecoded($moduleFile)) {
					return false;
				}

				//todo, how to handle licenses for future packages?
				$cls = $this->getModuleClass();
				return class_exists($cls) && $cls::get()->isAvailable();
			}
		}
		catch(Throwable $e) {
			core\ErrorHandler::logException($e);
			return false;
		}
	}

	/**
	 * Finds a module based on the given class name
	 * returns null if it belongs to the core.
	 *
	 * @param string $className
	 * @param array $properties
	 * @return self
	 * @throws Exception
	 */
	public static function findByClass(string $className, array $properties = [], bool $readOnly = false): Module
	{
		switch($className) {	
			
			case strpos($className, "go\\core") === 0 || strpos($className, "GO\\Base") === 0:
				$module = self::findByName('core', 'core', null, $properties, $readOnly);
				break;
			
			default:				
				
				$classNameParts = explode('\\', $className);

				if($classNameParts[0] == "GO") {
					//old framework eg. GO\Projects2\Model\TimeEntry
					$name = strtolower($classNameParts[1]);
					$package = null;
				} else
				{
					$package = $classNameParts[2];
					$name = $classNameParts[3];
				}
				
				$module = self::findByName($package, $name, null, $properties, $readOnly);
				// Needed for modules which are partly refactored.
				// For example: The email account entity is required in the n ew framework
				// and the email module itself is not refactored yet.
				// Can be removed when all is refactored.
				if(!$module) {
					$module = self::findByName('legacy', $name, null, $properties);
				}
		}
		
		if(!$module) {
			throw new Exception("Module '" . ($package ?? "legacy") . "/" . ($name ?? "core"). "' not found for ".$className);
		}

		return $module;
	}
	
	protected function internalValidate() {

		
		if(!$this->isNew()) {
			if($this->package == 'core' && $this->isModified('enabled')) {
				throw new Exception("You can't disable core modules");
			}
			
			if($this->isModified(['name', 'package'])) {
				$this->setValidationError('name', ErrorCode::FORBIDDEN,"You can't change the module name and package");
			}
		}
		
		
		parent::internalValidate();
	}
	
	protected static function internalDelete(Query $query): bool
	{
		//prevent core module from being removed
		$query->andWhere('`name` != "core"');

		return parent::internalDelete($query);
	}
	
	/**
	 * Get all installed and available modules.
	 * @return self[]
	 */
	public static function getInstalled($properties = []): array
	{
		$modules = Module::find($properties)->where(['enabled' => true])->all();
		
		$available = [];
		foreach($modules as $module) {
			if($module->isAvailable()) {
				$available[] = $module;
			}
		}
		
		return $available;
	}

	/**
	 * @param $rights int bitwise rights
	 * @return array permission name => true for on / false for off
	 */
	public function may(int $rights): array
	{
		$module = $this->module();
		$capabilities = $module->getRights();
		$result = [];
		foreach($capabilities as $str => $bit) {
			if(go()->getAuthState()->isAdmin() ||  ($rights & $bit)) {
				$result[$str] = true;
			}
		}
		return $result;
	}

	/**
	 * @return string[] static list of available rights
	 */
	public function getRights(): array
	{
		if(!$this->isAvailable()) {
			return [];
		}
		$module = $this->module();
		return array_keys($module->getRights());
	}

	/**
	 * Check if a module is available
	 * 
	 * @param string $package
	 * @param string $name
	 * @param int|null $userId
	 * @param int $level
	 * @return boolean
	 */
	public static function isAvailableFor(string $package, string $name, int|null $userId = null, int $level = Acl::LEVEL_READ): bool
	{

		if($package == "legacy") {
			$package = null;
		}
		$mod = self::findByName($package, $name, true);
		return !empty($mod) && $mod->getPermissionLevel($userId) >= $level;
	}

	public static function buildApiProperties(bool $forDocs = false): array
	{
		return array_merge(
			parent::buildApiProperties($forDocs),
			[
				'permissionLevel' => ["setter" => false, "getter" => true, "access" => self::PROP_PUBLIC_READONLY, 'description' => 'Deprecated: The permission level of the current user for backwards compatibility. Use userRights instead.'],
				'userRights' => ["setter" => false, "getter" => true, "access" => self::PROP_PUBLIC_READONLY, 'description' => 'The rights the current user has']
			]
		);
	}

	/**
	 * for backwards compatibility only!
	 * @deprecated
	 *
	 * Create this in your Module.php instead:
	 * ```
	 * protected function rights(): array
	 * {
	 *   return ['mayXXX'];
	 * }
	 * ```
	 * Add the text labels in the english language file
	 * Then use go()->getModel()->getUserRights()->mayXXX;
	 *
	 */
	public function getPermissionLevel($userId = null): int
	{

		$rights = $this->getUserRights($userId);

		if (!$rights->mayRead) {
			return 0;
		}

		if($this->name == 'projects2' && !empty($rights->mayFinance) && !$rights->mayManage) { // a single exception for this compat method
			return 45;
		}

		return !empty($rights->mayManage) ? 50 : 10;
	}

	/**
	 * Find a module by package and name
	 *
	 * @param string|null $package Legacy modules can be found with null or "legacy"
	 * @param string $name
	 * @param bool|null $enabled Set to null for both enabled and disabled
	 * @param array $props
	 * @return ?self
	 */
	public static function findByName(?string $package, string $name, ?bool $enabled = true, array $props = [], bool $readOnly = false) : ?self {
		$cache = $package."/". $name;

		if($package == "legacy") {
			$package = null;
		}

		$mod = go()->getCache()->get('module-' . $cache);
		if(empty($mod)) {

			$mod = static::find($props, $readOnly)->where(['package' => $package, 'name' => $name])->single();

			if(empty($props) && !empty($mod)) {
				go()->getCache()->set('module-' . $cache, $mod);
			}
		}

		if(!$mod) {
			return null;
		}

		if(isset($enabled)) {
			return $mod->enabled == $enabled ? $mod : null;
		} else{
			return $mod;
		}
	}

	/**
	 * Check if a module is installed
	 *
	 * @param string $package
	 * @param string $name
	 * @param null|boolean $enabled If set, then the module's enabled flag will be matched
	 * @return bool
	 */
	public static function isInstalled(string $package, string $name, bool|null $enabled = null): bool
	{
		if($package == "legacy") {
			$package = null;
		}
		$where = ['package' => $package, 'name' => $name];

		if(isset($enabled)) {
			$where['enabled'] = $enabled;
		}
		return !!static::find()->where($where)->selectSingleValue('id')->single();
	}
	
	/**
	 * Get module settings
	 * 
	 * @return Settings|AbstractSettingsCollection|null
	 */
	public function getSettings()
	{
		if(!$this->isAvailable()) {
			return null;
		}
		$module = $this->module();
		if(!method_exists($module, 'getSettings')) {
			return null;
		}
		return $this->module()->getSettings();
	}
	
	/**
	 * Returns all module entities with info
	 * @return core\orm\EntityType[]
	 */
	public function getEntities() :array
	{
		$es = [];

		foreach(core\orm\EntityType::findAll((new core\orm\Query)->where(['moduleId' => $this->id])) as $e) {
			$es[$e->getName()] = $e;
		}

		return $es;
	}

	/**
	 * Entity settings set by setEntities() that are applied on save
	 *
	 * @var array|null
	 */
	private $pendingEntities;

	/**
	 * Set entity settings like the default ACL. They are stored when the module is saved.
	 *
	 * @param array $entities eg. ['AddressBook' => ['defaultAcl' => [Group::ID_INTERNAL => Acl::LEVEL_READ]]]
	 */
	public function setEntities($entities) {
		$this->pendingEntities = array_replace($this->pendingEntities ?? [], $entities);
	}

	/**
	 * @throws SaveException
	 * @throws Exception
	 */
	private function saveEntities(): void
	{
		if(!isset($this->pendingEntities)) {
			return;
		}

		$current = $this->getEntities();

		foreach($this->pendingEntities as $name => $e) {
			if(!isset($e['defaultAcl'])) {
				continue;
			}
			if(!isset($current[$name])) {
				throw new Exception("Entity '" . $name . "' doesn't belong to module " . $this->name);
			}
			if(!$current[$name]->setDefaultAcl($e['defaultAcl'])) {
				throw new Exception("Could not save the default ACL of " . $name);
			}
		}

		$this->pendingEntities = null;
	}
	
	public function setSettings($value) {
		// A JSON pointer patch like "settings/defaultGroups" changes the settings object itself and sets it back here
		if($value !== $this->getSettings()) {
			$this->getSettings()->setValues($value);
		}
		$this->change(true);
	}

	protected ?int $shadowAclId;

	public function hasShadowAcl() : bool {
		return isset($this->shadowAclId);
	}

	public function getShadowAclId() : int {
		if(isset($this->shadowAclId)) {
			return $this->shadowAclId;
		}

		return $this->getShadowAcl()->id;
	}

	public function getShadowAcl() : Acl {
		if(isset($this->shadowAclId)) {
			return Acl::findById($this->shadowAclId);
		}

		$acl = new Acl();
		$acl->usedIn = "core_module.shadowAclId";
		$acl->ownedBy = 1;
		$acl->entityTypeId = self::entityType()->getId();
		$acl->entityId = $this->id;


		$this->fetchRelation("permissions");

		if(isset($this->permissions)) {
			foreach ($this->permissions as $groupId => $p) {
				$acl->addGroup($groupId, !empty($p->getRights()->mayManage) ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ);
			}
		}


		if(!$acl->save()) {
			throw new SaveException($acl);
		}

		$this->shadowAclId = $acl->id();

		if(!$this->isSaving()) {
			go()->getDbConnection()->update('core_module', ['shadowAclId' => $acl->id], ['id' => $this->id])->execute();
		}


		return $acl;
	}

	protected function updateShadowAcl() : void {
		if(!$this->hasShadowAcl()) {
			return;
		}

		$acl = $this->getShadowAcl();
		$acl->groups = [];
		if(isset($this->permissions)) {
			foreach ($this->permissions as $groupId => $p) {
				$acl->addGroup($groupId, !empty($p->getRights()->mayManage) ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ);
			}
		}

		if(!$acl->save()) {
			throw new SaveException($acl);
		}
	}


//	public function getViews() :array {
//		$viewsFolder = $this->module()->getFolder()->getFolder("views");
//		if(!$viewsFolder->exists()) {
//			return [];
//		}
//
//		return array_map(function($f) {return $f->getName();}, $viewsFolder->getChildren(false));
//	}
}
