<?php

namespace go\modules\community\files\model;

use go\core\event\Listeners;
use go\core\exception\Forbidden;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Permission;
use go\core\model\User;
use go\modules\community\files\migration\TemplateMigrator;
use go\modules\community\files\Module;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\NewDocument;
use ReflectionMethod;

/**
 * Templates for new documents: who may manage and use them, the documents that are made with them, and the templates of
 * the old modules
 */
class FileTemplateTest extends FileNodeTestCase
{
	/** @var string[] */
	private array $templateIds = [];

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if ($this->templateIds) {
			FileTemplate::delete(['id' => $this->templateIds]);
			$this->templateIds = [];
		}
		parent::tearDown();
	}

	private function blob(string $name, string $content, int $userId = User::ID_SUPER_ADMIN): string
	{
		$id = $this->blobId($content, $userId);
		go()->getDbConnection()->update('core_blob', ['name' => $name], ['id' => $id])->execute();
		return $id;
	}

	private function template(array $props = [], string $content = 'template content', string $fileName = 'letter.txt'): FileTemplate
	{
		$template = new FileTemplate();
		$template->setValues($props + ['name' => 'Letter', 'blobId' => $this->blob($fileName, $content . uniqid())]);
		$template->setAcl([
			self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ,
			self::$manager->getPersonalGroup()->id => Acl::LEVEL_READ,
		]);
		$this->assertTrue($template->save(), $template->getValidationErrorsAsString());
		$this->templateIds[] = $template->id;
		return $template;
	}

	public function testOnlyUsersWithTheRightAddTemplates(): void
	{
		$groupId = self::$manager->getPersonalGroup()->id;
		$module = Module::get()->getModel();
		$add = fn(User $user) => $this->call($user->id, 'FileTemplate/set', ['create' => ['t' => [
			'name' => 'Mine',
			'blobId' => $this->blob('Mine.docx', uniqid('mine'), $user->id)
		]]]);

		// another user, as the rights are kept during a request
		$set = $add(self::$writer);
		$this->assertArrayHasKey('t', $set['notCreated'] ?? [], json_encode($set));

		$module->permissions[$groupId] = (new Permission($module))->setRights(['mayManageTemplates' => true]);
		$this->assertTrue($module->save());
		try {
			$set = $add(self::$manager);
			$this->assertArrayHasKey('t', $set['created'] ?? [], json_encode($set));
			$this->templateIds[] = $id = $set['created']['t']['id'];
			$this->assertSame('docx', FileTemplate::findById($id)->getExtension());
			$get = $this->call(self::$reader->id, 'FileTemplate/get', ['ids' => [$id]]);
			$this->assertSame([$id], $get['notFound'], 'It is not shared');
		} finally {
			$module = \go\core\model\Module::findById($module->id);
			unset($module->permissions[$groupId]);
			$module->save();
		}
	}

	public function testReadersDoNotChangeTemplates(): void
	{
		$id = $this->template()->id;
		$rename = fn(User $user) => $this->call($user->id, 'FileTemplate/set', ['update' => [$id => ['name' => 'Changed']]]);
		$set = $rename(self::$reader);
		$this->assertArrayHasKey($id, $set['notUpdated'] ?? [], json_encode($set));
		$set = $rename(self::$writer);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$query = $this->call(self::$stranger->id, 'FileTemplate/query', []);
		$this->assertNotContains($id, $query['ids']);
	}

	public function testATemplateNeedsAFileWithAnExtension(): void
	{
		foreach ([null, $this->blob('noextension', uniqid('x'))] as $blobId) {
			$template = new FileTemplate();
			$template->name = 'Wrong';
			$template->blobId = $blobId;
			$this->assertFalse($template->save());
			$this->assertArrayHasKey('blobId', $template->getValidationErrors());
		}
	}

	/**
	 * The same content is stored once, with the name of the first upload
	 */
	public function testTheExtensionOfAnEarlierUpload(): void
	{
		$blobId = $this->blob('first.txt', uniqid('same content'));
		$template = $this->template(['blobId' => $blobId, 'extension' => 'DOCX']);
		$this->assertSame('docx', FileTemplate::findById($template->id)->getExtension());

		$template->setValues(['blobId' => $this->blob('second.txt', uniqid('other')), 'extension' => 'docx']);
		$this->assertTrue($template->save());
		$this->assertSame('docx', FileTemplate::findById($template->id)->getExtension());

		foreach (['', '../x', 'a/b', str_repeat('a', 21)] as $extension) {
			$template->setValues(['extension' => $extension]);
			$this->assertFalse($template->save(), $extension);
		}
	}

	public function testCreateDocument(): void
	{
		$template = $this->template(['fileName' => 'Letter to: you']);
		$make = fn(array $args = []) => $this->call(self::$writer->id, 'FileTemplate/createDocument',
			$args + ['id' => $template->id, 'parentId' => $this->root->id]);

		$first = $make();
		$this->assertSame('Letter to you.txt', $first['name']);
		$node = FileNode::findById($first['id']);
		$this->assertSame($template->blobId, $node->blobId, 'The content is stored once');
		$this->assertSame('text/plain', $node->mediaType);
		$this->assertSame($this->root->id, (string) $node->parentId);

		$this->assertSame('Letter to you (1).txt', $make()['name']);
		$this->assertSame('Offer 12.5.txt', $make(['name' => 'Offer 12.5'])['name']);
		$this->assertSame('Report.TXT', $make(['name' => 'Report.TXT'])['name']);
	}

	public function testCreateDocumentNeedsBothPermissions(): void
	{
		$id = $this->template()->id;
		$count = fn() => (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('files_node')
			->where('parentId', '=', $this->root->id)->single();

		// may read the template, and only read the folder
		$response = $this->callRaw(self::$reader->id, 'FileTemplate/createDocument', ['id' => $id, 'parentId' => $this->root->id]);
		$this->assertSame('error', $response[0], json_encode($response));
		// may use neither
		$response = $this->callRaw(self::$stranger->id, 'FileTemplate/createDocument', ['id' => $id, 'parentId' => $this->root->id]);
		$this->assertSame('error', $response[0], json_encode($response));
		// may write the folder, but not read the template
		$template = FileTemplate::findById($id);
		$template->setAcl([self::$writer->getPersonalGroup()->id => null]);
		$this->assertTrue($template->save());
		$response = $this->callRaw(self::$writer->id, 'FileTemplate/createDocument', ['id' => $id, 'parentId' => $this->root->id]);
		$this->assertSame('error', $response[0], json_encode($response));
		$this->assertSame(0, $count());

		$response = $this->callRaw(User::ID_SUPER_ADMIN, 'FileTemplate/createDocument', ['id' => $id, 'parentId' => $this->root->id, 'name' => 'a/b']);
		$this->assertSame('error', $response[0], json_encode($response));
		$this->assertSame(0, $count());
	}

	public static ?NewDocument $filled = null;

	public static function onFill(NewDocument $document): void
	{
		self::$filled = $document;
		$document->content = 'filled';
		$document->name ??= 'From listener';
	}

	public function testModulesFillInDocuments(): void
	{
		$template = $this->template();
		$sources = [['entity' => 'Contact', 'entityId' => '5']];
		Listeners::get()->add(FileTemplate::class, FileTemplate::EVENT_FILL, self::class, 'onFill');
		try {
			$file = $this->call(self::$writer->id, 'FileTemplate/createDocument',
				['id' => $template->id, 'parentId' => $this->root->id, 'sources' => $sources]);
		} finally {
			Listeners::get()->init();
		}
		$this->assertSame('From listener.txt', $file['name']);
		$this->assertSame('filled', Blob::findById(FileNode::findById($file['id'])->blobId)->getFile()->getContents());
		$this->assertSame($sources, self::$filled->sources);
		$this->assertSame((int) $this->root->id, self::$filled->folderId);
	}

	/**
	 * Programs like GroupOffice Docs save to a file by its ID. Saving the file of a template changes the template.
	 */
	public function testEditWithAFile(): void
	{
		$template = $this->template(['name' => 'Offer: a/b'], 'old', 'offer.txt');
		$edit = fn(User $user) => $this->call($user->id, 'FileTemplate/editableFile', ['id' => $template->id]);
		foreach ([self::$reader, self::$stranger] as $user) {
			$this->assertSame('error', $this->callRaw($user->id, 'FileTemplate/editableFile', ['id' => $template->id])[0], 'Write permission is needed');
		}
		$file = $edit(self::$writer);
		$this->assertStringEndsWith('.txt', $file['name']);
		$this->assertSame($file['id'], $edit(self::$writer)['id'], 'The same file the next time');

		// the permissions of the template
		$id = (int) $file['id'];
		$level = function (User $user) use ($id): int {
			self::actAs($user->id);
			try {
				return FilesService::get()->permissionLevel($id);
			} catch (Forbidden) {
				return 0;
			}
		};
		$this->assertGreaterThanOrEqual(Acl::LEVEL_WRITE, $level(self::$writer));
		$this->assertSame(Acl::LEVEL_READ, $level(self::$reader));
		$this->assertSame(0, $level(self::$stranger));

		// an editor that saves it with its lock, also when someone else holds that
		self::actAs(self::$writer->id);
		FilesService::get()->lock($id, 'editor');
		FilesService::get()->replace($id, 'Dear {contact:name}', 'editor');
		self::actAs(User::ID_SUPER_ADMIN);
		$template = FileTemplate::findById($template->id);
		$this->assertSame('Dear {contact:name}', Blob::findById($template->blobId)->getFile()->getContents());
		$this->assertSame('txt', $template->getExtension());
		$this->assertSame((string) self::$writer->id, (string) $template->modifiedBy);

		// meanwhile its file can't be replaced in the window with the templates
		$template->setValues(['blobId' => $this->blob('new.md', uniqid('new'))]);
		$this->assertFalse($template->save());
		$this->assertNotNull($template->getValidationError('blobId'));

		self::actAs(self::$writer->id);
		FilesService::get()->unlock($id, 'editor');
		self::actAs(User::ID_SUPER_ADMIN);
		$template = FileTemplate::findById($template->id);
		$template->setValues(['blobId' => $this->blob('new.md', 'replaced ' . uniqid()), 'extension' => 'md']);
		$this->assertTrue($template->save(), $template->getValidationErrorsAsString());
		$info = FilesService::system()->getFile($id);
		$this->assertStringEndsWith('.md', $info->name);
		$this->assertStringStartsWith('replaced', FilesService::system()->contents($id));

		// a file that went to the trash isn't the file of the template anymore
		FilesService::system()->delete($id);
		$this->assertNotSame($file['id'], $edit(self::$writer)['id']);
		FileNode::delete(['id' => $id]);
	}

	public function testTheFolderOfSomethingElse(): void
	{
		$template = $this->template();
		$template->setValues(['filesFolderId' => $this->root->id]);
		$this->assertFalse($template->save(), 'It would be deleted with the template');
	}

	public function testHasTags(): void
	{
		$docx = function (string $text, string $part = 'word/document.xml'): FileTemplate {
			$path = tempnam(sys_get_temp_dir(), 'template');
			$zip = new \ZipArchive();
			$zip->open($path, \ZipArchive::OVERWRITE);
			$zip->addFromString($part, '<w:p xmlns:w="w"><w:t>' . $text . '</w:t></w:p>');
			$zip->close();
			$content = file_get_contents($path);
			unlink($path);
			$template = new FileTemplate();
			$template->setValues(['name' => 'Tags', 'blobId' => $this->blob('tags.docx', $content)]);
			$this->assertTrue($template->save(), $template->getValidationErrorsAsString());
			$this->templateIds[] = $template->id;
			return $template;
		};
		$this->assertTrue($docx('Dear {{contact</w:t><w:t>.name}}')->getHasTags());
		$this->assertTrue($docx('Dear {contact:name}')->getHasTags());
		$this->assertTrue($docx('{{user.name}}', 'word/header2.xml')->getHasTags());
		$this->assertFalse($docx('Dear sir')->getHasTags());
		$this->assertFalse($this->template()->getHasTags());
		$this->assertTrue($this->template(['fileName' => 'Letter {{contact.name}}'])->getHasTags());
	}

	public function testMigrateOldTemplates(): void
	{
		$db = go()->getDbConnection();
		$acl = new Acl();
		$acl->ownedBy = self::$writer->id;
		$acl->usedIn = 'go_templates.acl_id';
		$acl->addGroup(self::$reader->getPersonalGroup()->id, Acl::LEVEL_WRITE);
		$this->assertTrue($acl->save());
		// the content is stored already, with another name
		$this->blob('old.txt', 'old content');
		$marker = uniqid('migrated');
		$base = ['user_id' => self::$writer->id, 'acl_id' => $acl->id, 'content' => 'old content', 'extension' => 'DOCX', 'filename' => 'Letter {date}'];
		$document = $base + ['type' => 1, 'name' => $marker];
		$email = $base + ['type' => 0, 'name' => $marker . ' email'];
		$orphan = ['user_id' => 99999999, 'name' => $marker . ' orphan'] + $document;
		$oldIds = [];
		foreach ([$document, $email, $orphan] as $row) {
			$db->insert('go_templates', $row)->execute();
			$oldIds[] = $db->getPDO()->lastInsertId();
		}

		try {
			$migrate = new ReflectionMethod(TemplateMigrator::class, 'migrate');
			$migrate->invoke(null, 'go_templates', 1);
			$found = FileTemplate::find()->where('name', 'LIKE', $marker . '%')->orderBy(['id' => 'ASC'])->all();
			array_push($this->templateIds, ...array_map(fn($t) => $t->id, $found));
		} finally {
			$db->delete('go_templates', ['id' => $oldIds])->execute();
			Acl::delete(['id' => $acl->id]);
		}

		$this->assertSame([$marker, $marker . ' orphan'], array_map(fn($t) => $t->name, $found), 'Not the e-mail template');
		$template = $found[0];
		$this->assertSame('docx', $template->getExtension());
		$this->assertSame('Letter {date}', $template->fileName);
		$this->assertTrue($template->getHasTags());
		$this->assertSame('old content', Blob::findById($template->blobId)->getFile()->getContents());
		$this->assertSame((string) self::$writer->id, (string) $template->createdBy);
		$groups = $this->groupLevels((int) $db->selectSingleValue('aclId')->from('files_template')->where('id', '=', $template->id)->single());
		$this->assertSame(Acl::LEVEL_WRITE, $groups[self::$reader->getPersonalGroup()->id]);
		$this->assertSame(Acl::LEVEL_MANAGE, $groups[self::$writer->getPersonalGroup()->id], 'The owner');
	}

	public function testBlankDocuments(): void
	{
		$last = (int) go()->getDbConnection()->selectSingleValue('MAX(id)')->from('files_template')->single();
		TemplateMigrator::addBlankDocuments();
		$added = FileTemplate::find()->where('id', '>', $last)->orderBy(['id' => 'ASC'])->all();
		array_push($this->templateIds, ...array_map(fn($t) => $t->id, $added));
		$this->assertSame(['docx', 'odt'], array_map(fn($t) => $t->getExtension(), $added));
		foreach ($added as $template) {
			$this->assertFalse($template->getHasTags());
			$aclId = (int) go()->getDbConnection()->selectSingleValue('aclId')->from('files_template')->where('id', '=', $template->id)->single();
			$this->assertSame(Acl::LEVEL_READ, $this->groupLevels($aclId)[Group::ID_INTERNAL]);
		}
	}
}
