<?php

namespace go\modules\community\files\migration;

use Exception;
use go\core\db\Utils;
use go\core\model\Field;
use go\core\model\Module;
use go\core\orm\EntityType;
use go\modules\community\files\customfield\File;

/**
 * Changes the values of custom fields of the type "File", of any entity, from the path in the old module to the ID of the
 * node. The paths are kept in files_migration_path, for {@see reset()} and for those whose file doesn't exist.
 */
final class FileFieldsMigrator
{
	public static function hasFields(): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('core_customfields_field')
			->where('type', '=', File::getName())->single();
	}

	/**
	 * It can run again after a failure
	 *
	 * @return string[] What the administrator should know
	 * @throws Exception
	 */
	public static function run(): array
	{
		$db = go()->getDbConnection();
		$log = [];
		foreach (self::fields() as $field) {
			$type = $field->getDataType();
			if (!($type instanceof File) || !self::isUsable($field)) {
				$log[] = "The custom field \"" . $field->name . "\" still has paths, as its module isn't available";
				continue;
			}
			$table = $field->tableName();
			$column = Utils::quoteColumnName($field->databaseName);
			if (self::hasPaths($table, $field->databaseName)) {
				$db->exec("INSERT IGNORE INTO files_migration_path (fieldId, entityId, path)
					SELECT {$field->id}, id, $column FROM `$table` WHERE $column IS NOT NULL AND $column != ''");
				$db->exec("UPDATE `$table` SET $column = NULL");
				$db->exec("ALTER TABLE `$table` MODIFY $column int(11) DEFAULT NULL");
			}

			$paths = $db->selectSingleValue('path')->distinct()->from('files_migration_path')
				->where('fieldId', '=', $field->id)->andWhere('nodeId', 'IS', null)->all();
			foreach ($paths as $path) {
				$nodeId = self::findNode($path);
				if ($nodeId) {
					$db->update('files_migration_path', ['nodeId' => $nodeId], ['fieldId' => $field->id, 'path' => $path])->execute();
				}
			}
			// two paths can be of one file, which a field that must be unique can only have once
			$db->exec("UPDATE IGNORE `$table` t JOIN files_migration_path p ON p.entityId = t.id AND p.fieldId = {$field->id}
				SET t.$column = p.nodeId WHERE p.nodeId IS NOT NULL");
			if (!Migrator::foreignKey($table, $field->databaseName)) {
				$type->addConstraint();
			}

			$missing = (int) $db->selectSingleValue('COUNT(*)')->from('files_migration_path')
				->where('fieldId', '=', $field->id)->andWhere('nodeId', 'IS', null)->single();
			if ($missing) {
				$log[] = "The custom field \"" . $field->name . "\" had $missing paths without a file. They're empty now, the table files_migration_path has them.";
			}
		}
		go()->getDatabase()->clearCache();
		return $log;
	}

	/**
	 * Put the paths back. A file that was chosen after the migration is lost.
	 *
	 * @throws Exception
	 */
	public static function reset(): void
	{
		$db = go()->getDbConnection();
		foreach (self::fields() as $field) {
			$type = $field->getDataType();
			if (!($type instanceof File) || !self::isUsable($field) || self::hasPaths($field->tableName(), $field->databaseName)) {
				continue;
			}
			$table = $field->tableName();
			$column = Utils::quoteColumnName($field->databaseName);
			if (Migrator::foreignKey($table, $field->databaseName)) {
				$type->dropConstraint();
			}
			$db->exec("UPDATE `$table` SET $column = NULL");
			$db->exec("ALTER TABLE `$table` MODIFY $column varchar(512) DEFAULT NULL");
			$db->exec("UPDATE `$table` t JOIN files_migration_path p ON p.entityId = t.id AND p.fieldId = {$field->id} SET t.$column = p.path");
		}
		$db->exec("DELETE FROM files_migration_path");
		go()->getDatabase()->clearCache();
	}

	/**
	 * @return Field[]
	 */
	private static function fields(): array
	{
		return Field::find()->where('type', '=', File::getName())->orderBy(['id' => 'ASC'])->all();
	}

	/**
	 * Whether the class of the entity can be loaded. The files of a business module are encoded: loading one without the
	 * loader ends PHP.
	 */
	private static function isUsable(Field $field): bool
	{
		$row = go()->getDbConnection()->select('e.moduleId, e.clientName')->from('core_entity', 'e')
			->join('core_customfields_field_set', 'fs', 'fs.entityId = e.id')
			->where('fs.id', '=', $field->fieldSetId)->single();
		$module = $row ? Module::findById($row['moduleId']) : null;
		return $module && $module->isAvailable() && EntityType::findByName($row['clientName']);
	}

	private static function hasPaths(string $table, string $column): bool
	{
		$definition = go()->getDbConnection()->query("SHOW COLUMNS FROM `$table` LIKE "
			. go()->getDbConnection()->getPDO()->quote(addcslashes($column, '_%')))->fetch(\PDO::FETCH_ASSOC);
		return $definition && !str_starts_with(strtolower($definition['Type']), 'int');
	}

	/**
	 * The ID of the node of a file or folder of the old module
	 */
	private static function findNode(string $path): ?int
	{
		$db = go()->getDbConnection();
		$parts = array_values(array_filter(explode('/', $path), fn($part) => $part !== ''));
		$name = array_pop($parts);
		if ($name === null) {
			return null;
		}
		$findFolder = fn(int $parentId, string $name) => (int) $db->selectSingleValue('id')->from('fs_folders')
			->where(['parent_id' => $parentId, 'name' => $name])->single();

		$folderId = 0;
		foreach ($parts as $part) {
			$folderId = $findFolder($folderId, $part);
			if (!$folderId) {
				return null;
			}
		}
		$fileId = (int) $db->selectSingleValue('id')->from('fs_files')->where(['folder_id' => $folderId, 'name' => $name])->single();
		$nodeId = $fileId ? $fileId + Migrator::offset() : $findFolder($folderId, $name);
		return $nodeId && $db->selectSingleValue('id')->from('files_node')->where('id', '=', $nodeId)->single() ? $nodeId : null;
	}
}
