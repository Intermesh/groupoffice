<?php
/**
 * Group-Office
 * 
 * Copyright Intermesh BV. 
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 * 
 * @license AGPL/Proprietary http://www.group-office.com/LICENSE.TXT
 * @link http://www.group-office.com
 * @copyright Copyright Intermesh BV
 * @version $Id: Number.php 7962 2011-08-24 14:48:45Z mschering $
 * @author Merijn Schering <mschering@intermesh.nl>
 * @package GO.base
 */

/**
 * A collection that holds all the installed modules.
 * 
 * @author Merijn Schering <mschering@intermesh.nl>
 * @version $Id: config.class.inc.php 7687 2011-06-23 12:00:34Z mschering $
 * @copyright Copyright Intermesh BV.
 * @package GO.base 
 */

namespace GO\Base;

use GO\Base\Model\Acl;
use go\core\fs\File;
use go\core\util\ClassFinder;
use go\modules\business\license\model\License;

class ModuleCollection extends Model\ModelCollection{

	
	public function __construct($model='GO\Base\Model\Module'){

		parent::__construct($model);
	}

	/**
	 * Check if a given module is allowed
	 *
	 * @param string $name
	 * @param string $package
	 * @param string|array $allowedModules If not given the current configuration file is used.
	 * @return bool
	 */
	public static function isAllowed($name, $package = null, $allowedModules = null){

		return \go\core\Module::isAllowed($name, $package, $allowedModules);
	}

	
	/**
	 * Returns an array of all module classes as string found in the modules folder.
	 * 
	 * This function does not check the module isAvailable function. So pro modules
	 * will be returned even if they can't be decoded. Check the availability manually
	 * if needed.
	 * 
	 * @return (\go\core\Module|Module)[] Module class names eg. \GO\Calendar\Module
	 */
	public function getAvailableModules($returnInstalled=false){
		$folder = new Fs\Folder(\GO::config()->root_path.'modules');
		
		$folders = $folder->ls();
		$modules = array();
		foreach($folders as $folder){
			if($folder->isFolder()){
				$ucfirst = ucfirst($folder->name());
				if($this->isAvailable($folder->name(), false) && ($returnInstalled || !Model\Module::model()->findByPk($folder->name(), false, true))){
					$modules[]='GO\\'.$ucfirst.'\\'.$ucfirst.'Module';
				} Else  {
					if(\GO::config()->debug) {
						if(! $this->isAvailable($folder->name(), false)) {
							\GO::debug("************ Module load error ************");
							\GO::debug("Folder is not a module :: ". $folder->name());
							\GO::debug("Class  :: GO\\".$ucfirst."\\".$ucfirst."Module");
							\GO::debug("file  :: ".$folder->path()."/".$ucfirst."Module.php");
						}
					}
				}
				
			}
		}
		
		//for new framework
		$mods = \go\core\Module::findAvailable();
		$modules = array_merge($modules, $mods);
		sort($modules);
		
		return $modules;		
	}
	
	/**
	 * Check if a module is available
	 * 
	 * @param string $moduleId
	 * @param boolean Check the module manager class isAvailable function too. (Used in pro modules to check license for example).
	 * @return boolean
	 */
	public function isAvailable($moduleId, $checkModuleAvailabiltiy=true){
		
		if($checkModuleAvailabiltiy && !static::isAllowed($moduleId))
			return false;
		
		$folder = new Fs\Folder(\GO::config()->root_path.'modules/'.$moduleId);
		
		$ucfirst = ucfirst($moduleId);
		$moduleClassPath = $folder->path().'/'.$ucfirst.'Module.php';
		
		if(!file_exists($moduleClassPath)){
			return false;
		}

		if(!ClassFinder::canBeDecoded(new File($moduleClassPath))) {
			return false;
		}

		$moduleClass = 'GO\\'.$ucfirst.'\\'.$ucfirst.'Module';

		if(!class_exists($moduleClass)){
			return false;
		}

		if($checkModuleAvailabiltiy){
			$mod = new $moduleClass;
			return $mod->isAvailable();			
		}else {
			return true;
		}
	}
	
