<?php

namespace go\modules\legacy\lists;

use go\modules\business\ModuleTablesTrait;
use go\modules\legacy\PermissionFixturesTrait;
use GO\Base\Model\Acl;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use GO\Lists\Controller\FieldController;
use GO\Lists\Controller\FieldOptionController;
use GO\Lists\Controller\MetaController;
use GO\Lists\Controller\RecordController;
use GO\Lists\Model\Field;
use GO\Lists\Model\FieldOption;
use GO\Lists\Model\ListModel;
use GO\Lists\Model\ListObject;
use GO\Lists\Model\Meta;
use GO\Lists\Model\Record;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../fixtures/PermissionFixturesTrait.php';

/**
 * Only a list has an ACL. Its fields and options, the lists of an item, their records and values have the permissions
 * of the list: reading them requires read permission, changing them write permission.
 */
class ListPermissionTest extends TestCase
{
	use ModuleTablesTrait;
	use PermissionFixturesTrait;

	private static \go\core\model\User $owner;
	/** @var \go\core\model\User May read the list and the item */
	private static \go\core\model\User $reader;
	/** @var \go\core\model\User Has no permissions on the list */
	private static \go\core\model\User $other;
	private static ListObject $list;
	private static ListObject $otherList;
	private static Field $field;
	private static Field $otherField;
	private static FieldOption $option;
	private static Folder $ownerHome;
	private static File $file;
	private static ListModel $listModel;
	private static Record $record;

