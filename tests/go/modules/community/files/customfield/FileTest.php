<?php

namespace go\modules\community\files\customfield;

use go\core\model\Acl;
use go\core\model\Field;
use go\core\model\FieldSet;
use go\core\model\User;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileNodeTestCase;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;

/**
 * The custom field type "File", on a note
 */
class FileTest extends FileNodeTestCase
{
	private static ?string $fieldSetId = null;
	private static ?string $noteBookId = null;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			$fieldSet = new FieldSet();
			$fieldSet->name = 'filetype';
			$fieldSet->setEntity('Note');
			self::assertTrue($fieldSet->save(), $fieldSet->getValidationErrorsAsString());
			self::$fieldSetId = $fieldSet->id;
			$field = new Field();
			$field->fieldSetId = $fieldSet->id;
			$field->name = $field->databaseName = 'cfFile';
			$field->type = 'File';
			self::assertTrue($field->save(), $field->getValidationErrorsAsString());
			self::reloadFields();

			$book = new NoteBook();
			$book->name = 'filetype';
			$book->setAcl([
				self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
				self::$stranger->getPersonalGroup()->id => Acl::LEVEL_WRITE
			]);
			self::assertTrue($book->save(), $book->getValidationErrorsAsString());
			self::$noteBookId = $book->id;
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$noteBookId) {
			NoteBook::delete(['id' => self::$noteBookId]);
		}
		if (self::$fieldSetId) {
			FieldSet::delete(['id' => self::$fieldSetId]);
		}
		self::reloadFields();
		parent::tearDownAfterClass();
	}

	/**
	 * A request has the filters of the fields that exist when it starts. This process may have them from other tests.
	 */
	private static function reloadFields(): void
	{
		go()->rebuildCache();
		$property = new \ReflectionProperty(\go\core\orm\Entity::class, 'filters');
		$filters = $property->getValue();
		unset($filters[Note::class]);
		$property->setValue(null, $filters);
	}

	private function note(mixed $file = null, bool $asText = false): Note
	{
		$note = new Note();
		$note->setValues(['noteBookId' => self::$noteBookId, 'name' => 'note', 'content' => 'note']);
		$note->setCustomFields(['cfFile' => $file], $asText);
		self::assertTrue($note->save(), $note->getValidationErrorsAsString());
		return $note;
	}

	private static function value(string $noteId): ?string
	{
		return Note::findById($noteId)->getCustomFields()->cfFile;
	}

	private function setAs(User $user, Note $note, array $values): array
	{
		// the module is shared with internal users only, the check of the field is what's tested here
		self::actAs((int) $user->id);
		try {
			$note = Note::findById($note->id);
			$note->setValues($values);
			$note->save();
			return $note->getValidationErrors();
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	public function testItRefersToTheFileAlsoAfterARename(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$note = $this->note($id);
		$file = FileNode::findById($id);
		$file->name = 'b.txt';
		$this->assertTrue($file->save(), $file->getValidationErrorsAsString());

		$this->assertSame($id, self::value($note->id));
		$this->assertSame($this->root->name . '/b.txt', Note::findById($note->id)->getCustomFields(true)->cfFile);
	}

	public function testItIsEmptyWhenTheFileIsDeleted(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$note = $this->note($id);
		FileNode::delete(['id' => $id]);
		FileNode::deleteInternal(['id' => $id]);
		$this->assertNull(self::value($note->id));
	}

	public function testAUserCanOnlyReferToAFileThatTheUserMayRead(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$note = $this->note();
		$this->assertArrayHasKey('customFields.cfFile', $this->setAs(self::$stranger, $note, ['customFields' => ['cfFile' => $id]]));
		$this->assertNull(self::value($note->id));

		$this->assertSame([], $this->setAs(self::$writer, $note, ['customFields' => ['cfFile' => $id]]));
		$this->assertSame($id, self::value($note->id));
	}

	public function testAUserWithoutAccessToTheFileKeepsItButDoesNotSeeThePath(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$note = $this->note($id);
		$this->assertSame([], $this->setAs(self::$stranger, $note, ['name' => 'other', 'customFields' => ['cfFile' => $id]]));
		$this->assertSame($id, self::value($note->id));

		self::actAs((int) self::$stranger->id);
		$this->assertSame('', Note::findById($note->id)->getCustomFields(true)->cfFile);
	}

	public function testAFileThatDoesNotExistIsRefused(): void
	{
		$note = $this->note();
		foreach (['99999999', 'users/admin/a.txt'] as $value) {
			$this->assertArrayHasKey('customFields.cfFile', $this->setAs(self::$writer, $note, ['customFields' => ['cfFile' => $value]]), $value);
		}
	}

	public function testAnImportFindsItByPath(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->assertSame($id, self::value($this->note($this->root->name . '/a.txt', true)->id));
		$this->assertSame($this->root->id, self::value($this->note($this->root->name, true)->id));
		$this->assertNull(self::value($this->note($this->root->name . '/none.txt', true)->id));
	}

	public function testTheFilterFindsTheNameOfAReadableFile(): void
	{
		$name = uniqid('cf') . '.txt';
		$note = $this->note($this->file($name, $this->root->id));
		$this->note($this->file('other.txt', $this->root->id));
		$find = fn() => Note::find()->filter(['cfFile' => $name])->selectSingleValue('n.id')->all();
		$this->assertEquals([$note->id], $find());
		self::actAs((int) self::$stranger->id);
		$this->assertSame([], $find());
	}
}
