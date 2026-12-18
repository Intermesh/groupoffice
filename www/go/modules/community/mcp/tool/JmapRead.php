<?php

namespace go\modules\community\mcp\tool;

use go\core\orm\EntityType;
use go\core\orm\Filters;
use go\modules\community\mcp\model\McpKeyEntity;

/**
 * Run read methods of the JMAP API, like Foo/get and Foo/query, and custom methods tagged "@apiReadOnly"
 */
class JmapRead extends JmapTool
{
	public function getName(): string
	{
		return 'jmap_read';
	}

	public function getTitle(): string
	{
		return 'Read with JMAP';
	}

	public function getDescription(): string
	{
		return 'Run JMAP read methods on GroupOffice entities: "<Entity>/query" to find IDs with a filter and sort, '
			. '"<Entity>/get" to get entities by ID, "<Entity>/changes" for changes since a state, and custom methods '
			. 'that describe_entity lists. Calls run in order, and a call can use the result of an earlier one with a '
			. 'result reference, for example {"#ids": {"resultOf": "q", "name": "Note/query", "path": "/ids"}}. Use '
			. 'describe_entity for the properties and filters. A query returns at most ' . self::MAX_RESULTS . ' IDs '
			. '(default ' . self::DEFAULT_LIMIT . '); pass "properties" to get only what you need. See '
			. 'https://jmap.io/spec-core.html' . self::filterTypesText();
	}

	protected function mayCall(EntityType $entityType, McpKeyEntity $entity, string $methodName): bool
	{
		if (in_array($methodName, self::READ_METHODS, true)) {
			return true;
		}
		return self::customMethods($entityType)[$methodName] ?? false;
	}

	protected function allowedMethodsText(): string
	{
		return 'only get, query, changes and read-only custom methods';
	}

	protected function limit(string $methodName, array $params, int $index): array
	{
		return self::limitRead($methodName, $params, $index);
	}

	/**
	 * The value of each filter type, once here instead of in every filter of describe_entity
	 */
	private static function filterTypesText(): string
	{
		$text = "\n\nFilter values by the \"x-filterType\" of a filter in describe_entity:";
		$values = [
			'text' => 'a string or an array of strings',
			'number' => 'a number or a string',
			'date' => 'a string or null',
			'datetime' => 'a string or null',
		];
		$types = Filters::getTypeSyntax();
		foreach ($types as $type => $syntax) {
			// A datetime is a date with a time zone
			if ($type === 'datetime' && str_starts_with($syntax, $types['date'])) {
				$syntax = 'Like date.' . substr($syntax, strlen($types['date']));
			}
			$text .= "\n- " . $type . ': ' . ($values[$type] ?? 'any value') . '. ' . $syntax;
		}
		return $text . "\n- generic: the value its schema or description gives.";
	}
}