	/** @var \GO\Base\Db\ActiveRecord[] Removed after each test */
	private array $created = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(ListObject::class) || !\GO::modules()->isInstalled('files')) {
			self::markTestSkipped('The lists and files modules are required');
		}

		self::startPermissionFixtures();
		try {
			self::installModuleTables(null, 'lists', dirname(__DIR__, 5) . '/www/promodules/lists/install/install.sql');

			self::$owner = self::createUser('listowner');
			self::$reader = self::createUser('listreader');
			self::$other = self::createUser('listother');

			// the users have no permissions on the module, so only an administrator can make a list
			self::actAsAdmin();
			self::$list = self::createList('Test list', self::$owner);
			self::$list->acl->addGroup(self::groupOf(self::$reader), Acl::READ_PERMISSION);
			self::$otherList = self::createList('List of other user', self::$other);

			self::actAs(self::$other->id);
			self::$otherField = self::createField(self::$otherList);

			self::actAs(self::$owner->id);
			self::$field = self::createField(self::$list);
			self::$option = new FieldOption();
			self::$option->field_id = self::$field->id;
			self::$option->value = 'Option';
			self::$option->order = 0;
			self::$option->save();

			self::$ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			$shared = self::$ownerHome->addFolder('shared');
			$shared->setNewAcl(self::$owner->id)->addGroup(self::groupOf(self::$reader), Acl::READ_PERMISSION);
			$shared->save();
			file_put_contents($shared->fsFolder->path() . '/item.txt', 'item');
			self::$file = $shared->addFile('item.txt', true);

			self::$listModel = new ListModel();
			self::$listModel->model_id = self::$file->id;
			self::$listModel->model_type_id = File::model()->modelTypeId();
			self::$listModel->list_id = self::$list->id;
			self::$listModel->name = 'List of the file';
			self::$listModel->save();

			self::$record = new Record();
			self::$record->list_model_id = self::$listModel->id;
			self::$record->save();

			$meta = new Meta();
			$meta->record_id = self::$record->id;
			$meta->field_id = self::$field->id;
			$meta->value = 'secret value';
			$meta->save();
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAsAdmin();
		\GO::$ignoreAclPermissions = true;
		try {
			foreach (['list', 'otherList', 'ownerHome'] as $prop) {
				if (isset(self::$$prop)) {
					self::$$prop->delete(true);
				}
			}
		} finally {
			self::uninstallModuleTables();
			self::stopPermissionFixtures();
		}
	}

	protected function tearDown(): void
	{
		self::actAsAdmin();
		$_REQUEST = [];
		foreach (array_reverse($this->created) as $model) {
			$model->delete(true);
		}
	}

	private static function createList(string $name, \go\core\model\User $owner): ListObject
	{
		$list = new ListObject();
		$list->name = $name;
		$list->save();
		$list->acl->addGroup(self::groupOf($owner), Acl::MANAGE_PERMISSION);
		return $list;
	}

	private static function createField(ListObject $list): Field
	{
		$field = new Field();
		$field->list_id = $list->id;
		$field->name = 'Name';
		$field->type = Field::FIELDTYPE_TEXT;
		$field->order = 0;
		$field->save();
		return $field;
	}

	public static function usersWithoutWritePermission(): array
	{
		return ['no permission' => ['other'], 'read permission' => ['reader']];
	}

	#[DataProvider('usersWithoutWritePermission')]
	public function testFieldsCantBeChangedWithoutWritePermissionOnList(string $user): void
	{
		self::actAs(self::$$user->id);

		$this->assertDenied(fn() => self::createField(self::$list), 'Adding a field');
		$this->assertDenied(function () {
			$field = Field::model()->findByPk(self::$field->id);
			$field->name = 'Changed';
			$field->save();
		}, 'Changing a field');
		$this->assertDenied(fn() => Field::model()->findByPk(self::$field->id)->delete(), 'Deleting a field');

		$this->assertDenied(function () {
			$option = new FieldOption();
			$option->field_id = self::$field->id;
			$option->value = 'Injected';
			$option->order = 1;
			$option->save();
		}, 'Adding an option');
		$this->assertDenied(fn() => FieldOption::model()->findByPk(self::$option->id)->delete(), 'Deleting an option');
	}

	public function testFieldCantBeMovedOutOfListOfOtherUser(): void
	{
		self::actAs(self::$other->id);

		// write permission on the new list isn't enough
		$this->assertDenied(function () {
			$field = Field::model()->findByPk(self::$field->id, false, true);
			$field->list_id = self::$otherList->id;
			$field->save();
		}, 'Moving a field to an own list');
	}

	#[DataProvider('usersWithoutWritePermission')]
	public function testRecordsCantBeChangedWithoutWritePermissionOnList(string $user): void
	{
		self::actAs(self::$$user->id);

		$this->assertDenied(function () {
			$record = new Record();
			$record->list_model_id = self::$listModel->id;
			$record->save();
		}, 'Adding a record');
		$this->assertDenied(fn() => Record::model()->findByPk(self::$record->id)->delete(), 'Deleting a record');

		$this->assertDenied(function () {
			$meta = Meta::model()->findByPk(['record_id' => self::$record->id, 'field_id' => self::$field->id]);
			$meta->value = 'Changed';
			$meta->save();
		}, 'Changing a value');

		$this->assertDenied(function () {
			$listModel = ListModel::model()->findByPk(self::$listModel->id);
			$listModel->name = 'Changed';
			$listModel->save();
		}, 'Changing the list of an item');
		$this->assertDenied(fn() => ListModel::model()->findByPk(self::$listModel->id)->delete(), 'Deleting the list of an item');
	}

	public static function stores(): array
	{
		return [
			'fields' => [FieldController::class, fn() => ['list_id' => self::$list->id]],
			'options' => [FieldOptionController::class, fn() => ['field_id' => self::$field->id]],
			'records' => [RecordController::class, fn() => ['list_model_id' => self::$listModel->id]],
			'values' => [MetaController::class, fn() => ['record_id' => self::$record->id]],
		];
	}

	#[DataProvider('stores')]
	public function testStoresAreNotReadWithoutReadPermissionOnList(string $controller, callable $params): void
	{
		self::actAs(self::$other->id);
		$this->assertDenied(fn() => $this->callAction(new $controller(), 'actionStore', [$params()]), 'Reading the store');

		self::actAs(self::$reader->id);
		$response = json_decode($this->callAction(new $controller(), 'actionStore', [$params()]), true);
		$this->assertCount(1, $response['results']);
	}

	public function testRecordCantBeDeletedThroughStoreWithReadPermission(): void
	{
		self::actAs(self::$reader->id);
		$this->callAction(new RecordController(), 'actionStore', [[
			'list_model_id' => self::$listModel->id,
			'delete_keys' => json_encode([self::$record->id])
		]]);

		$this->assertNotEmpty(Record::model()->findByPk(self::$record->id));
	}

	public function testValueMustBeOfFieldOfTheList(): void
	{
		// write permission on the record, but the field is of the list of the owner
		self::actAsAdmin();
		$listModel = new ListModel();
		$listModel->model_id = self::$file->id;
		$listModel->model_type_id = File::model()->modelTypeId();
		$listModel->list_id = self::$otherList->id;
		$listModel->name = 'Other list of the file';
		$this->assertTrue($listModel->save());
		$this->created[] = $listModel;
		$record = new Record();
		$record->list_model_id = $listModel->id;
		$this->assertTrue($record->save());
		$this->created[] = $record;

		$this->assertDenied(function () use ($record) {
			$meta = new Meta();
			$meta->record_id = $record->id;
			$meta->field_id = self::$field->id;
			$meta->value = 'x';
			$meta->save();
		}, 'Saving a value for a field of another list');
	}

	public function testRecordGetsTheListOfItsItem(): void
	{
		self::actAs(self::$owner->id);

		$record = new Record();
		$record->list_model_id = self::$listModel->id;
		// from the request
		$record->list_id = self::$otherList->id;
		$_REQUEST = ['meta_' . self::$field->id => 'value'];
		$this->assertTrue($record->save());
		$this->created[] = $record;

		$this->assertEquals(self::$list->id, Record::model()->findByPk($record->id)->list_id);
		$this->assertSame('value', Meta::model()->findByPk(['record_id' => $record->id, 'field_id' => self::$field->id])->value);
	}

	/**
	 * The names of lists, fields and options are put in a script for the page
	 */
	public function testNamesCantBreakOutOfTheScript(): void
	{
		self::actAsAdmin();
		$payload = '"+alert(1)+"</script><img src=x onerror=alert(2)>';

		$list = self::createList($payload, self::$owner);
		$this->created[] = $list;
		$field = new Field();
		$field->list_id = $list->id;
		$field->name = $payload;
		$field->type = Field::FIELDTYPE_SELECT;
		$field->order = 0;
		$this->assertTrue($field->save());
		$option = new FieldOption();
		$option->field_id = $field->id;
		$option->value = $payload;
		$option->order = 0;
		$this->assertTrue($option->save());

		$GO_SCRIPTS_JS = '';
		require dirname(__DIR__, 5) . '/www/promodules/lists/scripts.inc.php';

		$this->assertStringContainsString('list_id: ' . $list->id, $GO_SCRIPTS_JS);
		$this->assertStringNotContainsString('+alert(1)+"', $GO_SCRIPTS_JS);
		$this->assertStringNotContainsString('</script>', $GO_SCRIPTS_JS);
		$this->assertStringNotContainsString('<img', $GO_SCRIPTS_JS);
	}

	public function testOwnerCanChangeFields(): void
	{
		self::actAs(self::$owner->id);

		$field = self::createField(self::$list);
		$this->created[] = $field;
		$field->name = 'Renamed';
		$this->assertTrue($field->save());
	}
}
