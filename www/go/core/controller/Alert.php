<?php

namespace go\core\controller;

use go\core\jmap\EntityController;
use go\core\model;


/**
 * @extends EntityController<\go\core\model\Alert>
 */
class Alert extends EntityController {
	
	/**
	 * The class name of the entity this controller is for.
	 * 
	 * @return string
	 */
	protected function entityClass(): string
	{
		return model\Alert::class;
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
	 * Alerts are made by the server. A client may dismiss and delay them, but not point them to another kind of item:
	 * "entity" is a setter, so {@see model\Alert::readOnlyProps()} doesn't apply to it.
	 */
	protected function canUpdate(\go\core\orm\Entity $entity): bool
	{
		if($entity->isModified('entityTypeId')) {
			return false;
		}

		return parent::canUpdate($entity);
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