	/**
	 * Call a method of a module class. eg. \GO\Notes\NotesModule::firstRun
	 * 
	 * @deprecated Preferrably use events with listeners because it has better performance
	 * @param string $method
	 * @param array $params 
	 */
	public function callModuleMethod($method, $params=array(), $ignoreAclPermissions=true){
		
		$oldIgnore = \GO::setIgnoreAclPermissions($ignoreAclPermissions);
		$modules = $this->getAllModules();
		
		foreach($modules as $module) {
			$object = $module->moduleManager;
			if(method_exists($object, $method)){
				call_user_func_array(array($object, $method), $params);
			}
		}
		
		\GO::setIgnoreAclPermissions($oldIgnore);
	}
	
	private $_modules;
	
	public function __get($name) {
		
		if(!isset($this->_modules[$name])) {	
			// The old module wins when a new module has the same name, like community/files and the files module
			$model = $this->model->findSingleByAttributes(['name' => $name, 'package' => null]) ?: $this->model->findSingleByAttribute('name', $name);
			
			if($model && (!$model->isAvailable() || !$model->checkPermissionLevel(Acl::READ_PERMISSION))) {
				$model = false;
			}
			
			if(!$model || !$model->enabled){
				$model=false;
			}

			$this->_modules[$name]=$model;
		}
		
		$module = $this->_modules[$name];
		
		if(\GO::$ignoreAclPermissions){
			unset($this->_modules[$name]);
		}
		
		return $module;
	}
	
	/**
	 * Check if a module is installed.
   * Default check if module is enabled an treat a disabled module as not installed. When checking from within moduleController return the model if record is in core_module
	 * 
	 * @param string $name
     * @param boolean $checkEnabled
	 * @return Model\Module|false
	 */
	public function isInstalled($name, $checkEnabled = true)
	{
			$model = $this->model->findByName($name);

			if (!$model || !static::isAllowed($model->name)) {
				return false;
			}

			if ($checkEnabled && !$model->enabled) {
				return false;
			}

			return $model;
	}
	
	
	public function __isset($name){
		try{
			$module = $this->$name;
			return isset($module);
		}catch(Exception\AccessDenied $e){
			return false;
		}
	}
	
	/**
	 * Query all modules.
	 * 
	 * @return Model\Module[]
	 */
	public function getAllModules($ignoreAcl=false){
		
		$cacheKey = $ignoreAcl ? 'all-modules-ignore' : 'all-modules-' . (\GO::user()->id ?? "0");
		
		if(!$ignoreAcl && \GO::user()) {
			$cacheKey .= '-'. \GO::user()->id;
		}
		
		if(($modules = \GO::cache()->get($cacheKey))) {
			return $modules;
		}
		
		$findParams = Db\FindParams::newInstance();
		
		if($ignoreAcl)
			$findParams->ignoreAcl ();
		
		$stmt = $this->model->find($findParams);
		$modules = array();
		while($module = $stmt->fetch()){
			if(static::isAllowed($module->name, $module->package) && $module->isAvailable())
				$modules[] = $module;
		}
		// The license class can't be loaded without a loader
		if(empty(go()->getSettings()->license) || (go()->getEnvironment()->hasIoncube() && License::isValid())) {
			\GO::cache()->set($cacheKey, $modules);
		}
		
		return $modules;
	}
	
	/**
	 * Find all classes in a folder of all modules.
	 * 
	 * For example findClassses("model") finds all models.
	 * 
	 * @param string $subfolder
	 * @return ReflectionClass array
	 */
	public function findClasses($subfolder){
		
		$classes =array();
		$modules = $this->getAllModules();
		
		foreach($modules as $module)
			$classes = array_merge($classes, $module->moduleManager->findClasses($subfolder));
		
		return $classes;
	}
}
