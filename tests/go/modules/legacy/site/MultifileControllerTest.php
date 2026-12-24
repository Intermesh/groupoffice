<?php
namespace go\modules\legacy\site;

use GO\Base\Exception\AccessDenied;
use GO\Site\Controller\MultifileController;
use go\core\model\Field;
use go\core\model\FieldSet;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\FolderInfo;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/SiteTrait.php';

/**
 * The multi file field of the site module lists and adds files by id. The user needs permission on the website and only
 * files the user may read can be listed or added.
 */
class MultifileControllerTest extends TestCase
{
	use SiteTrait;

	private FolderInfo $folder;
	private FileInfo $file;
	private FieldSet $fieldSet;
	private Field $field;

	protected function setUp(): void
	{
		$this->setUpSites();

		// Registers the entity
		\GO\Site\Model\Content::entityType();
		$this->fieldSet = new FieldSet();
		$this->fieldSet->setValues(['name' => 'Multifile', 'entity' => 'Content']);
		$this->assertTrue($this->fieldSet->save(), $this->fieldSet->getValidationErrorsAsString());
		$this->field = new Field();
		$this->field->setValues(['fieldSetId' => $this->fieldSet->id, 'name' => 'Files', 'databaseName' => uniqid('files'), 'type' => 'Text']);
		$this->assertTrue($this->field->save(), $this->field->getValidationErrorsAsString());

		$this->actAs($this->users['writer']->id);
		$this->folder = FilesService::get()->homeFolder((int) $this->users['writer']->id);
		$this->file = FilesService::get()->add($this->folder->id, 'private', 'private.txt');
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);

		go()->getDbConnection()->insert('site_multifile_files', $this->params() + ['file_id' => $this->file->id])->execute();
	}

	protected function tearDown(): void
	{
		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		FilesService::system()->deleteFolders([$this->folder->id]);
		FieldSet::delete(['id' => $this->fieldSet->id]);
		$this->tearDownSites();
	}

	private function params(int $site = 0): array
	{
		return ['model_id' => $this->contents[$site]->id, 'field_id' => $this->field->id];
	}

	private function store(string $user, array $params = []): array
	{
		$response = $this->runAction($user, MultifileController::class, 'Store', $params + $this->params());
		return array_map('intval', array_column($response['results'], 'id'));
	}

	public function testOnlyReadableFilesAreListed(): void
	{
		$this->assertContains((int) $this->file->id, $this->store('writer'));
		$this->assertNotContains((int) $this->file->id, $this->store('reader'));
	}

	public function testOnlyReadableFilesCanBeAdded(): void
	{
		$acl = \go\core\model\Acl::findById($this->sites[0]->acl_id);
		$acl->addGroup($this->users['none']->getPersonalGroup()->id, \go\core\model\Acl::LEVEL_DELETE);
		$this->assertTrue($acl->save());

		$this->expectException(AccessDenied::class);
		$this->store('none', ['addFileStorageFilesById' => json_encode([$this->file->id])]);
	}

	public function testUserWithoutAccessCannotList(): void
	{
		$this->expectException(AccessDenied::class);
		$this->store('none');
	}

	public function testReaderCannotDeleteOrSort(): void
	{
		foreach ([
			['Store', $this->params() + ['delete_keys' => json_encode([$this->file->id])]],
			['SaveSort', ['sort' => json_encode([$this->params() + ['file_id' => $this->file->id, 'sort_index' => 5]])]],
		] as [$action, $params]) {
			try {
				$this->runAction('reader', MultifileController::class, $action, $params);
				$this->fail('A reader used ' . $action);
			} catch (AccessDenied $e) {
			}
		}
		$this->assertSame([(int) $this->file->id], $this->store('writer'));
	}

	public function testWriterCanAddAndDelete(): void
	{
		$this->assertSame([(int) $this->file->id], $this->store('writer', $this->params(1) + ['addFileStorageFilesById' => json_encode([$this->file->id])]));
		$this->assertSame([], $this->store('writer', ['delete_keys' => json_encode([$this->file->id])]));
	}
}
