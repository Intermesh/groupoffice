<?php

namespace go\modules\community\mcp\tool;

use go\core\jmap\MethodSchema;
use go\core\orm\EntityType;
use go\core\orm\Filters;
use go\modules\community\mcp\Recipes;

/**
 * The properties, filters and methods of one entity as JSON Schema
 */
class DescribeEntity extends Tool
{
	public function getName(): string
	{
		return 'describe_entity';
	}

	public function getTitle(): string
	{
		return 'Describe an entity';
	}

	public function getDescription(): string
	{
		return 'Get the properties, filters and methods of a GroupOffice entity as JSON Schema. Call this before you use '
			. 'an entity with jmap_read, to know which properties exist and how to filter.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'entity' => ['type' => 'string', 'description' => 'Name of the entity, as returned by list_entities. For example "CalendarEvent".']
			],
			'required' => ['entity'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$name = $arguments['entity'] ?? null;
		$entity = is_string($name) ? $this->key->findEntity($name) : null;
		if (!$entity) {
			throw new ToolError('Unknown entity or not allowed for this key: ' . (is_string($name) ? $name : '') . '. Call list_entities for the entities you may use.');
		}

		$entityType = EntityType::findByName($name);
		$schema = MethodSchema::forEntity($entityType, true);
		$standard = MethodSchema::standard($name);

		// Only the methods this key may call. The standard ones are described by the jmap_read and jmap_write tools, so
		// only their extra params are given, like "expandRecurrences" of CalendarEvent/query.
		$methods = [];
		$custom = [];
		$extraParams = [];
		foreach (JmapTool::availableMethods($entityType, $entity->mayWrite) as $method) {
			if (!isset($schema['methods'][$method])) {
				continue;
			}
			if (!isset($standard[$method])) {
				$custom[$method] = $schema['methods'][$method];
				continue;
			}
			$methods[] = $method;
			$extra = array_diff_key(
				(array) ($schema['methods'][$method]['params']['properties'] ?? []),
				(array) ($standard[$method]['params']['properties'] ?? [])
			);
			if (!empty($extra)) {
				$extraParams[$method] = $extra;
			}
		}

		$defs = $schema['$defs'];
		$defs['FilterCondition'] = self::compactFilters($entityType);
		$entityName = self::entityDefName($defs, $name);
		if (isset($entityName)) {
			$defs[$entityName] = self::withoutReadOnlyRefs($defs[$entityName]);
		}

		$result = [
			'entity' => $name,
			'mayWrite' => $entity->mayWrite,
			'recipe' => Recipes::forEntity($name),
			'methods' => $methods,
		];
		if (!empty($extraParams)) {
			$result['extraParams'] = $extraParams;
		}
		if (!empty($custom)) {
			$result['customMethods'] = $custom;
		}
		$result['$defs'] = self::reachableDefs($defs, array_filter([$entityName, 'Filter']), [$extraParams, $custom]);

		return $result;
	}

	/**
	 * The filters without the value syntax of their type in each of them. The jmap_read tool describes the syntax of
	 * each type once, because many filters have the same type, like the dates.
	 */
	private static function compactFilters(EntityType $entityType): array
	{
		$cls = $entityType->getClassName();
		$condition = $cls::getFilters()->toJsonSchema(false)['$defs']['FilterCondition'];
		$syntax = Filters::getTypeSyntax();

		$properties = [];
		foreach ((array) $condition['properties'] as $filter => $filterSchema) {
			$type = $filterSchema['x-filterType'] ?? null;
			if (isset($syntax[$type])) {
				// Unless the filter has a schema of its own
				$own = array_diff_key($filterSchema, ['description' => true, 'default' => true, 'x-filterType' => true]);
				if ($own == Filters::typeSchema($type)) {
					$filterSchema = array_diff_key($filterSchema, $own);
				}
			}
			$properties[$filter] = $filterSchema;
		}

		$condition['properties'] = (object) $properties;
		$condition['description'] .= ' The jmap_read tool describes the value of each "x-filterType".';
		return $condition;
	}

	/**
	 * The name of the entity in "$defs". It's the short class name, which may differ from the entity name.
	 */
	private static function entityDefName(array $defs, string $entityName): ?string
	{
		$cls = EntityType::findByName($entityName)->getClassName();
		$short = substr($cls, strrpos($cls, '\\') + 1);
		foreach ([$entityName, $short] as $defName) {
			if (isset($defs[$defName])) {
				return $defName;
			}
		}
		return null;
	}

	/**
	 * A read-only property that refers to another object, like the contract of an invoice, becomes a plain object.
	 * Its schema can't be set and would only take room.
	 */
	private static function withoutReadOnlyRefs(array $def): array
	{
		// Properties may be an object, see PropertySchema
		$properties = $def['properties'] ?? [];
		if (is_object($properties)) {
			$properties = get_object_vars($properties);
		}
		foreach ($properties as $prop => $propSchema) {
			if (is_object($propSchema)) {
				$propSchema = get_object_vars($propSchema);
			}
			$items = $propSchema['items'] ?? null;
			if (!empty($propSchema['readOnly']) && (isset($propSchema['$ref']) || (is_array($items) && isset($items['$ref'])))) {
				$properties[$prop] = array_diff_key($propSchema, ['$ref' => true, 'items' => true])
					+ ['type' => isset($items) ? 'array' : 'object'];
			}
		}
		if (!empty($properties)) {
			$def['properties'] = $properties;
		}
		return $def;
	}

	/**
	 * Only the definitions that the given ones, and the schemas, refer to
	 *
	 * @param array $defs All definitions
	 * @param string[] $start The names to start from
	 * @param array $schemas Other schemas that may refer to definitions
	 */
	private static function reachableDefs(array $defs, array $start, array $schemas): array
	{
		$todo = array_merge($start, self::refs($schemas));
		$result = [];
		while (($defName = array_shift($todo)) !== null) {
			if (isset($result[$defName]) || !isset($defs[$defName])) {
				continue;
			}
			$result[$defName] = $defs[$defName];
			array_push($todo, ...self::refs($defs[$defName]));
		}
		return $result;
	}

	/**
	 * The definition names in the "$ref"s of a schema
	 *
	 * @return string[]
	 */
	private static function refs(mixed $schema): array
	{
		if (is_object($schema)) {
			$schema = get_object_vars($schema);
		}
		if (!is_array($schema)) {
			return [];
		}
		$refs = [];
		foreach ($schema as $key => $value) {
			if ($key === '$ref' && is_string($value) && str_starts_with($value, '#/$defs/')) {
				$refs[] = substr($value, strlen('#/$defs/'));
			} else if (is_array($value) || is_object($value)) {
				array_push($refs, ...self::refs($value));
			}
		}
		return $refs;
	}
}
