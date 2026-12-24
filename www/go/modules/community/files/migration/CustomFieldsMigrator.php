<?php

namespace go\modules\community\files\migration;

use Exception;
use go\core\db\Table;
use go\core\db\Utils;
use go\core\orm\EntityType;
use go\modules\community\files\model\FileNode;

/**
 * Moves the custom fields of the old files module, which files and folders each had, to FileNode
 *
 * The field sets and fields keep their IDs, permissions and options, and get a filter, so they're still shown for files
 * or for folders only. Their columns are added to files_node_custom_fields. When a file and a folder field have the same
 * database name, the one of the folder gets a number, as the address book did with the fields of companies.
 *
 * The values of the old tables are copied. Values that have a table of their own, like those of a field with more than
 * one option, are moved, and {@see reset()} moves them back.
 */
final class CustomFieldsMigrator
{
	private const TABLE = 'files_node_custom_fields';

	/** The entity types of the old module, with the table of their values and their type of node */
	private const TYPES = [
		'File' => ['class' => \GO\Files\Model\File::class, 'table' => 'fs_files_custom_fields', 'nodeType' => FileNode::TYPE_FILE],
		'Folder' => ['class' => \GO\Files\Model\Folder::class, 'table' => 'fs_folders_custom_fields', 'nodeType' => FileNode::TYPE_DIRECTORY],
	];

	/** What is moved, in files_migration, so a run that stopped can go on and a reset can undo it */
	private const STATE = 'customFieldsPlan';

