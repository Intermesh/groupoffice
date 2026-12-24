<?php

namespace go\modules\community\files\customfield;

use go\core\customfield\Base;
use go\core\db\Criteria;
use go\core\db\DbException;
use go\core\db\Table;
use go\core\db\Utils;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\model\Acl;
use go\core\model\Field;
use go\core\orm\CustomFieldsModel;
use go\core\orm\Filters;
use go\core\orm\Query;
use go\core\validate\ErrorCode;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;

/**
 * A custom field that refers to a file or folder. The value is the ID of the node, so it stays when the file is renamed
 * or moved, and is emptied when it's deleted. As text it's the path.
 *
 * The one of the old files module saved the path, see {@see \go\modules\community\files\migration\FileFieldsMigrator}.
 */
class File extends Base
{
	public function getModelClass(): string
	{
		return FileNode::class;
	}

	protected function getFieldSQL(): string
	{
		return "int(11) DEFAULT NULL";
	}

	public function onFieldSave(): bool
	{
		if (!parent::onFieldSave()) {
			return false;
		}
		if ($this->field->isNew()) {
			$this->addConstraint();
		}
		return true;
	}

	/**
	 * @internal Public for the migration
	 */
	public function addConstraint(): void
	{
		go()->getDbConnection()->exec("ALTER TABLE `" . $this->field->tableName() . "` ADD CONSTRAINT `" . $this->getConstraintName() . "`
			FOREIGN KEY (" . Utils::quoteColumnName($this->field->databaseName) . ") REFERENCES `files_node` (`id`) ON DELETE SET NULL");
		Table::getInstance('files_node')->clearReferencesCache();
	}

	/**
	 * @internal Public for the migration
	 */
	public function dropConstraint(): void
	{
		go()->getDbConnection()->exec("ALTER TABLE `" . $this->field->tableName() . "` DROP FOREIGN KEY `" . $this->getConstraintName() . "`");
		Table::getInstance('files_node')->clearReferencesCache();
	}

	private function getConstraintName(): string
	{
		$name = $this->field->tableName() . "_ibfk_go_" . $this->field->id;
		// a name has 64 characters at most
		return strlen($name) > 64 ? str_replace('_custom_fields_', '_cf_', $name) : $name;
	}

	public function onFieldDelete(): bool
	{
		try {
			$this->dropConstraint();
		} catch (DbException $e) {
			// it wasn't there
			go()->getDebugger()->warn($e);
		}
		return parent::onFieldDelete();
	}

	public function apiToDb($value, CustomFieldsModel $values, $entity)
	{
		// the column would make 0 of a text, which empties the field without telling. validate() refuses this one.
		return empty($value) || ctype_digit((string) $value) ? $value : -1;
	}

	public function dbToApi($value, CustomFieldsModel $values, $entity): ?string
	{
		return empty($value) ? null : (string) $value;
	}

	/**
	 * A user may only refer to a file that the user may read, as the path is shown. A file that the entity has already is
	 * kept without a check.
	 */
	public function validate($value, Field $field, $model): bool
	{
		if (!parent::validate($value, $field, $model)) {
			return false;
		}
		if (empty($value)) {
			return true;
		}
		$current = empty($model->id) ? null : go()->getDbConnection()->selectSingleValue(Utils::quoteColumnName($field->databaseName))
			->from($field->tableName())->where('id', '=', $model->id)->single();
		if ($current && (string) $current === (string) $value) {
			return true;
		}
		$node = is_numeric($value) ? FileNode::findById((string) $value) : null;
		if (!$node || (go()->getUserId() && !$node->hasPermissionLevel(Acl::LEVEL_READ))) {
			// the same for both, so it doesn't tell which IDs exist
			$model->setValidationError("customFields." . $field->databaseName, ErrorCode::NOT_FOUND);
			return false;
		}
		return true;
	}

	/**
	 * The path, or empty when the user may not read the file
	 */
	public function dbToText($value, CustomFieldsModel $values, $entity): string
	{
		$node = empty($value) ? null : FileNode::findById((string) $value);
		if (!$node) {
			return "";
		}
		try {
			$files = FilesService::get();
			return $node->isDirectory() ? $files->folderPath((int) $node->id) : $files->path((int) $node->id);
		} catch (NotFound|Forbidden) {
			return "";
		}
	}

	/**
	 * @param mixed $value The path
	 * @return mixed The ID of the node, or null
	 */
	public function textToDb($value, CustomFieldsModel $values, $entity)
	{
		$path = trim((string) $value, " /");
		if ($path === '') {
			return null;
		}
		$files = FilesService::get();
		try {
			return $files->findFileByPath($path)->id;
		} catch (NotFound|Forbidden) {
		}
		try {
			return $files->findFolderByPath($path)->id;
		} catch (NotFound|Forbidden) {
			return null;
		}
	}

	/**
	 * Filter on the name of the file, of the files that the user may read
	 */
	public function defineFilter(Filters $filters): void
	{
		$filters->addText($this->field->databaseName, function (Criteria $criteria, $comparator, $value, Query $query) {
			$this->joinCustomFieldsTable($query);
			$nodes = FileNode::applyAclToQuery(FileNode::find(['id'], true)->selectSingleValue('node.id')->where('node.name', $comparator, $value));
			$criteria->where('customFields.' . $this->field->databaseName, 'IN', $nodes);
		});
	}
}
