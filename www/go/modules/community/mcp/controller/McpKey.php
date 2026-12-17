<?php

namespace go\modules\community\mcp\controller;

use go\core\jmap\EntityController;
use go\core\jmap\Router;
use go\core\orm\EntityType;
use go\core\util\ArrayObject;
use go\modules\community\mcp\model;
use go\modules\community\mcp\Server;

/**
 * @extends EntityController<\go\modules\community\mcp\model\McpKey>
 */
class McpKey extends EntityController
{
	protected function entityClass(): string
	{
		return model\McpKey::class;
	}

	/**
	 * Handles the Foo entity's Foo/query command
	 *
	 * @see https://jmap.io/spec-core.html#/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles the Foo entity's Foo/get command
	 *
	 * @see https://jmap.io/spec-core.html#/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles the Foo entity's Foo/set command
	 *
	 * @see https://jmap.io/spec-core.html#/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Handles the Foo entity's Foo/changes command
	 *
	 * @see https://jmap.io/spec-core.html#/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * The entity types and items the user can pick for an MCP key
	 *
	 * Only entities of modules the user has access to, and never the ones that create credentials. Tool providers of
	 * modules without JMAP add single items, like the user's e-mail accounts, with an "entityId".
	 *
	 * @apiNoParams
	 * @apiResponse {list: {id: string, entityId?: string, name: string, package: string, module: string, moduleTitle: string}[]}
	 * @apiPermission Checked in ToolProvider::getPickableItems(): entity types of modules the user may use, and only the
	 *   items of tool providers the user may read, like their own and shared e-mail accounts.
	 * @apiReadOnly
	 */
	public function entities(array $params): ArrayObject
	{
		$list = [];
		foreach (EntityType::findAll() as $entityType) {
			if (!model\McpKey::isPickable($entityType)) {
				continue;
			}
			$controllerClass = Router::entityControllerClass($entityType);
			if (!go()->getAuthState()->getClassRights($controllerClass)->mayRead) {
				continue;
			}
			$list[] = ['id' => (string) $entityType->getId(), 'name' => $entityType->getName()] + self::moduleInfo($entityType);
		}

		foreach (Server::toolProviders() as $provider) {
			$entityType = $provider->getEntityType();
			$module = self::moduleInfo($entityType);
			foreach ($provider->getPickableItems() as $item) {
				$list[] = ['id' => (string) $entityType->getId(), 'entityId' => (string) $item['entityId'], 'name' => $item['name']] + $module;
			}
		}

		// Grouped by module in the picker
		usort($list, fn($a, $b) => [$a['moduleTitle'], $a['package'], $a['module'], $a['name']] <=> [$b['moduleTitle'], $b['package'], $b['module'], $b['name']]);

		return new ArrayObject(['list' => $list]);
	}

	/**
	 * The module of an entity type, with its translated title. Translated here, because the web client doesn't find the
	 * titles of legacy modules, like e-mail.
	 *
	 * @return array{package: string, module: string, moduleTitle: string}
	 */
	private static function moduleInfo(EntityType $entityType): array
	{
		static $cache = [];
		$id = $entityType->getModuleId();
		if (!isset($cache[$id])) {
			$module = $entityType->getModule(['id', 'package', 'name']);
			try {
				$title = $module->getTitle();
			} catch (\Throwable $e) {
				$title = $module->name;
			}
			$cache[$id] = ['package' => $module->package ?? 'legacy', 'module' => $module->name, 'moduleTitle' => $title];
		}
		return $cache[$id];
	}
}
