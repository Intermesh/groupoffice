<?php

namespace go\modules\community\notes\model;

use go\core\db\Criteria;
use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\model\Module;
use go\core\model\User;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\Color;
use go\core\validate\ErrorCode;

/**
 * Category for notes
 *
 * There are three kinds:
 *
 * - Global: no owner and no note book. Everybody can use it. Only users with the "mayChangeCategories" right can change it.
 * - Note book: everybody who can read the note book can use it. Users who may manage the note book can change it.
 * - Personal: only visible to the owner.
 */
class Category extends Entity
{
	public ?string $id;

	/** Name of the category */
	public string $name;

	/** Hexadecimal color without the leading #. For example "FF0000" */
	public ?string $color = null;

	/** The user of a personal category. NULL for global and note book categories. */
	protected ?string $ownerId = null;

	/** The note book this category belongs to. NULL for global and personal categories. */
	protected ?string $noteBookId = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable("notes_category", "category");
	}

	protected function init()
	{
		parent::init();

		if ($this->isNew()) {
			$this->ownerId = go()->getUserId();
		}
	}

	public static function getClientName(): string
	{
		return "NoteCategory";
	}

	/**
	 * The user of a personal category. NULL for global and note book categories.
	 */
	public function getOwnerId(): ?string
	{
		return $this->ownerId;
	}

	/**
	 * The note book this category belongs to. NULL for global and personal categories.
	 */
	public function getNoteBookId(): ?string
	{
		return $this->noteBookId;
	}

	/**
	 * Make this a category of a note book. With NULL a note book category becomes a personal category.
	 */
	public function setNoteBookId(?string $noteBookId): void
	{
		if (!empty($noteBookId)) {
			$this->noteBookId = $noteBookId;
			$this->ownerId = null;
		} else if (isset($this->noteBookId)) {
			$this->noteBookId = null;
			$this->ownerId = go()->getUserId();
		}
	}

	/**
	 * True when everybody can use this category
	 */
	public function getIsGlobal(): bool
	{
		return !isset($this->noteBookId) && !isset($this->ownerId);
	}

	/**
	 * Make this a global category, or make a global category personal
	 */
	public function setIsGlobal(bool $isGlobal): void
	{
		if ($isGlobal) {
			$this->noteBookId = null;
			$this->ownerId = null;
		} else if ($this->getIsGlobal()) {
			$this->ownerId = go()->getUserId();
		}
	}

	protected function internalValidate()
	{
		if ($this->isModified(['color']) && !empty($this->color) && !Color::isHex($this->color)) {
			$this->setValidationError('color', ErrorCode::MALFORMED, 'Color must be a hexadecimal value');
		}

		parent::internalValidate();
	}

	protected function internalGetPermissionLevel(): int
	{
		$userId = go()->getUserId();
		if (!isset($userId)) {
			return 0;
		}

		if (isset($this->noteBookId)) {
			$noteBook = NoteBook::findById($this->noteBookId);
			$level = $noteBook ? $noteBook->getPermissionLevel() : 0;
			if ($level < Acl::LEVEL_READ) {
				return 0;
			}
			return $level >= Acl::LEVEL_MANAGE ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ;
		}

		if (isset($this->ownerId)) {
			return $this->ownerId == $userId ? Acl::LEVEL_MANAGE : 0;
		}

		return self::mayChangeGlobal() ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ;
	}

	private static function mayChangeGlobal(?int $userId = null): bool
	{
		return !empty(Module::findByName('community', 'notes')->getUserRights($userId)->mayChangeCategories);
	}

	/**
	 * Must select the same categories as {@see internalGetPermissionLevel()}
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$write = $level > Acl::LEVEL_READ;
		$alias = $query->getTableAlias();

		$noteBooks = NoteBook::find();
		NoteBook::applyAclToQuery($noteBooks, $write ? Acl::LEVEL_MANAGE : Acl::LEVEL_READ, $userId, $groups);
		$noteBooks->select('nb.id')->groupBy([]);

		$criteria = (new Criteria())
			->where($alias . '.ownerId', '=', $userId ?? go()->getUserId())
			->orWhere($alias . '.noteBookId', 'IN', $noteBooks);

		if (!$write || self::mayChangeGlobal($userId)) {
			$criteria->orWhere((new Criteria())
				->where($alias . '.ownerId', 'IS', null)
				->andWhere($alias . '.noteBookId', 'IS', null));
		}

		return $query->andWhere($criteria);
	}

	protected static function textFilterColumns(): array
	{
		return ['name'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('inNoteBooks', function (Criteria $criteria, $value) {
				if (empty($value)) {
					// No note books means no categories of note books
					$criteria->where('1 = 0');
					return;
				}
				$criteria->where('category.noteBookId', 'IN', (array) $value);
			})
			->describe("Categories of these note book IDs", ['type' => 'array', 'items' => ['type' => 'string']])
			->add('mine', function (Criteria $criteria, $value) {
				// The name is the same as in the calendar: the personal categories of the user and the global ones
				if (!$value) {
					$criteria->where('category.noteBookId', 'IS NOT', null);
					return;
				}

				$criteria->where('category.noteBookId', 'IS', null)
					->andWhere((new Criteria())
						->where('category.ownerId', 'IS', null)
						->orWhere('category.ownerId', '=', go()->getUserId()));
			})
			->describe("True for the personal categories of the current user and the global categories, false for the categories of note books", ['type' => 'boolean']);
	}
}
