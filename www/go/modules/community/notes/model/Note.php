<?php
namespace go\modules\community\notes\model;

use GO\Base\Util\StringHelper;
use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\db\Query as DbQuery;
use go\core\fs\Blob;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\orm\CustomFieldsTrait;
use go\core\orm\SearchableTrait;
use go\core\util\ArrayObject;
use go\core\util\DateTime;
use go\core\util\Markdown;
use go\core\validate\ErrorCode;
use go\modules\community\notes\convert\Spreadsheet;

class Note extends AclItemEntity {

	const TYPE_HTML = 'html';
	const TYPE_MARKDOWN = 'markdown';

	/**
	 * The Entity ID
	 */
	public ?string $id;

	/** Title of the note */
	public string $name;
	/** Text of the note, in the format of "type". Content that starts with "{ENCRYPTED}" is encrypted in the browser and can't be read without the user's password. */
	public string $content;

	/**
	 * Content type. "html" or "markdown". Markdown is rendered by the client. It can't be changed for existing notes.
	 */
	public string $type = self::TYPE_HTML;
	/** ID of the note book the note is in. Use NoteBook/query to find the note books. */
	public string $noteBookId;

	public ?\DateTimeInterface $createdAt;

	public ?\DateTimeInterface $modifiedAt;
	public ?string $createdBy;
	public ?string $modifiedBy;
	public ?string  $filesFolderId;
	public ?string $password;

	/**
	 * IDs of the categories of the note. See NoteCategory/query. Personal categories of other users can be in here too.
	 *
	 * @var string[]
	 */
	public array $categoryIds = [];
	
	use CustomFieldsTrait;
	use SearchableTrait;

	/**
	 *
	 * @var string[]
	 */
	protected array $images = [];
	
	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
						->addTable("notes_note", "n")
						->addScalar('images', 'notes_note_image', ['id' => 'noteId'])
						->addScalar('categoryIds', 'notes_note_category', ['id' => 'noteId']);
	}

	protected static function aclEntityClass(): string
	{
		return NoteBook::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['noteBookId' => 'id'];
	}

	protected function getSearchDescription(): string
	{
		$text = $this->type == self::TYPE_MARKDOWN ? Markdown::toText($this->content) : strip_tags(str_replace(">", "> ",$this->content));
		return preg_replace("/\s+/", " ", $text);
	}

	public function title(): string
	{
		return $this->name;
	}

	/**
	 * Return columns to search on with the 'text' filter. {@see filter()}
	 * 
	 * @return string[]
	 */
	protected static function textFilterColumns(): array
	{
		return ['name', 'content'];
	}
	
	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
						->add('noteBookId', function(Criteria $criteria, $value) {
							if(!empty($value)) {
								$criteria->where(['noteBookId' => $value]);
							}
						})
						->add('inCategories', function(Criteria $criteria, $value) {
							if(!empty($value)) {
								// Not a join, because a note with more than one of the categories would be returned twice
								$criteria->where('n.id', 'IN', (new DbQuery())
									->select('noteId')
									->from('notes_note_category')
									->where(['categoryId' => $value]));
							}
						})
						->describe("Notes with at least one of these category IDs", ['type' => 'array', 'items' => ['type' => 'string']])
						->addText('name', function(Criteria $criteria, $comparator, $value, Query $query) {
							$criteria->andWhere('name', $comparator, $value);
						})
						->addText('content', function(Criteria $criteria, $comparator, $value, Query $query) {
							$criteria->andWhere('content', $comparator, $value);
						});
	}

	

	protected function internalValidate()
	{
		if(!in_array($this->type, [self::TYPE_HTML, self::TYPE_MARKDOWN], true)) {
			$this->setValidationError('type', ErrorCode::INVALID_INPUT, "Type must be 'html' or 'markdown'");
		} else if(!$this->isNew() && $this->isModified(['type'])) {
			$this->setValidationError('type', ErrorCode::INVALID_INPUT, "The type of an existing note can't be changed");
		}

		// Markdown is rendered and sanitized by the client. Sanitizing it as HTML would break it.
		if($this->type == self::TYPE_HTML && $this->isModified(['content'])) {
			// Removes scripts and event handlers. Text that only mentions a script, like "&lt;script&gt;", is allowed.
			$this->content = StringHelper::sanitizeHtml($this->content, false);
		}

		if($this->isModified(['categoryIds', 'noteBookId'])) {
			$this->validateCategories();
		}

		parent::internalValidate();
	}


	/**
	 * Remove the categories of other note books and check that the user can read the categories that are added
	 *
	 * Categories that the note already has are kept, also when the user can't read them because they are the personal
	 * categories of another user.
	 */
	private function validateCategories(): void
	{
		$this->categoryIds = array_values(array_unique(array_map('strval', $this->categoryIds)));
		if(empty($this->categoryIds)) {
			return;
		}

		$old = $this->isNew() ? [] : array_map('strval', $this->getOldValue('categoryIds') ?? []);
		$keep = [];
		foreach($this->categoryIds as $id) {
			$category = Category::findById($id);
			if(!$category || (!in_array($id, $old, true) && !$category->hasPermissionLevel())) {
				$this->setValidationError('categoryIds', ErrorCode::NOT_FOUND, "Category not found");
				return;
			}
			$noteBookId = $category->getNoteBookId();
			if(!isset($noteBookId) || $noteBookId == $this->noteBookId) {
				$keep[] = $id;
			}
		}
		$this->categoryIds = $keep;
	}

	/**
	 * Names of the categories that the current user can read
	 *
	 * @return string[]
	 */
	public function categoryNames(): array
	{
		if(empty($this->categoryIds)) {
			return [];
		}

		$query = Category::find(['name'])
			->where('category.id', 'IN', $this->categoryIds)
			->orderBy(['category.name' => 'ASC']);

		return array_map(fn(Category $c) => $c->name, Category::applyAclToQuery($query)->all());
	}

	protected function internalSave(): bool
	{
		$this->images = Blob::parse($this->content, true);
		return parent::internalSave();
	}


	/**
	 * @inheritDoc
	 */
	public static function converters(): array
	{
		return array_merge(parent::converters(), [Spreadsheet::class]);
	}

	public static function sort(Query $query, ArrayObject $sort): Query
	{
		if (isset($sort['creator/name'])) {
			$query->join('core_user', 'creator', 'creator.id = n.createdBy', 'LEFT');
			$sort->renameKey('creator/name', 'creator.displayName');
		}

		if (isset($sort['modifier/name'])) {
			$query->join('core_user', 'modifier', 'modifier.id = n.modifiedBy', 'LEFT');
			$sort->renameKey('modifier/name', 'modifier.displayName');
		}

		return parent::sort($query, $sort);
	}
}
