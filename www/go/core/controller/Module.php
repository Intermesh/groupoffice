<?php

namespace go\core\controller;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\jmap\Entity;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\Response;
use go\core\model;
use go\core\orm\Query;
use go\core\util\ArrayObject;
use go\modules\business\license\model\License;


/**
 * @extends EntityController<\go\core\model\Module>
 */
class Module extends EntityController {
	
	/**
	 * The class name of the entity this controller is for.
	 * 
	 * @return string
	 */
	protected function entityClass(): string
	{
		return model\Module::class;
	}

	private function filterPermissions(Query $query) {

		if(go()->getAuthState()->isAdmin()) {
			return $query;
		}

		$query->join("core_permission", "p" , "p.moduleId = m.id")
			->join("core_user_group", "ug", "ug.groupId = p.groupId AND ug.userId = :userId")
			->bind(':userId', go()->getAuthState()->getUserId())
			->groupBy(['m.id']);

		return $query;
	}

	/**
	 * @param model\Module $entity
	 * @return bool
	 * @throws \Exception
	 */
	protected function canUpdate(Entity $entity): bool
	{
		return $entity->getUserRights()->mayManage ?? go()->getAuthState()->isAdmin();
	}

	/**
	 * Module settings and default ACL's are shared objects, so refuse before the client's changes are applied to them.
	 *
	 * @param model\Module $entity
	 * @throws \Exception
	 */
	protected function canUpdateBeforePatch(Entity $entity, array $properties): bool
	{
		return $this->canUpdate($entity);
	}

	protected function canCreate(Entity $entity): bool
	{
		if($entity->name == "core" && $entity->package == "core") {
			return false;
		}
		return go()->getAuthState()->isAdmin();
	}

	protected function canDestroy(Entity $entity): bool
	{
		if($entity->name == "core" && $entity->package == "core") {
			return false;
		}
		return go()->getAuthState()->isAdmin();
	}

	protected function getQueryQuery(ArrayObject $params): Query
	{
		return $this->filterPermissions(parent::getQueryQuery($params));
	}

	protected function getGetQuery(ArrayObject $params): \go\core\orm\Query
	{
		return $this->filterPermissions(parent::getGetQuery($params));
	}

	/**
	 * Install all modules of the license. Only for administrators.
	 *
	 * @apiNoParams
	 * @apiResponse {success: bool}
	 * @apiPermission Only administrators.
	 */
	public function installLicensed(): array
	{
		if(!go()->getAuthState()->isAdmin()) {
			throw new Forbidden();
		}

		License::installModules();

		return ['success' => true];
	}
	
	/**
	 * Install a module. Only for administrators.
	 *
	 * @apiParam string package Required. Package of the module, like "community"
	 * @apiParam string name Required. Name of the module
	 * @apiResponse {list: Module[]} The Module/get response for the installed module
	 * @apiPermission Only administrators.
	 */
	public function install($params) {

		if(!go()->getAuthState()->isAdmin()) {
			throw new Forbidden();
		}
		
		if(empty($params['package']))
		{
			throw new InvalidArguments("'package' param is required");
		}
		
		if(empty($params['name']))
		{
			throw new InvalidArguments("'name' param is required");
		}
		
		$cls = "go\\modules\\" . $params['package'] . "\\" . $params['name'] . "\Module";
		if(!class_exists($cls)) {
			throw new NotFound("Module class '$cls' not found");
		}
		
		// Admin only.
		// nosemgrep: go-class-from-request
		$mod = $cls::get();
		$model = $mod->install();

		if(!$model) {
			throw new \Exception("Failed to install module. Please check the server error log for details.");
		}

    return $this->get(['ids' => [$model->id]]);
	}
	
	/**
	 * Uninstall a module. Only for administrators.
	 *
	 * @apiParam string package Required. Package of the module, like "community". "legacy" for legacy modules.
	 * @apiParam string name Required. Name of the module
	 * @apiResponse {success: bool}
	 * @apiPermission Only administrators.
	 */
	public function uninstall($params) {
		if(!go()->getAuthState()->isAdmin()) {
			throw new Forbidden();
		}

		if(empty($params['package']))
		{
			throw new InvalidArguments("'package' param is required");
		}
		
		if(empty($params['name']))
		{
			throw new InvalidArguments("'name' param is required");
		}
		
		$cls = "go\\modules\\" . $params['package'] . "\\" . $params['name'] . "\Module";
		if(class_exists($cls)) {

			// Admin only.
			// nosemgrep: go-class-from-request
			$mod = $cls::get();
			$success = $mod->uninstall();
		} else {
			//remove from modules without uninstall
			$success = model\Module::delete(['package' => $params['package'] == 'legacy' ? null : $params['package'], 'name' => $params['name']]);
			go()->debug(model\Module::$lastDeleteStmt);
		}
		
		return ['success' => $success];
	}
	
	/**
	 * Handles the Foo entity's Foo/query command
	 * 
	 * @param array $params
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query($params) {
		return $this->defaultQuery($params);
	}
	
	/**
	 * Handles the Foo entity's Foo/get command
	 * 
	 * @param array $params
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get($params) {
		return $this->defaultGet($params);
	}
	
	/**
	 * Handles the Foo entity's Foo/set command
	 * 
	 * @see https://jmap.io/spec-core.html#/set
	 * @param array $params
	 */
	public function set($params) {
		return $this->defaultSet($params);
	}
	
	
	/**
	 * Handles the Foo entity's Foo/changes command
	 * 
	 * @param array $params
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes($params) {
		return $this->defaultChanges($params);
	}
}
