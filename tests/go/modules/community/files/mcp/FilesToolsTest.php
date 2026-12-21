<?php

namespace go\modules\community\files\mcp;

use go\core\auth\TemporaryState;
use go\core\event\Listeners;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\Module;
use go\modules\community\files\service\FilesService;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\Server;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../mcp/McpFixtureTrait.php';

/**
 * The files tools of the MCP server only work when files are picked for the key, and only with the permissions of the
 * user on the folders
 */
class FilesToolsTest extends TestCase
{
	use \go\modules\community\mcp\McpFixtureTrait;

	private static User $owner;

	/** Folder of the owner that the MCP user may read */
	private static FileNode $readOnlyShare;

	/** Folder of the owner that the MCP user may not see */
	private static FileNode $private;

	/** File in the private folder */
	private static int $privateFileId;

	/** Folder in the read-only share, with an ACL of its own without the MCP user */
	private static FileNode $hiddenSub;

	private static AddressBook $addressBook;

	private $authState;

	/** @var string[] IDs of folders created by a test in the home folder of the MCP user */
	private array $created = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Server::class)) {
			self::markTestSkipped('The MCP module is required');
		}

		$authState = go()->getAuthState();
		try {
			self::setUpMcp();
			self::actAs(User::ID_SUPER_ADMIN);
			self::$owner = self::createMcpUser('fsowner');

			$home = (string) FilesService::system()->homeFolder((int) self::$owner->id)->id;
			self::$readOnlyShare = self::newFolder($home, 'readonly share', [self::$mcpUser->getPersonalGroup()->id => Acl::LEVEL_READ]);
			self::newFolder(self::$readOnlyShare->id, 'sub');
			// An own ACL starts as a copy of the parent's; null removes the group
			self::$hiddenSub = self::newFolder(self::$readOnlyShare->id, 'hidden', [self::$mcpUser->getPersonalGroup()->id => null]);
			self::$private = self::newFolder($home, 'private');
			self::$privateFileId = FilesService::system()->add((int) self::$private->id, 'secret', 'secret.txt')->id;

			self::$addressBook = new AddressBook();
			self::$addressBook->name = uniqid('fsbook');
			self::$addressBook->setAcl([self::$mcpUser->getPersonalGroup()->id => Acl::LEVEL_READ]);
			self::assertTrue(self::$addressBook->save(), self::$addressBook->getValidationErrorsAsString());

			// The module only adds the tools when the MCP module is available, which needs a license the tests don't
			// have. Listeners added at runtime last until the listeners are loaded again.
			Server::on(Server::EVENT_TOOL_PROVIDERS, Module::class, 'onMcpToolProviders');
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
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(self::$mcpUser->id);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		FilesService::system()->deleteFolders(array_map('intval', $this->created));
		go()->setAuthState($this->authState);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/**
	 * A folder, as the current user
	 *
	 * @param array<int, int|null>|null $acl Groups and levels for a folder with its own ACL, null for the ACL of the parent
	 */
	private static function newFolder(string $parentId, string $name, ?array $acl = null): FileNode
	{
		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parentId]);
		if ($acl !== null) {
			$folder->setAcl($acl);
		}
		self::assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		return $folder;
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
			$entity->entityTypeId = (string) FileNode::entityType()->getId();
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

	private function home(): string
	{
		return (string) FilesService::get()->homeFolder((int) go()->getUserId())->id;
	}

	/**
	 * A folder in the home folder of the MCP user, removed after the test
	 */
	private function createFolder(string $name): FileNode
	{
		$folder = self::newFolder($this->home(), uniqid($name));
		$this->created[] = $folder->id;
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

	private function upload(McpKey $key, FileNode $folder, string $name, string $content): array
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
	}

	/**
	 * Files are picked as one item, "All files", never as a JMAP entity type
	 */
	public function testPicking(): void
	{
		$this->assertFalse(McpKey::isPickable(FileNode::entityType()));
		$this->assertNull($this->key(true)->findEntity('FileNode'));

		$provider = new FilesToolProvider();
		$this->assertSame([FilesToolProvider::ALL], array_column($provider->getPickableItems(), 'entityId'));
		$this->assertTrue($provider->mayPick(FilesToolProvider::ALL, true));
		$this->assertFalse($provider->mayPick($this->home(), false), 'single folders can\'t be picked');
	}

	public function testListUploadAndDownload(): void
	{
		$key = $this->key(true);
		$folder = $this->createFolder('mcp');

		$roots = $this->ok($key, 'files_list', [])['folders'];
		$this->assertSame($this->home(), $roots[0]['folderId']);
		$this->assertSame('personal', $roots[0]['role']);
		$this->assertContains(self::$readOnlyShare->id, array_column($roots, 'folderId'), 'folders shared with the user');
		$this->assertNotContains(self::$private->id, array_column($roots, 'folderId'));
		$this->assertNotContains(FileNode::trash()->id, array_column($roots, 'folderId'));

		$file = $this->upload($key, $folder, 'notes.txt', 'Hello');
		$this->assertSame('notes.txt', $file['name']);
		$again = $this->upload($key, $folder, 'notes.txt', 'Hello again');
		$this->assertNotSame($file['fileId'], $again['fileId']);
		$this->assertNotSame('notes.txt', $again['name'], 'an existing file is never overwritten');
		$this->assertSame('Hello', FilesService::system()->contents((int) $file['fileId']));

		$list = $this->ok($this->key(false), 'files_list', ['folderId' => $folder->id]);
		$this->assertSame(2, $list['totalFiles']);
		$this->assertEqualsCanonicalizing([$file['name'], $again['name']], array_column($list['files'], 'name'));
		$this->assertCount(1, $this->ok($this->key(false), 'files_list', ['folderId' => $folder->id, 'limit' => 1])['files']);

		$download = $this->ok($this->key(false), 'files_download', ['fileId' => $file['fileId']]);
		$this->assertSame('Hello', file_get_contents(Blob::findById($download['blobId'])->path()));
		$this->assertNotNull(Blob::findReadable($download['blobId']), 'the user may read the blob with get_blob');
	}

	public function testCreateFolderAndMove(): void
	{
		$key = $this->key(true);
		$folder = $this->createFolder('mcp');
		$file = $this->upload($key, $folder, 'a.txt', 'A');

		$sub = $this->ok($key, 'files_create_folder', ['folderId' => $folder->id, 'name' => 'sub'])['folder'];
		$this->error($key, 'files_create_folder', ['folderId' => $folder->id, 'name' => 'sub'], 'already has an item named');

		$moved = $this->ok($key, 'files_move', ['fileIds' => [$file['fileId']], 'toFolderId' => $sub['folderId']]);
		$this->assertSame([$file['fileId']], $moved['files']);
		$this->assertSame($sub['folderId'], FileNode::findById($file['fileId'])->parentId);

		// A file with the same name is never overwritten
		$this->upload($key, $folder, 'a.txt', 'Other A');
		$this->error($key, 'files_move', ['fileIds' => [$file['fileId']], 'toFolderId' => $folder->id], 'already has an item named "a.txt"');

		$this->error($key, 'files_move', ['folderIds' => [$folder->id], 'toFolderId' => $sub['folderId']], 'into itself');
		$this->error($key, 'files_move', ['folderIds' => [$folder->id], 'toFolderId' => $folder->id], 'into itself');
		// Nothing moves when one of the items can't
		$loose = $this->upload($key, $this->createFolder('loose'), 'b.txt', 'B');
		$this->error($key, 'files_move', ['fileIds' => [$loose['fileId']], 'folderIds' => [$folder->id], 'toFolderId' => $sub['folderId']], 'into itself');
		$this->assertNotSame($sub['folderId'], FileNode::findById($loose['fileId'])->parentId);

		$moved = $this->ok($key, 'files_move', ['folderIds' => [$sub['folderId']], 'toFolderId' => $this->home()]);
		$this->created[] = $sub['folderId'];
		$this->assertSame([$sub['folderId']], $moved['folders']);
		$this->assertSame($this->home(), FileNode::findById($sub['folderId'])->parentId);
	}

	public function testReadOnlyKeyCanNotChangeFiles(): void
	{
		$key = $this->key(false);
		$folder = $this->createFolder('mcp');
		foreach (['files_create_folder' => ['folderId' => $folder->id, 'name' => 'x'], 'files_upload' => ['folderId' => $folder->id, 'blobId' => str_repeat('a', 40)], 'files_move' => ['folderIds' => [$folder->id], 'toFolderId' => $this->home()]] as $tool => $arguments) {
			$result = $this->call($key, $tool, $arguments);
			$this->assertTrue($result['isError'], $tool);
		}
		$this->assertSame($this->home(), FileNode::findById($folder->id)->parentId);
		$this->assertSame([], FilesService::system()->listFiles((int) $folder->id));
	}

	public function testKeyWithoutFilesIsRefused(): void
	{
		// Another provider's item gives no access to files
		$key = $this->key(null);
		$entity = new McpKeyEntity($key);
		$entity->entityTypeId = (string) FileNode::entityType()->getId();
		$entity->entityId = $this->home();
		$entity->mayWrite = true;
		$key->entities = [$entity];
		$this->error($key, 'files_list', [], 'aren\'t allowed for this key');
		$this->error($key, 'files_create_folder', ['folderId' => $this->home(), 'name' => 'x'], 'aren\'t allowed for this key');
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
			$this->error($key, 'files_upload', ['folderId' => $folder->id, 'blobId' => $blob->id], 'wasn\'t found');
		} finally {
			Blob::delete(['id' => $blob->id]);
		}
	}

	public function testPermissionsOfFoldersAreChecked(): void
	{
		$key = $this->key(true);
		$share = self::$readOnlyShare->id;
		$sub = FileNode::find()->selectSingleValue('node.id')->where(['node.parentId' => $share, 'node.name' => 'sub'])->single();
		$folder = $this->createFolder('mcp');

		$list = $this->ok($key, 'files_list', ['folderId' => $share]);
		$this->assertSame(['sub'], array_column($list['folders'], 'name'), 'not the subfolder the user may not read');
		$this->error($key, 'files_list', ['folderId' => self::$hiddenSub->id], 'wasn\'t found');
		$this->error($key, 'files_download', ['fileId' => (string) self::$privateFileId], 'wasn\'t found');
		$this->error($key, 'files_list', ['folderId' => self::$private->id], 'wasn\'t found');
		$this->error($key, 'files_create_folder', ['folderId' => self::$private->id, 'name' => 'x'], 'wasn\'t found');

		$this->error($key, 'files_create_folder', ['folderId' => $share, 'name' => 'x'], 'don\'t have permission');
		$blob = self::blob('x', 'x.txt');
		$this->error($key, 'files_upload', ['folderId' => $share, 'blobId' => $blob->id], 'don\'t have permission');
		$this->error($key, 'files_move', ['folderIds' => [(string) $sub], 'toFolderId' => $folder->id], 'don\'t have permission');
		$this->error($key, 'files_move', ['folderIds' => [$folder->id], 'toFolderId' => $share], 'don\'t have permission');
		$this->error($key, 'files_move', ['folderIds' => [self::$private->id], 'toFolderId' => $folder->id], 'wasn\'t found');

		$this->assertSame($share, FileNode::findById((string) $sub)->parentId);
	}

	public function testSystemFoldersAreNotMoved(): void
	{
		$folder = $this->createFolder('mcp');
		$this->error($this->key(true), 'files_move', ['folderIds' => [$this->home()], 'toFolderId' => $folder->id], 'system folder');
	}

	public function testTrashIsNotUsed(): void
	{
		$folder = $this->createFolder('mcp');
		$file = $this->upload($this->key(true), $folder, 'gone.txt', 'gone');
		FilesService::get()->delete((int) $file['fileId']);

		$this->error($this->key(true), 'files_list', ['folderId' => FileNode::trash()->id], 'wasn\'t found');
		$this->error($this->key(true), 'files_download', ['fileId' => $file['fileId']], 'wasn\'t found');
		self::actAs(User::ID_SUPER_ADMIN);
		FileNode::delete(['id' => $file['fileId']]);
	}

	public function testNamesAreValidated(): void
	{
		$key = $this->key(true);
		$folder = $this->createFolder('mcp')->id;
		foreach (['', ' ', '..', 'a/b', "a\nb", ['x']] as $name) {
			$this->error($key, 'files_create_folder', ['folderId' => $folder, 'name' => $name], '"name" must be');
		}
		foreach (['1 OR 1', '-1', null] as $id) {
			$this->error($key, 'files_list', ['folderId' => $id ?? [1]], '"folderId" must be');
		}
	}

	/**
	 * Search finds folders and files by the words in their name, but only those the user may read
	 */
	public function testSearch(): void
	{
		$key = $this->key(false);
		$word = uniqid('zq');
		$folder = $this->createFolder('mcp');
		$sub = self::newFolder($folder->id, $word . ' reports');
		$file = $this->upload($this->key(true), $sub, 'quarterly ' . $word . '.txt', 'Q');

		$result = $this->ok($key, 'files_search', ['query' => $word]);
		$this->assertSame([$sub->id], array_column($result['folders'], 'folderId'));
		$this->assertSame([$file['fileId']], array_column($result['files'], 'fileId'));
		$this->assertStringEndsWith($word . ' reports/quarterly ' . $word . '.txt', $result['files'][0]['path']);
		$this->assertFalse($result['moreFiles']);

		$this->assertSame([$file['fileId']], array_column($this->ok($key, 'files_search', ['query' => 'quarter ' . $word])['files'], 'fileId'), 'the start of a word matches');
		$this->assertSame([], $this->ok($key, 'files_search', ['query' => 'nomatch ' . $word])['files'], 'all words must match');

		$result = $this->ok($key, 'files_search', ['query' => $word, 'type' => 'file']);
		$this->assertArrayNotHasKey('folders', $result);
		$this->assertCount(1, $result['files']);

		// In a folder: only what's in it
		$result = $this->ok($key, 'files_search', ['query' => $word, 'folderId' => $folder->id]);
		$this->assertSame([$sub->id], array_column($result['folders'], 'folderId'));
		$this->assertSame([$file['fileId']], array_column($result['files'], 'fileId'));
		$result = $this->ok($key, 'files_search', ['query' => $word, 'folderId' => $sub->id]);
		$this->assertSame([], $result['folders'], 'not the folder itself');
		$this->assertSame([$file['fileId']], array_column($result['files'], 'fileId'));
		$other = $this->createFolder('other');
		$result = $this->ok($key, 'files_search', ['query' => $word, 'folderId' => $other->id]);
		$this->assertSame([], $result['folders']);
		$this->assertSame([], $result['files']);

		// Folders of other users that the user may not read
		self::actAs(User::ID_SUPER_ADMIN);
		$hidden = self::newFolder(self::$private->id, $word . ' hidden');
		try {
			self::actAs(self::$mcpUser->id);
			$result = $this->ok($key, 'files_search', ['query' => $word]);
			$this->assertNotContains($hidden->id, array_column($result['folders'], 'folderId'));
			$this->error($key, 'files_search', ['query' => $word, 'folderId' => self::$private->id], 'wasn\'t found');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			FilesService::system()->deleteFolders([(int) $hidden->id]);
			self::actAs(self::$mcpUser->id);
		}

		foreach (['', ' ', '!!', ['x']] as $query) {
			$this->error($key, 'files_search', ['query' => $query], '"query" must');
		}
		$this->error($key, 'files_search', ['query' => $word, 'type' => 'contact'], '"type" must');
		$this->error($this->key(null), 'files_search', ['query' => $word], 'files_search');
	}

	/**
	 * A file named like the search text comes first, then the newest
	 */
	public function testSearchRanksNames(): void
	{
		$key = $this->key(true);
		$word = uniqid('zr');
		$folder = $this->createFolder('mcp');
		$exact = $this->upload($key, $folder, $word . '.txt', 'exact');
		$named = $this->upload($key, $folder, 'notes ' . $word . ' 2026.txt', 'named');

		$result = $this->ok($this->key(false), 'files_search', ['query' => $word]);
		$this->assertSame([$exact['fileId'], $named['fileId']], array_column($result['files'], 'fileId'));

		$result = $this->ok($this->key(false), 'files_search', ['query' => $word, 'limit' => 1]);
		$this->assertSame([$exact['fileId']], array_column($result['files'], 'fileId'));
		$this->assertTrue($result['moreFiles']);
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
		$created = FilesService::system()->entityFolder(Contact::findById($contact->id));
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
			$privateFolder = FilesService::system()->entityFolder(Contact::findById($private->id));
			self::actAs(self::$mcpUser->id);

			$this->error($this->key(true), 'files_entity_folder', ['entity' => 'Contact', 'entityId' => (string) $private->id], 'wasn\'t found');
			$this->error($this->key(true), 'files_list', ['folderId' => (string) $privateFolder->id], 'wasn\'t found');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			FilesService::system()->deleteFolders(array_filter([(int) $created->id, isset($privateFolder) ? $privateFolder->id : 0]));
			Contact::delete(['addressBookId' => $privateBook->id]);
			AddressBook::delete(['id' => $privateBook->id]);
			self::actAs(self::$mcpUser->id);
		}
		$this->error($this->key(false), 'files_entity_folder', ['entity' => 'McpKey', 'entityId' => '1'], '"entity" must be');
		$this->error($this->key(false), 'files_entity_folder', ['entity' => 'Nope', 'entityId' => '1'], '"entity" must be');
	}
}
