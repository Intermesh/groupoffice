<?php

namespace go\modules\community\mcp\tool;

use go\core\jmap\Router;
use go\core\orm\EntityType;
use go\modules\community\mcp\model\McpKey;

/**
 * The entities picked for the key that the user may use
 */
class ListEntities extends Tool
{
	public function getName(): string
	{
		return 'list_entities';
	}

	public function getTitle(): string
	{
		return 'List entities';
	}

	public function getDescription(): string
	{
		return 'List the GroupOffice entities you may use, like CalendarEvent, Contact or Project3, with their module '
			. 'and whether you may change them. Call describe_entity for the properties, filters and methods of one.';
	}

	public function getInputSchema(): array
	{
		return self::noArguments();
	}

	public function call(array $arguments): array
	{
		$list = [];
		foreach ($this->key->getAllEntities() as $entity) {
			try {
				$entityType = EntityType::findById((int) $entity->entityTypeId);
			} catch (\Exception $e) {
				// The module of the entity was uninstalled
				continue;
			}
			if (!McpKey::isPickable($entityType) || !go()->getAuthState()->getClassRights(Router::entityControllerClass($entityType))->mayRead) {
				continue;
			}
			$module = $entityType->getModule(['package', 'name']);
			$list[] = [
				'name' => $entityType->getName(),
				'module' => ($module->package ?? 'legacy') . '/' . $module->name,
				'description' => self::classDescription($entityType->getClassName()),
				'mayWrite' => $entity->mayWrite
			];
		}

		usort($list, fn($a, $b) => strcmp($a['name'], $b['name']));

		return ['entities' => $list];
	}

	/**
	 * The first line of the doc block of the entity class
	 */
	private static function classDescription(string $cls): string
	{
		$doc = (new \ReflectionClass($cls))->getDocComment();
		if (!$doc) {
			return '';
		}
		foreach (explode("\n", $doc) as $line) {
			$line = trim(preg_replace('~^\s*(/\*\*|\*/|\*)?~', '', $line));
			if ($line !== '' && !str_starts_with($line, '@')) {
				return $line;
			}
		}
		return '';
	}
}
