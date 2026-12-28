<?php


namespace go\modules\community\notes\convert;

use go\core\data\convert;
use go\modules\community\notes\model\Category;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use go\modules\community\tasks\model\TaskList;


class Spreadsheet extends convert\Spreadsheet
{
	public static $excludeHeaders = [ 'password', 'images', 'categoryIds'];

	protected function init() {
		parent::init();
		$this->addColumn('notebook', go()->t('Notebook', 'community', 'notes'));
		$this->addColumn('categories', go()->t('Categories'));
	}
	protected function exportNotebook(Note $note) {
		$nb = NoteBook::findById($note->noteBookId, ['name']);
		return $nb->name;
	}

	protected function importNotebook(Note $note, $value, array $values) {
		$nb = NoteBook::find(['id'])->where('name', '=', $value)->single();
		if($nb) {
			$note->noteBookId = $nb->id;
		}
	}

	protected function exportCategories(Note $note): string
	{
		return implode(static::$multipleDelimiter, $note->categoryNames());
	}

	/**
	 * Only existing categories that the user can read are set. The note removes categories of other note books on save.
	 */
	protected function importCategories(Note $note, $value, array $values): void
	{
		$names = array_filter(array_map('trim', explode(static::$multipleDelimiter, (string) $value)));
		if(empty($names)) {
			return;
		}

		$query = Category::find(['id'])->where('category.name', 'IN', $names);
		$note->categoryIds = array_map(fn(Category $c) => $c->id, Category::applyAclToQuery($query)->all());
	}

}