	/**
	 * Whether files or folders of the old module have custom fields
	 */
	public static function hasFieldSets(): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('fs.id')->from('core_customfields_field_set', 'fs')
			->join('core_entity', 'e', 'e.id = fs.entityId')
			->join('core_module', 'm', 'm.id = e.moduleId')
			->where('m.name', '=', 'files')->andWhere('m.package', 'IS', null)
			->andWhere('e.name', 'IN', array_keys(self::TYPES))->single();
	}

	/**
	 * Move the custom fields. It can run again after a failure.
	 *
	 * @return string[] What the administrator should know
	 * @throws Exception
	 */
	public static function run(): array
	{
		if (!self::hasFieldSets()) {
			return [];
		}
		$plan = json_decode(Migrator::state(self::STATE) ?? 'null', true);
		if ($plan === null) {
			$plan = self::plan();
			Migrator::setState(self::STATE, json_encode($plan));
		}

		foreach (self::TYPES as $type => ['table' => $oldTable]) {
			$fields = array_filter($plan['fields'], fn($field) => $field['type'] === $type);
			$columns = array_filter($fields, fn($field) => $field['hasColumn']);
			self::addColumns($oldTable, $columns);
			if ($fields) {
				self::copyValues($oldTable, $columns, self::offset($type));
			}
			self::addKeys($oldTable, $columns);
		}
		foreach ($plan['valueTables'] as ['table' => $table, 'column' => $column, 'type' => $type]) {
			Migrator::moveReferences($table, $column, self::TYPES[$type]['table'], self::TABLE, self::offset($type));
		}
		self::moveFieldSets($plan);
		self::clearCache();

		$log = [];
		foreach ($plan['fields'] as $field) {
			if ($field['newName'] !== $field['name']) {
				$log[] = "The custom field \"" . $field['name'] . "\" of folders is now \"" . $field['newName'] . "\", as files have a field with that name";
			}
		}
		return $log;
	}

	/**
	 * Give the field sets, fields and values back to the old module
	 *
	 * @throws Exception
	 */
	public static function reset(): void
	{
		$plan = json_decode(Migrator::state(self::STATE) ?? 'null', true);
		if ($plan === null) {
			return;
		}
		$db = go()->getDbConnection();
		// before the rows go, as the foreign keys to them would delete these values
		foreach ($plan['valueTables'] as ['table' => $table, 'column' => $column, 'type' => $type]) {
			if (go()->getDatabase()->hasTable($table)) {
				Migrator::restoreReferences($table, $column, self::TYPES[$type]['table'], self::TABLE, self::offset($type));
			}
		}
		foreach ($plan['fieldSets'] as $id => $fieldSet) {
			$db->update('core_customfields_field_set', ['entityId' => $fieldSet['entityId'], 'filter' => $fieldSet['filter']], ['id' => $id])->execute();
		}
		$db->exec("DELETE FROM " . self::TABLE);
		foreach ($plan['fields'] as $id => $field) {
			$db->update('core_customfields_field', ['databaseName' => $field['name']] + $field['old'], ['id' => $id])->execute();
			if (!$field['hasColumn'] || !self::hasColumn(self::TABLE, $field['newName'])) {
				continue;
			}
			if (Migrator::foreignKey(self::TABLE, $field['newName'])) {
				$db->exec("ALTER TABLE " . self::TABLE . " DROP FOREIGN KEY `" . self::keyName((int) $id) . "`");
			}
			$db->exec("ALTER TABLE " . self::TABLE . " DROP " . Utils::quoteColumnName($field['newName']));
		}
		self::clearCache();
	}

	private static function offset(string $type): int
	{
		return $type === 'File' ? Migrator::offset() : 0;
	}

	/**
	 * What to move, and how it was
	 *
	 * @return array{fieldSets: array<int, array>, fields: array<int, array>, valueTables: array<array{table: string, column: string, type: string}>}
	 */
	private static function plan(): array
	{
		$db = go()->getDbConnection();
		$plan = ['fieldSets' => [], 'fields' => [], 'valueTables' => []];

		// column names aren't case-sensitive
		$taken = array_map('strtolower', array_merge(
			self::columnNames(self::TABLE),
			array_filter($db->selectSingleValue('f.databaseName')->from('core_customfields_field', 'f')
				->join('core_customfields_field_set', 'fs', 'fs.id = f.fieldSetId')
				->where('fs.entityId', '=', FileNode::entityType()->getId())->all())
		));
		foreach (self::TYPES as $type => $config) {
			$entityId = EntityType::findByClassName($config['class'])->getId();
			$fieldSets = $db->select('id, filter')->from('core_customfields_field_set')->where('entityId', '=', $entityId)->all();
			foreach ($fieldSets as $fieldSet) {
				$plan['fieldSets'][$fieldSet['id']] = ['entityId' => $entityId, 'filter' => $fieldSet['filter'], 'type' => $type];
			}

			$fields = [];
			$rows = $db->select('f.id, f.databaseName, f.relatedFieldCondition, f.options')->from('core_customfields_field', 'f')
				->join('core_customfields_field_set', 'fs', 'fs.id = f.fieldSetId')
				->where('fs.entityId', '=', $entityId)->orderBy(['f.id' => 'ASC'])->all();
			foreach ($rows as $row) {
				$name = $newName = (string) $row['databaseName'];
				for ($i = 1; $name !== '' && in_array(strtolower($newName), $taken, true); $i++) {
					$newName = substr($name, 0, 60) . '_' . $i;
				}
				$taken[] = strtolower($newName);
				$fields[$row['id']] = [
					'type' => $type,
					'name' => $row['databaseName'],
					'newName' => $row['databaseName'] === null ? null : $newName,
					'hasColumn' => $name !== '' && self::hasColumn($config['table'], $name),
					'old' => [],
					'new' => []
				];
			}

			// conditions, calculations and templates use the database names of other fields
			$renamed = array_filter($fields, fn($field) => $field['newName'] !== $field['name']);
			foreach ($renamed ? $rows : [] as $row) {
				$new = ['relatedFieldCondition' => $row['relatedFieldCondition'], 'options' => $row['options']];
				foreach ($renamed as $field) {
					$quoted = preg_quote($field['name'], '/');
					$new['relatedFieldCondition'] = $new['relatedFieldCondition'] === null ? null
						: preg_replace('/(?<!\w)' . $quoted . '(?= *(?:[=<>!]|is ))/', $field['newName'], $new['relatedFieldCondition']);
					$new['options'] = $new['options'] === null ? null
						: preg_replace(['/\{' . $quoted . '\}/', '/(customFields\.)' . $quoted . '\b/'],
							['{' . $field['newName'] . '}', '${1}' . $field['newName']], $new['options']);
				}
				foreach ($new as $property => $value) {
					if ($value !== $row[$property]) {
						$fields[$row['id']]['old'][$property] = $row[$property];
						$fields[$row['id']]['new'][$property] = $value;
					}
				}
			}
			$plan['fields'] += $fields;

			$oldTable = Table::getInstance($config['table']);
			$oldTable->clearReferencesCache();
			$tables = $oldTable->getReferences();
			foreach ($tables as $table) {
				$plan['valueTables'][] = $table + ['type' => $type];
			}
		}
		return $plan;
	}

	/**
	 * Add the columns as they are in the old table
	 */
	private static function addColumns(string $oldTable, array $fields): void
	{
		if (!$fields) {
			return;
		}
		$db = go()->getDbConnection();
		$sql = $db->query("SHOW CREATE TABLE `$oldTable`")->fetch(\PDO::FETCH_NUM)[1];
		preg_match_all('/^\s*`([^`]+)`\s+(.*?),?$/m', $sql, $matches);
		$definitions = array_change_key_case(array_combine($matches[1], $matches[2]));

		foreach ($fields as $field) {
			if (self::hasColumn(self::TABLE, $field['newName'])) {
				continue;
			}
			$add = "ALTER TABLE " . self::TABLE . " ADD " . Utils::quoteColumnName($field['newName']) . " ";
			$definition = $definitions[strtolower($field['name'])];
			if (self::isUnique($oldTable, $field['name'])) {
				// a file and a folder without a value aren't duplicates of each other
				$definition = preg_replace("/ NOT NULL| DEFAULT ''/i", '', $definition);
			}
			try {
				$db->exec($add . $definition);
			} catch (Exception $e) {
				// the fields of files and folders together can be more than fits in a row, and a text isn't stored in it
				if (!str_contains($e->getMessage(), '1118') || !preg_match('/^varchar/i', $definition)) {
					throw $e;
				}
				$db->exec($add . "text DEFAULT NULL");
			}
		}
	}

	private static function copyValues(string $oldTable, array $fields, int $offset): void
	{
		$columns = ['`id`'];
		$values = ["c.id + $offset"];
		foreach ($fields as $field) {
			$columns[] = Utils::quoteColumnName($field['newName']);
			$value = 'c.' . Utils::quoteColumnName($field['name']);
			$values[] = self::isUnique($oldTable, $field['name']) ? "NULLIF($value, '')" : $value;
		}
		go()->getDbConnection()->exec("INSERT INTO " . self::TABLE . " (" . implode(', ', $columns) . ")
			SELECT " . implode(', ', $values) . " FROM `$oldTable` c JOIN files_node n ON n.id = c.id + $offset
			ON DUPLICATE KEY UPDATE " . implode(', ', array_map(fn($column) => "$column = VALUES($column)", $columns)));
	}

	/**
	 * Add the unique keys and the foreign keys, like those of a field with options, after the values
	 */
	private static function addKeys(string $oldTable, array $fields): void
	{
		$db = go()->getDbConnection();
		foreach ($fields as $id => $field) {
			$column = Utils::quoteColumnName($field['newName']);
			if (self::isUnique($oldTable, $field['name']) && !self::isUnique(self::TABLE, $field['newName'])) {
				$db->exec("ALTER TABLE " . self::TABLE . " ADD UNIQUE ($column)");
			}
			$key = Migrator::foreignKey($oldTable, $field['name']);
			if ($key && !Migrator::foreignKey(self::TABLE, $field['newName'])) {
				$db->exec("ALTER TABLE " . self::TABLE . " ADD CONSTRAINT `" . self::keyName((int) $id) . "` FOREIGN KEY ($column)
					REFERENCES `{$key['table']}` (`{$key['column']}`) ON DELETE {$key['onDelete']}");
			}
		}
	}

	/**
	 * The last step, so the fields belong to the old module until their values are moved
	 */
	private static function moveFieldSets(array $plan): void
	{
		$db = go()->getDbConnection();
		$nodeTypeId = FileNode::entityType()->getId();
		$db->beginTransaction();
		try {
			foreach ($plan['fields'] as $id => $field) {
				$db->update('core_customfields_field', ['databaseName' => $field['newName']] + $field['new'], ['id' => $id])->execute();
			}
			foreach ($plan['fieldSets'] as $id => $fieldSet) {
				$filter = json_decode($fieldSet['filter'] ?? '', true) ?: [];
				$filter['@type'] = self::TYPES[$fieldSet['type']]['nodeType'];
				$db->update('core_customfields_field_set', ['entityId' => $nodeTypeId, 'filter' => json_encode($filter)], ['id' => $id])->execute();
			}
			$db->commit();
		} catch (\Throwable $e) {
			$db->rollBack();
			throw $e;
		}
	}

	/**
	 * The name that the field types of core give the foreign key, as they drop it by its name
	 */
	private static function keyName(int $fieldId): string
	{
		return self::TABLE . '_ibfk_go_' . $fieldId;
	}

	private static function isUnique(string $table, string $column): bool
	{
		$keys = go()->getDbConnection()->query("SHOW INDEX FROM `$table` WHERE Non_unique = 0")->fetchAll(\PDO::FETCH_ASSOC);
		return in_array(strtolower($column), array_map('strtolower', array_column($keys, 'Column_name')), true);
	}

	/**
	 * @return string[]
	 */
	private static function columnNames(string $table): array
	{
		return go()->getDbConnection()->query("SHOW COLUMNS FROM `$table`")->fetchAll(\PDO::FETCH_COLUMN);
	}

	private static function hasColumn(string $table, string $column): bool
	{
		return in_array(strtolower($column), array_map('strtolower', self::columnNames($table)), true);
	}

	private static function clearCache(): void
	{
		foreach ([FileNode::class, ...array_column(self::TYPES, 'class')] as $class) {
			go()->getCache()->delete('custom-field-models-' . EntityType::findByClassName($class)->getId());
		}
		go()->getDatabase()->clearCache();
		// the clients load the fields again
		go()->rebuildCache(true);
	}
}
