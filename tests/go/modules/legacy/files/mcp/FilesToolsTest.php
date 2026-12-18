<?php

namespace go\modules\legacy\files\mcp;

use go\core\auth\TemporaryState;
use go\core\event\Listeners;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\User;
use GO\Files\FilesModule;
use GO\Files\Mcp\FileContent;
use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\Server;
use go\modules\community\mcp\tool\ToolError;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../community/mcp/McpFixtureTrait.php';

/**
 * The files tools of the MCP server only work when files are picked for the key, and only with the permissions of the
 * user on the folders
 */
class FilesToolsTest extends TestCase
{
	use \go\modules\community\mcp\McpFixtureTrait;

	private static User $owner;

	/** Folder of the owner that the MCP user may read */
	private static Folder $readOnlyShare;

	/** Folder of the owner that the MCP user may not see */
	private static Folder $private;

	private static AddressBook $addressBook;

	private static bool $disableModelCache;

	private $authState;

	/** @var Folder[] Folders created by a test in the home folder of the MCP user */
	private array $created = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Server::class)) {
			self::markTestSkipped('The MCP module is required');
		}
		if (!\GO::modules()->isInstalled('files')) {
			self::markTestSkipped('The files module is required');
		}

		$authState = go()->getAuthState();
		self::$disableModelCache = \GO::$disableModelCache;
		// Models remember the permission level of the user they were first used by. The users change in these tests.
		\GO::$disableModelCache = true;
		try {
			self::setUpMcp();
			self::actAs(User::ID_SUPER_ADMIN);
			self::$owner = self::createMcpUser('fsowner');

			$home = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			self::$readOnlyShare = $home->addFolder('readonly share');
			// Shared folders are visible, like when they're shared in the web client
			self::$readOnlyShare->visible = 1;
			self::$readOnlyShare->setNewAcl(self::$owner->id);
			self::assertTrue(self::$readOnlyShare->save(true));
			$acl = Acl::findById(self::$readOnlyShare->acl_id);
			$acl->addGroup(self::$mcpUser->getPersonalGroup()->id, Acl::LEVEL_READ);
			self::assertTrue($acl->save());
			self::$readOnlyShare->addFolder('sub');

			self::$private = $home->addFolder('private');

			self::$addressBook = new AddressBook();
			self::$addressBook->name = uniqid('fsbook');
			self::$addressBook->setAcl([self::$mcpUser->getPersonalGroup()->id => Acl::LEVEL_READ]);
			self::assertTrue(self::$addressBook->save(), self::$addressBook->getValidationErrorsAsString());

			// FilesModule only adds the tools with a license, which the tests don't have. Listeners added at runtime last
			// until the listeners are loaded again.
			Server::on(Server::EVENT_TOOL_PROVIDERS, FilesModule::class, 'onMcpToolProviders');
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		Listeners::get()->clear();
		self::actAs(User::ID_SUPER_ADMIN);
		if (isset(self::$addressBook)) {
			Contact::delete(['addressBookId' => self::$addressBook->id]);
			AddressBook::delete(['id' => self::$addressBook->id]);
		}
		if (isset(self::$owner)) {
			Contact::delete(['goUserId' => self::$owner->id]);
			User::delete(['id' => self::$owner->id]);
		}
		if (class_exists(Server::class)) {
			self::tearDownMcp();
		}
		if (isset(self::$disableModelCache)) {
			\GO::$disableModelCache = self::$disableModelCache;
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(self::$mcpUser->id);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach ($this->created as $folder) {
			$folder = Folder::model()->findByPk($folder->id, false, true);
			if ($folder) {
				$folder->delete(true);
			}
		}
		go()->setAuthState($this->authState);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * A key of the MCP user, not saved
	 *
	 * @param bool|null $mayWrite Whether files are picked with write access. Null for a key without files.
	 */
	private function key(?bool $mayWrite): McpKey
	{
		$key = new McpKey();
		$key->userId = (string) self::$mcpUser->id;
		$key->name = 'test';
		if (isset($mayWrite)) {
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) Folder::entityType()->getId();
			$entity->entityId = FilesToolProvider::ALL;
			$entity->mayWrite = $mayWrite;
			$key->entities = [$entity];
		}
		return $key;
	}

	private function toolNames(McpKey $key): array
	{
		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], []);
		return array_column($response['body']['result']['tools'], 'name');
	}

	private function call(McpKey $key, string $tool, array $arguments): array
	{
		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => $tool, 'arguments' => $arguments]], []);
		// A tool that isn't listed for the key is a protocol error
		return $response['body']['result'] ?? ['isError' => true, 'structuredContent' => ['error' => $response['body']['error']['message']]];
	}

	/**
	 * Call a tool that must succeed
	 */
	private function ok(McpKey $key, string $tool, array $arguments): array
	{
		$result = $this->call($key, $tool, $arguments);
		$this->assertFalse($result['isError'] ?? false, $tool . ': ' . json_encode($result['structuredContent']));
		return $result['structuredContent'];
	}

	/**
	 * Call a tool that must fail with an error that contains a text
	 */
	private function error(McpKey $key, string $tool, array $arguments, string $error): void
	{
		$result = $this->call($key, $tool, $arguments);
		$this->assertTrue($result['isError'] ?? false, $tool . ' should fail: ' . json_encode($arguments));
		$this->assertStringContainsString($error, $result['structuredContent']['error'] ?? json_encode($result), $tool);
	}

	private function home(): Folder
	{
		return Folder::model()->findHomeFolder(\GO::user());
	}

	/**
	 * A folder in the home folder of the MCP user, removed after the test
	 */
	private function createFolder(string $name): Folder
	{
		$folder = $this->home()->addFolder(uniqid($name));
		$this->assertFalse($folder->isNew);
		$this->created[] = $folder;
		return $folder;
	}

	/**
	 * A blob, like create_blob makes. A blob with the same content may exist already.
	 */
	private static function blob(string $content, string $name): Blob
	{
		$blob = Blob::fromString($content);
		if ($blob->isNew()) {
			$blob->name = $name;
			$blob->type = 'text/plain';
			self::assertTrue($blob->save());
		} else {
			// Like create_blob, an upload of existing content may read it
			$blob->grantCurrentUser();
		}
		return $blob;
	}

	private function upload(McpKey $key, Folder $folder, string $name, string $content): array
	{
		$blob = self::blob($content, $name);
		return $this->ok($key, 'files_upload', ['folderId' => (string) $folder->id, 'blobId' => $blob->id, 'name' => $name]);
	}

	public function testToolsOnlyWhenFilesArePicked(): void
	{
		$this->assertNotContains('files_list', $this->toolNames($this->key(null)));

		$names = $this->toolNames($this->key(false));
		$this->assertContains('files_list', $names);
		$this->assertContains('files_entity_folder', $names);
		$this->assertContains('files_download', $names);
		$this->assertContains('files_search', $names);
		$this->assertNotContains('files_create_folder', $names, 'creating folders needs write access');
		$this->assertNotContains('files_upload', $names, 'uploading needs write access');
		$this->assertNotContains('files_move', $names, 'moving needs write access');

		$names = $this->toolNames($this->key(true));
		$this->assertContains('files_create_folder', $names);
		$this->assertContains('files_upload', $names);
		$this->assertContains('files_move', $names);
		$this->assertContains('create_blob', $names, 'for the content of uploads');
		$this->assertNotContains('jmap_write', $names, 'files give no write access to JMAP entities');
		$this->assertSame(FilesToolProvider::hasContentIndex(), in_array('files_content', $names), 'the content index only with the filesearch module');
	}

	/**
	 * Call files_content directly: it's only listed with the filesearch module, which needs a license the tests don't have
	 *
	 * @return array The result, or ['error' => message]
	 */
	private function content(McpKey $key, array $arguments): array
	{
		try {
			return (new FileContent($key))->call($arguments);
		} catch (ToolError $e) {
			return ['error' => $e->getMessage()];
		}
	}

	/**
	 * The indexed text is read with the permissions of the user on the file
	 */
	public function testFileContent(): void
	{
		$db = go()->getDbConnection();
		$createdTable = !\go\core\db\Utils::tableExists('fs_filesearch');
		if ($createdTable) {
			// Like the install.sql of the filesearch module, with only the columns the tool uses
			$db->exec("CREATE TABLE `fs_filesearch` (`id` int(11) NOT NULL, `text` longtext NOT NULL, `mtime` int(11) NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		}
		$indexed = [];
		try {
			$key = $this->key(false);
			$folder = $this->createFolder('mcp');
			$file = $this->upload($this->key(true), $folder, 'scan.pdf', 'not really a pdf');
			$model = File::model()->findByPk($file['fileId']);
			$db->insert('fs_filesearch', ['id' => $model->id, 'text' => 'Indexed:<br /><br /><p>Mieter &amp; Vermieter</p>', 'mtime' => $model->mtime])->execute();
			$indexed[] = $model->id;

			$result = $this->content($key, ['fileId' => $file['fileId']]);
			$this->assertTrue($result['indexed'], json_encode($result));
			$this->assertFalse($result['outdated']);
			$this->assertStringContainsString('Mieter & Vermieter', $result['text'], 'HTML is returned as text');
			$this->assertStringNotContainsString('<', $result['text']);
			$this->assertFalse($result['hasMore']);

			$part = $this->content($key, ['fileId' => $file['fileId'], 'offset' => 1, 'length' => 3]);
			$this->assertSame(mb_substr($result['text'], 1, 3), $part['text']);
			$this->assertTrue($part['hasMore']);
			$this->assertSame($result['total'], $part['total']);

			$db->update('fs_filesearch', ['mtime' => $model->mtime - 1], ['id' => $model->id])->execute();
			$this->assertTrue($this->content($key, ['fileId' => $file['fileId']])['outdated'], 'the file changed after it was indexed');

			$notIndexed = $this->upload($this->key(true), $folder, 'new.pdf', 'new');
			$this->assertFalse($this->content($key, ['fileId' => $notIndexed['fileId']])['indexed']);

			// A file of the owner that the MCP user may not read, and one in a folder shared with the MCP user
			self::actAs(User::ID_SUPER_ADMIN);
			$private = self::$private->addFilesystemFile(self::fsFile('private.txt', 'secret'));
			$shared = self::$readOnlyShare->addFilesystemFile(self::fsFile('shared.txt', 'shared'));
			foreach ([$private, $shared] as $f) {
				$db->insert('fs_filesearch', ['id' => $f->id, 'text' => 'Text of ' . $f->name, 'mtime' => $f->mtime])->execute();
				$indexed[] = $f->id;
			}
			self::actAs(self::$mcpUser->id);

			$this->assertStringContainsString('wasn\'t found', $this->content($key, ['fileId' => (string) $private->id])['error'] ?? 'no error');
			$this->assertStringContainsString('Text of shared.txt', $this->content($key, ['fileId' => (string) $shared->id])['text'] ?? 'no text');
			$this->assertStringContainsString('aren\'t allowed for this key', $this->content($this->key(null), ['fileId' => $file['fileId']])['error'] ?? 'no error');
			$this->assertStringContainsString('"fileId" must be', $this->content($key, ['fileId' => '1 OR 1'])['error'] ?? 'no error');
			$this->assertStringContainsString('"length" must be', $this->content($key, ['fileId' => $file['fileId'], 'length' => 0])['error'] ?? 'no error');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			foreach (['private.txt' => self::$private, 'shared.txt' => self::$readOnlyShare] as $name => $parent) {
				$f = $parent->hasFile($name);
				if ($f) {
					$f->delete(true);
				}
			}
			if ($createdTable) {
				$db->exec("DROP TABLE `fs_filesearch`");
			} else if ($indexed) {
				$db->delete('fs_filesearch', ['id' => $indexed])->execute();
			}
			self::actAs(self::$mcpUser->id);
		}
	}

	/**
	 * A file on disk in the temporary folder, to add to a folder
	 */
	private static function fsFile(string $name, string $content): \GO\Base\Fs\File
	{
		$file = new \GO\Base\Fs\File(\GO::config()->tmpdir . uniqid('mcp') . '/' . $name);
		$file->parent()->create();
		$file->putContents($content);
		return $file;
	}

	/**
	 * Files are picked as one item, "All files", never as a JMAP entity type
	 */
	public function testPicking(): void
	{
		$this->assertFalse(McpKey::isPickable(Folder::entityType()));
		$this->assertNull($this->key(true)->findEntity('Folder'));

		$provider = new FilesToolProvider();
		$this->assertSame([FilesToolProvider::ALL], array_column($provider->getPickableItems(), 'entityId'));
		$this->assertTrue($provider->mayPick(FilesToolProvider::ALL, true));
		$this->assertFalse($provider->mayPick((string) $this->home()->id, false), 'single folders can\'t be picked');
	}

	public function testListUploadAndDownload(): void
	{
		$key = $this->key(true);
		$folder = $this->createFolder('mcp');

		$roots = $this->ok($key, 'files_list', [])['folders'];
		$this->assertSame((string) $this->home()->id, $roots[0]['folderId']);
		$this->assertSame('personal', $roots[0]['role']);
		$this->assertContains((string) self::$readOnlyShare->id, array_column($roots, 'folderId'), 'folders shared with the user');
		$this->assertNotContains((string) self::$private->id, array_column($roots, 'folderId'));

		$file = $this->upload($key, $folder, 'notes.txt', 'Hello');
		$this->assertSame('notes.txt', $file['name']);
		$again = $this->upload($key, $folder, 'notes.txt', 'Hello again');
		$this->assertNotSame($file['fileId'], $again['fileId']);
		$this->assertNotSame('notes.txt', $again['name'], 'an existing file is never overwritten');
		$this->assertSame('Hello', file_get_contents(File::model()->findByPk($file['fileId'])->fsFile->path()));

		$list = $this->ok($this->key(false), 'files_list', ['folderId' => (string) $folder->id]);
		$this->assertSame(2, $list['totalFiles']);
		$this->assertEqualsCanonicalizing([$file['name'], $again['name']], array_column($list['files'], 'name'));

		$download = $this->ok($this->key(false), 'files_download', ['fileId' => $file['fileId']]);
		$this->assertSame('Hello', file_get_contents(Blob::findById($download['blobId'])->path()));
		$this->assertTrue(is_file(File::model()->findByPk($file['fileId'])->fsFile->path()), 'downloading keeps the file');
	}

	public function testCreateFolderAndMove(): void
	{
		$key = $this->key(true);
		$folder = $this->createFolder('mcp');
		$file = $this->upload($key, $folder, 'a.txt', 'A');

		$sub = $this->ok($key, 'files_create_folder', ['folderId' => (string) $folder->id, 'name' => 'sub'])['folder'];
		$this->error($key, 'files_create_folder', ['folderId' => (string) $folder->id, 'name' => 'sub'], 'already has an item named');

		$moved = $this->ok($key, 'files_move', ['fileIds' => [$file['fileId']], 'toFolderId' => $sub['folderId']]);
		$this->assertSame([$file['fileId']], $moved['files']);
		$movedFile = File::model()->findByPk($file['fileId']);
		$this->assertEquals($sub['folderId'], $movedFile->folder_id);
		$this->assertTrue(is_file($movedFile->fsFile->path()), 'the file is moved on disk');

		// A file with the same name is never overwritten
		$this->upload($key, $folder, 'a.txt', 'Other A');
		$this->error($key, 'files_move', ['fileIds' => [$file['fileId']], 'toFolderId' => (string) $folder->id], 'already has an item named "a.txt"');

		$this->error($key, 'files_move', ['folderIds' => [(string) $folder->id], 'toFolderId' => $sub['folderId']], 'into itself');
		$this->error($key, 'files_move', ['folderIds' => [(string) $folder->id], 'toFolderId' => (string) $folder->id], 'into itself');

		$moved = $this->ok($key, 'files_move', ['folderIds' => [$sub['folderId']], 'toFolderId' => (string) $this->home()->id]);
		$this->created[] = Folder::model()->findByPk($sub['folderId']);
		$this->assertSame([$sub['folderId']], $moved['folders']);
		$this->assertEquals($this->home()->id, Folder::model()->findByPk($sub['folderId'])->parent_id);
	}

	public function testReadOnlyKeyCanNotChangeFiles(): void
	{
		$key = $this->key(false);
		$folder = $this->createFolder('mcp');
		foreach (['files_create_folder' => ['folderId' => (string) $folder->id, 'name' => 'x'], 'files_upload' => ['folderId' => (string) $folder->id, 'blobId' => str_repeat('a', 40)], 'files_move' => ['folderIds' => [(string) $folder->id], 'toFolderId' => (string) $this->home()->id]] as $tool => $arguments) {
			$result = $this->call($key, $tool, $arguments);
			$this->assertTrue($result['isError'], $tool);
		}
		$this->assertSame(0, $this->home()->hasFolder('x') ? 1 : 0);
	}

	public function testKeyWithoutFilesIsRefused(): void
	{
		// Another provider's item gives no access to files
		$key = $this->key(null);
		$entity = new McpKeyEntity($key);
		$entity->entityTypeId = (string) Folder::entityType()->getId();
		$entity->entityId = (string) $this->home()->id;
		$entity->mayWrite = true;
		$key->entities = [$entity];
		$this->error($key, 'files_list', [], 'aren\'t allowed for this key');
		$this->error($key, 'files_create_folder', ['folderId' => (string) $this->home()->id, 'name' => 'x'], 'aren\'t allowed for this key');
	}

	public function testUploadOfBlobOfOtherUser(): void
	{
		$key = $this->key(true);
		$folder = $this->createFolder('mcp');

		// Created by the administrator, without a reference the user of the key may read
		self::actAs(User::ID_SUPER_ADMIN);
		$blob = self::blob(uniqid('secret', true), 'secret.txt');
		self::actAs(self::$mcpUser->id);

		try {
			$this->error($key, 'files_upload', ['folderId' => (string) $folder->id, 'blobId' => $blob->id], 'wasn\'t found');
		} finally {
			Blob::delete(['id' => $blob->id]);
		}
	}

	public function testPermissionsOfFoldersAreChecked(): void
	{
		$key = $this->key(true);
		$share = (string) self::$readOnlyShare->id;
		$sub = (string) self::$readOnlyShare->hasFolder('sub')->id;
		$folder = $this->createFolder('mcp');

		$this->ok($key, 'files_list', ['folderId' => $share]);
		$this->error($key, 'files_list', ['folderId' => (string) self::$private->id], 'wasn\'t found');
		$this->error($key, 'files_create_folder', ['folderId' => (string) self::$private->id, 'name' => 'x'], 'wasn\'t found');

		$this->error($key, 'files_create_folder', ['folderId' => $share, 'name' => 'x'], 'don\'t have permission');
		$blob = self::blob('x', 'x.txt');
		$this->error($key, 'files_upload', ['folderId' => $share, 'blobId' => $blob->id], 'don\'t have permission');
		$this->error($key, 'files_move', ['folderIds' => [$sub], 'toFolderId' => (string) $folder->id], 'don\'t have permission');
		$this->error($key, 'files_move', ['folderIds' => [(string) $folder->id], 'toFolderId' => $share], 'don\'t have permission');
		$this->error($key, 'files_move', ['folderIds' => [(string) self::$private->id], 'toFolderId' => (string) $folder->id], 'wasn\'t found');

		$this->assertEquals(self::$readOnlyShare->id, Folder::model()->findByPk($sub)->parent_id);
	}

	public function testSystemFoldersAreNotMoved(): void
	{
		$folder = $this->createFolder('mcp');
		$this->error($this->key(true), 'files_move', ['folderIds' => [(string) $this->home()->id], 'toFolderId' => (string) $folder->id], 'system folder');
	}

	public function testTrashIsNotUsed(): void
	{
		$trash = Folder::model()->findByPath('trash', true);
		$this->error($this->key(true), 'files_list', ['folderId' => (string) $trash->id], 'wasn\'t found');
	}

	public function testNamesAreValidated(): void
	{
		$key = $this->key(true);
		$folder = (string) $this->createFolder('mcp')->id;
		foreach (['', ' ', '..', 'a/b', "a\nb", ['x']] as $name) {
			$this->error($key, 'files_create_folder', ['folderId' => $folder, 'name' => $name], '"name" must be');
		}
		foreach (['1 OR 1', '-1', null] as $id) {
			$this->error($key, 'files_list', ['folderId' => $id ?? [1]], '"folderId" must be');
		}
	}

	/**
	 * Search finds folders and files by the words in their name and path, but only those the user may read
	 */
	public function testSearch(): void
	{
		$key = $this->key(false);
		$word = uniqid('zq');
		$folder = $this->createFolder('mcp');
		$sub = $folder->addFolder($word . ' reports');
		$file = $this->upload($this->key(true), $sub, 'quarterly.txt', 'Q');
		$this->assertNotNull(\go\core\model\Search::find()->where(['entityTypeId' => File::entityType()->getId(), 'entityId' => $file['fileId']])->single(), 'the search index is updated when a file is saved');

		$result = $this->ok($key, 'files_search', ['query' => $word]);
		$this->assertSame([(string) $sub->id], array_column($result['folders'], 'folderId'));
		$this->assertSame([$file['fileId']], array_column($result['files'], 'fileId'), 'a word of the path finds the files in the folder');
		$this->assertStringEndsWith($word . ' reports/quarterly.txt', $result['files'][0]['path']);
		$this->assertFalse($result['moreFiles']);

		$this->assertSame([$file['fileId']], array_column($this->ok($key, 'files_search', ['query' => 'quarter ' . $word])['files'], 'fileId'), 'the start of a word matches');
		$this->assertSame([], $this->ok($key, 'files_search', ['query' => 'nomatch ' . $word])['files'], 'all words must match');

		$result = $this->ok($key, 'files_search', ['query' => $word, 'type' => 'file']);
		$this->assertArrayNotHasKey('folders', $result);
		$this->assertCount(1, $result['files']);

		// In a folder: only its subfolders and their files
		$result = $this->ok($key, 'files_search', ['query' => $word, 'folderId' => (string) $folder->id]);
		$this->assertSame([(string) $sub->id], array_column($result['folders'], 'folderId'));
		$this->assertSame([$file['fileId']], array_column($result['files'], 'fileId'));
		$result = $this->ok($key, 'files_search', ['query' => $word, 'folderId' => (string) $sub->id]);
		$this->assertSame([], $result['folders'], 'not the folder itself');
		$this->assertSame([$file['fileId']], array_column($result['files'], 'fileId'));
		$other = $this->createFolder('other');
		$result = $this->ok($key, 'files_search', ['query' => $word, 'folderId' => (string) $other->id]);
		$this->assertSame([], $result['folders']);
		$this->assertSame([], $result['files']);

		// Folders of other users that the user may not read
		self::actAs(User::ID_SUPER_ADMIN);
		$hidden = self::$private->addFolder($word . ' hidden');
		try {
			$this->assertFalse($hidden->isNew);
			$this->assertNotNull(\go\core\model\Search::find()->where(['entityTypeId' => Folder::entityType()->getId(), 'entityId' => $hidden->id])->single(), 'the hidden folder is in the search index');
			self::actAs(self::$mcpUser->id);
			$result = $this->ok($key, 'files_search', ['query' => $word]);
			$this->assertNotContains((string) $hidden->id, array_column($result['folders'], 'folderId'));
			$this->error($key, 'files_search', ['query' => $word, 'folderId' => (string) self::$private->id], 'wasn\'t found');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			$hidden->delete(true);
			self::actAs(self::$mcpUser->id);
		}

		foreach (['', ' ', '!!', ['x']] as $query) {
			$this->error($key, 'files_search', ['query' => $query], '"query" must');
		}
		$this->error($key, 'files_search', ['query' => $word, 'type' => 'contact'], '"type" must');
		$this->error($this->key(null), 'files_search', ['query' => $word], 'files_search');
	}

	/**
	 * Folders and files with the words in their name come first, then the newest. Temporary files aren't searched.
	 */
	public function testSearchRanksNamesAndSkipsTemporaryFiles(): void
	{
		$key = $this->key(true);
		$word = uniqid('zr');
		$folder = $this->createFolder('mcp');
		$exact = $this->upload($key, $folder, $word . '.txt', 'exact');
		$named = $this->upload($key, $folder, 'notes ' . $word . ' 2026.txt', 'named');
		$sub = $folder->addFolder($word . ' archive');
		// Newer, but only the path has the word
		$inPath = $this->upload($key, $sub, 'other.txt', 'path');

		$tmp = Folder::model()->tmpFolder(self::$mcpUser->id);
		$temp = $this->upload($key, $tmp, $word . ' attachment.txt', 'temporary');
		try {
			$this->assertNotNull(\go\core\model\Search::find()->where(['entityTypeId' => File::entityType()->getId(), 'entityId' => $temp['fileId']])->single(), 'temporary files are in the search index');

			$result = $this->ok($this->key(false), 'files_search', ['query' => $word]);
			$this->assertSame([$exact['fileId'], $named['fileId'], $inPath['fileId']], array_column($result['files'], 'fileId'));
			$this->assertSame([(string) $sub->id], array_column($result['folders'], 'folderId'));

			$result = $this->ok($this->key(false), 'files_search', ['query' => $word, 'limit' => 1]);
			$this->assertSame([$exact['fileId']], array_column($result['files'], 'fileId'));
			$this->assertTrue($result['moreFiles']);
		} finally {
			File::model()->findByPk($temp['fileId'], false, true)?->delete(true);
		}
	}

	/**
	 * The folder of an item needs read permission on the item. Creating it needs write permission on the item and a key
	 * that may change files, because it saves the item.
	 */
	public function testEntityFolder(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$contact = new Contact();
		$contact->addressBookId = self::$addressBook->id;
		$contact->firstName = 'Mcp';
		$contact->lastName = 'Folder';
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		self::actAs(self::$mcpUser->id);

		$arguments = ['entity' => 'Contact', 'entityId' => (string) $contact->id];
		$this->assertNull($this->ok($this->key(false), 'files_entity_folder', $arguments)['folder'], 'a key that may only read doesn\'t create the folder');
		$this->error($this->key(true), 'files_entity_folder', $arguments, 'don\'t have permission to create');
		$this->assertEmpty(Contact::findById($contact->id)->filesFolderId);

		self::actAs(User::ID_SUPER_ADMIN);
		$created = Folder::model()->findForEntity(Contact::findById($contact->id));
		self::actAs(self::$mcpUser->id);
		$folder = $this->ok($this->key(false), 'files_entity_folder', $arguments)['folder'];
		$this->assertSame((string) $created->id, $folder['folderId']);
		$this->assertFalse($folder['mayAdd']);

		// A contact the user can't read, and its folder
		self::actAs(User::ID_SUPER_ADMIN);
		$privateBook = new AddressBook();
		$privateBook->name = uniqid('fsprivate');
		$privateBook->setAcl([]);
		$this->assertTrue($privateBook->save(), $privateBook->getValidationErrorsAsString());
		try {
			$private = new Contact();
			$private->addressBookId = $privateBook->id;
			$private->firstName = 'Private';
			$this->assertTrue($private->save(), $private->getValidationErrorsAsString());
			$privateFolder = Folder::model()->findForEntity(Contact::findById($private->id));
			self::actAs(self::$mcpUser->id);

			$this->error($this->key(true), 'files_entity_folder', ['entity' => 'Contact', 'entityId' => (string) $private->id], 'wasn\'t found');
			$this->error($this->key(true), 'files_list', ['folderId' => (string) $privateFolder->id], 'wasn\'t found');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			$created->delete(true);
			if (isset($privateFolder)) {
				$privateFolder->delete(true);
			}
			Contact::delete(['addressBookId' => $privateBook->id]);
			AddressBook::delete(['id' => $privateBook->id]);
			self::actAs(self::$mcpUser->id);
		}
		$this->error($this->key(false), 'files_entity_folder', ['entity' => 'McpKey', 'entityId' => '1'], '"entity" must be');
		$this->error($this->key(false), 'files_entity_folder', ['entity' => 'Nope', 'entityId' => '1'], '"entity" must be');
	}
}
