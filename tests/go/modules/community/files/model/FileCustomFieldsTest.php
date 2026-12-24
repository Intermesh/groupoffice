<?php

namespace go\modules\community\files\model;

use go\core\db\Query;
use go\core\model\Field;
use go\core\model\FieldSet;
use go\core\model\User;

/**
 * Custom fields of files and folders: who may change them, and what happens to them when a file is copied or found
 */
class FileCustomFieldsTest extends FileNodeTestCase
{
	private static ?string $fieldSetId = null;

	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();
		self::actAs(User::ID_SUPER_ADMIN);
		$fieldSet = new FieldSet();
		$fieldSet->name = 'filecustomfields';
		$fieldSet->setEntity('FileNode');
		$fieldSet->setFilter(['@type' => FileNode::TYPE_FILE]);
		self::assertTrue($fieldSet->save(), $fieldSet->getValidationErrorsAsString());
		self::$fieldSetId = $fieldSet->id;
		try {
			self::addField('cfClient', 'Text');
			self::addField('cfNumber', 'Text', true);
			self::reloadFields();
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		FieldSet::delete(['id' => self::$fieldSetId]);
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
		unset($filters[FileNode::class]);
		$property->setValue(null, $filters);
	}

	private static function addField(string $name, string $type, bool $unique = false): void
	{
		$field = new Field();
		$field->fieldSetId = self::$fieldSetId;
		$field->name = $field->databaseName = $name;
		$field->type = $type;
		$field->setUnique($unique);
		self::assertTrue($field->save(), $field->getValidationErrorsAsString());
	}

	private function fileWith(array $values, string $name = 'contract.txt'): FileNode
	{
		$file = FileNode::findById($this->file($name, $this->root->id));
		$file->setCustomFields($values);
		self::assertTrue($file->save(), $file->getValidationErrorsAsString());
		return $file;
	}

	private function update(User $user, FileNode $file, array $values): array
	{
		return $this->call($user->id, 'FileNode/set', ['update' => [$file->id => ['customFields' => $values]]]);
	}

	private static function client(string $id): ?string
	{
		return FileNode::findById($id)->getCustomFields()->cfClient;
	}

	public function testAWriterChangesThemAndClientsGetTheChange(): void
	{
		$file = $this->fileWith(['cfClient' => 'Acme']);
		$state = $this->call(self::$writer->id, 'FileNode/get', ['ids' => []])['state'];

		$response = $this->update(self::$writer, $file, ['cfClient' => 'Smith']);
		$this->assertArrayHasKey($file->id, (array) $response['updated']);
		$this->assertSame('Smith', self::client($file->id));
		$this->assertContains($file->id, $this->call(self::$writer->id, 'FileNode/changes', ['sinceState' => $state])['updated']);
		$node = $this->call(self::$writer->id, 'FileNode/get', ['ids' => [$file->id], 'properties' => ['customFields']])['list'][0];
		$this->assertSame('Smith', json_decode(json_encode($node), true)['customFields']['cfClient']);
	}

	public function testAReaderDoesNotChangeThem(): void
	{
		$file = $this->fileWith(['cfClient' => 'Acme']);
		$response = $this->update(self::$reader, $file, ['cfClient' => 'Smith']);
		$this->assertSame('forbidden', $response['notUpdated'][$file->id]['type']);
		$this->assertSame('Acme', self::client($file->id));
	}

	public function testALockOfAnotherUserBlocksThem(): void
	{
		$file = $this->fileWith(['cfClient' => 'Acme']);
		$file->lock('lock-' . uniqid(), null, (int) self::$manager->id);
		$response = $this->update(self::$writer, $file, ['cfClient' => 'Smith']);
		$this->assertArrayHasKey($file->id, (array) $response['notUpdated']);
		$this->assertSame('Acme', self::client($file->id));
	}

	public function testFoldersHaveThemToo(): void
	{
		$folder = FileNode::findById($this->folder('folder'));
		$this->update(self::$writer, $folder, ['cfClient' => 'Acme']);
		$this->assertSame('Acme', self::client($folder->id));
	}

	public function testACopyHasThemExceptWhatMustBeUnique(): void
	{
		$folder = FileNode::findById($this->folder('folder'));
		$file = FileNode::findById($this->file('contract.txt', $folder->id));
		$file->setCustomFields(['cfClient' => 'Acme', 'cfNumber' => uniqid()]);
		$this->assertTrue($file->save(), $file->getValidationErrorsAsString());

		$copy = $folder->copyTo($this->root->id, 'copy');
		$copied = FileNode::findById(FileNode::findIdByName($copy->id, 'contract.txt'));
		$this->assertSame('Acme', $copied->getCustomFields()->cfClient);
		$this->assertNull($copied->getCustomFields()->cfNumber);
	}

	public function testMoreThanOneFileCanBeWithoutAValueThatMustBeUnique(): void
	{
		$number = uniqid();
		$this->fileWith(['cfNumber' => ''], 'a.txt');
		$this->fileWith(['cfNumber' => ''], 'b.txt');
		$this->fileWith(['cfNumber' => $number], 'c.txt');
		$file = FileNode::findById($this->file('d.txt', $this->root->id));
		$file->setCustomFields(['cfNumber' => $number]);
		$this->assertFalse($file->save());
		$this->assertTrue($file->hasValidationErrors());
	}

	public function testSearchAndFiltersFindThem(): void
	{
		$word = 'zq' . uniqid();
		$file = $this->fileWith(['cfClient' => $word]);
		$this->file('other.txt', $this->root->id);
		$this->assertSame([$file->id], $this->call(self::$reader->id, 'FileNode/query', ['filter' => ['cfClient' => $word]])['ids']);
		$search = (new Query())->selectSingleValue('id')->from('core_search')
			->where(['entityTypeId' => FileNode::entityType()->getId(), 'entityId' => $file->id])->single();
		$words = (new Query())->selectSingleValue('word')->from('core_search_word')->where('searchId', '=', $search)->all();
		$this->assertContains($word, $words);
	}
}
