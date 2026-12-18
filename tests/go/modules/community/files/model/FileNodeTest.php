<?php

namespace go\modules\community\files\model;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\model\Acl;
use go\core\model\User;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * FileNode through JMAP: the tree, names, the ACL model and the guards of FileNode/set
 *
 * The tests work in a top-level folder with its own ACL: the manager may manage, the writer may write, the reader may
 * read and the stranger has no access.
 */
class FileNodeTest extends TestCase
{
	private static User $manager;
	private static User $writer;
	private static User $reader;
	private static User $stranger;
	private static string $language;

	private $authState;
	private FileNode $root;

	public static function setUpBeforeClass(): void
	{
		// Acting as a new user switches to the language of that user
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::$manager = self::newUser();
			self::$writer = self::newUser();
			self::$reader = self::newUser();
			self::$stranger = self::newUser();
		} catch (Throwable $e) {
			self::cleanUpUsers();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::cleanUpUsers();
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUpUsers(): void
	{
		foreach (['manager', 'writer', 'reader', 'stranger'] as $user) {
			if (isset(self::$$user)) {
				User::delete(['id' => self::$$user->id]);
			}
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		$this->root = $this->createRoot();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			if (isset($this->root)) {
				FileNode::delete(['id' => $this->root->id]);
			}
		} finally {
			go()->setAuthState($this->authState);
		}
	}

	private static function newUser(): User
	{
		$name = uniqid('filenode');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private function createRoot(): FileNode
	{
		$root = new FileNode();
		$root->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => uniqid('filenodetest')]);
		$root->setAcl([
			self::$manager->getPersonalGroup()->id => Acl::LEVEL_MANAGE,
			self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ,
		]);
		$this->assertTrue($root->save(), $root->getValidationErrorsAsString());
		return $root;
	}

	/**
	 * Call a JMAP method as a user
	 */
	private function call(int $userId, string $method, array $params): array
	{
		self::actAs($userId);
		try {
			ob_start();
			(new Router())->run([[$method, $params, 'c1']], false);
			ob_end_clean();
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
		$responses = Response::get()->getData();
		$response = end($responses);
		$this->assertSame($method, $response[0], json_encode($response));
		// as the client gets it
		return json_decode(json_encode($response[1]), true);
	}

	/**
	 * Create nodes as a user, and return the results of FileNode/set by creation ID
	 */
	private function create(int $userId, array $create): array
	{
		return $this->call($userId, 'FileNode/set', ['create' => $create]);
	}

	/**
	 * Create a folder as the admin and return its ID
	 */
	private function folder(string $name, ?string $parentId = null, array $props = []): string
	{
		$node = new FileNode();
		$node->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parentId ?? $this->root->id] + $props);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		return $node->id;
	}

	/**
	 * Upload a blob as a user, who may then reference it
	 */
	private function blobId(string $content, int $userId = User::ID_SUPER_ADMIN): string
	{
		self::actAs($userId);
		try {
			$blob = Blob::fromString($content);
			$blob->name = 'test.txt';
			$blob->type = 'text/plain';
			$this->assertTrue($blob->save());
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
		return $blob->id;
	}

	private function file(string $name, string $parentId): string
	{
		$node = new FileNode();
		$node->setValues(['@type' => FileNode::TYPE_FILE, 'name' => $name, 'parentId' => $parentId, 'blobId' => $this->blobId($name)]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		return $node->id;
	}

	private function aclIdOf(string $id): int
	{
		return (int) go()->getDbConnection()->selectSingleValue('aclId')->from('files_node')->where('id', '=', $id)->single();
	}

	/**
	 * @return array<int, int> group ID => level
	 */
	private function groupLevels(int $aclId): array
	{
		$rows = go()->getDbConnection()->select('groupId, level')->from('core_acl_group')
			->where('aclId', '=', $aclId)->orderBy(['groupId' => 'ASC'])->all();
		return array_column($rows, 'level', 'groupId');
	}

	/**
	 * @return array<int, int> ancestor ID => depth
	 */
	private function ancestorsOf(string $id): array
	{
		$rows = go()->getDbConnection()->select('ancestorId, depth')->from('files_node_tree')
			->where('nodeId', '=', $id)->all();
		return array_column($rows, 'depth', 'ancestorId');
	}

	public function testNodesInheritTheAclAndJoinTheTree(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$file = $this->file('c.txt', $b);

		$this->assertSame($this->aclIdOf($this->root->id), $this->aclIdOf($file));
		$this->assertEquals([$this->root->id => 3, $a => 2, $b => 1, $file => 0], $this->ancestorsOf($file));
	}

	public function testReaderMayReadButNotChange(): void
	{
		$file = $this->file('read.txt', $this->root->id);

		$get = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$file]]);
		$this->assertCount(1, $get['list']);
		$this->assertSame('File', $get['list'][0]['@type']);

		$set = $this->create(self::$reader->id, ['n' => ['@type' => 'Directory', 'name' => 'x', 'parentId' => $this->root->id]]);
		$this->assertSame('forbidden', $set['notCreated']['n']['type']);

		$set = $this->call(self::$reader->id, 'FileNode/set', ['update' => [$file => ['name' => 'renamed.txt']]]);
		$this->assertSame('forbidden', $set['notUpdated'][$file]['type']);

		$set = $this->call(self::$reader->id, 'FileNode/set', ['destroy' => [$file]]);
		$this->assertSame('forbidden', $set['notDestroyed'][$file]['type']);
	}

	public function testWriterMayCreateAndRenameButNotDestroy(): void
	{
		$set = $this->create(self::$writer->id, ['n' => ['@type' => 'Directory', 'name' => 'new', 'parentId' => $this->root->id]]);
		$id = $set['created']['n']['id'] ?? null;
		$this->assertNotNull($id, json_encode($set));

		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$id => ['name' => 'renamed']]]);
		$this->assertArrayHasKey($id, $set['updated'], json_encode($set));

		$set = $this->call(self::$writer->id, 'FileNode/set', ['destroy' => [$id]]);
		$this->assertSame('forbidden', $set['notDestroyed'][$id]['type']);
	}

	public function testStrangerCantFindAnything(): void
	{
		$file = $this->file('secret.txt', $this->root->id);

		$get = $this->call(self::$stranger->id, 'FileNode/get', ['ids' => [$file, $this->root->id]]);
		$this->assertEmpty($get['list']);
		$this->assertEqualsCanonicalizing([$file, $this->root->id], $get['notFound']);

		$query = $this->call(self::$stranger->id, 'FileNode/query', ['filter' => ['ancestorId' => $this->root->id]]);
		$this->assertEmpty($query['ids']);
	}

	public function testOnlyAdminsCreateAtTheTopLevel(): void
	{
		$set = $this->create(self::$manager->id, ['n' => ['@type' => 'Directory', 'name' => uniqid('top')]]);
		$this->assertSame('forbidden', $set['notCreated']['n']['type']);
	}

	public function testNamesMustBeValid(): void
	{
		$names = ['', '.', '..', 'a/b', "a\x01b", "e\u{0301}", str_repeat('x', 256)];
		$create = [];
		foreach ($names as $i => $name) {
			$create['n' . $i] = ['@type' => 'Directory', 'name' => $name, 'parentId' => $this->root->id];
		}
		$set = $this->create(self::$manager->id, $create);
		foreach ($names as $i => $name) {
			$this->assertSame('invalidProperties', $set['notCreated']['n' . $i]['type'] ?? null, 'Name ' . json_encode($name));
		}

		$set = $this->create(self::$manager->id, ['ok' => ['@type' => 'Directory', 'name' => "\u{00e9}t\u{00e9} " . str_repeat('x', 240), 'parentId' => $this->root->id]]);
		$this->assertArrayHasKey('ok', $set['created'] ?? [], json_encode($set));
	}

	public function testNamesAreUniquePerFolder(): void
	{
		$a = $this->folder('a');
		$this->file('same.txt', $a);

		$blobId = $this->blobId('other', self::$manager->id);
		$set = $this->create(self::$manager->id, [
			'dup' => ['@type' => 'File', 'name' => 'same.txt', 'parentId' => $a, 'blobId' => $blobId],
			'case' => ['@type' => 'File', 'name' => 'SAME.txt', 'parentId' => $a, 'blobId' => $blobId],
			'other' => ['@type' => 'File', 'name' => 'same.txt', 'parentId' => $this->root->id, 'blobId' => $blobId],
		]);
		$this->assertArrayHasKey('dup', $set['notCreated'] ?? [], json_encode($set));
		$this->assertArrayHasKey('case', $set['created'], 'Names are case sensitive');
		$this->assertArrayHasKey('other', $set['created']);

		$name = $this->root->name;
		$top = new FileNode();
		$top->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name]);
		$this->assertFalse($top->save(), 'Two top-level folders with the same name');
	}

	public function testAFileNeedsContentAndAFolderHasNone(): void
	{
		$set = $this->create(self::$manager->id, [
			'file' => ['@type' => 'File', 'name' => 'empty', 'parentId' => $this->root->id],
			'dir' => ['@type' => 'Directory', 'name' => 'dir', 'parentId' => $this->root->id, 'blobId' => $this->blobId('x', self::$manager->id)],
		]);
		$this->assertSame('invalidProperties', $set['notCreated']['file']['type'] ?? null, json_encode($set));
		$this->assertSame('invalidProperties', $set['notCreated']['dir']['type'] ?? null, json_encode($set));
	}

	public function testANodeOnlyHasThePropertiesOfItsType(): void
	{
		$file = $this->file('props.txt', $this->root->id);
		$get = $this->call(self::$manager->id, 'FileNode/get', ['ids' => [$file, $this->root->id]]);
		$byId = array_column($get['list'], null, 'id');

		$this->assertSame('text/plain', $byId[$file]['mediaType'] ?? 'text/plain');
		$this->assertArrayHasKey('blobId', $byId[$file]);
		$this->assertArrayNotHasKey('myRights', $byId[$file]);
		$this->assertArrayNotHasKey('role', $byId[$file]);

		$this->assertSame('Directory', $byId[$this->root->id]['@type']);
		$this->assertArrayNotHasKey('blobId', $byId[$this->root->id]);
		$this->assertTrue($byId[$this->root->id]['myRights']['mayShare']);
	}

	public function testMovingNeedsDeleteOnTheNodeAndWriteOnTheFolder(): void
	{
		$readOnly = $this->folder('readonly', null, ['acl' => [
			self::$manager->getPersonalGroup()->id => Acl::LEVEL_READ,
			self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
		]]);
		$writable = $this->folder('writable');
		$file = $this->file('move.txt', $this->root->id);

		// the manager can't write in the target
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$file => ['parentId' => $readOnly]]]);
		$this->assertSame('forbidden', $set['notUpdated'][$file]['type'] ?? null, json_encode($set));

		// the writer may write in the target, but not delete the file in its folder
		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$file => ['parentId' => $writable]]]);
		$this->assertSame('forbidden', $set['notUpdated'][$file]['type'] ?? null, json_encode($set));

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$file => ['parentId' => $writable]]]);
		$this->assertArrayHasKey($file, $set['updated'] ?? [], json_encode($set));
	}

	public function testAFolderCantMoveIntoItself(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);

		foreach ([$a, $b] as $target) {
			$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['parentId' => $target]]]);
			$this->assertSame('invalidProperties', $set['notUpdated'][$a]['type'] ?? null, json_encode($set));
		}
	}

	public function testMovingAFolderMovesItsSubtreeToTheAclOfTheNewFolder(): void
	{
		$own = $this->folder('own', null, ['acl' => [self::$manager->getPersonalGroup()->id => Acl::LEVEL_MANAGE]]);
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$file = $this->file('f.txt', $b);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['parentId' => $own]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));

		$this->assertEquals([$this->root->id => 4, $own => 3, $a => 2, $b => 1, $file => 0], $this->ancestorsOf($file));
		foreach ([$a, $b, $file] as $id) {
			$this->assertSame($this->aclIdOf($own), $this->aclIdOf($id));
		}

		$query = $this->call(self::$manager->id, 'FileNode/query', ['filter' => ['ancestorId' => $own]]);
		$this->assertEqualsCanonicalizing([$a, $b, $file], $query['ids']);
	}

	public function testAnOwnAclIsACopyAndStopsInheritance(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$nested = $this->folder('nested', $b, ['acl' => [self::$manager->getPersonalGroup()->id => Acl::LEVEL_MANAGE]]);
		$file = $this->file('f.txt', $b);
		$rootAcl = $this->aclIdOf($this->root->id);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['hasOwnAcl' => true]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));

		$own = $this->aclIdOf($a);
		$this->assertNotSame($rootAcl, $own);
		$this->assertSame($own, $this->aclIdOf($b));
		$this->assertSame($own, $this->aclIdOf($file));
		$this->assertNotSame($own, $this->aclIdOf($nested), 'A folder with its own ACL keeps it');
		$this->assertEquals($this->groupLevels($rootAcl), $this->groupLevels($own), 'Nobody loses or gains access');

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['hasOwnAcl' => false]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertSame($rootAcl, $this->aclIdOf($file));
	}

	public function testChangingTheAclNeedsManage(): void
	{
		$a = $this->folder('a');
		foreach ([['hasOwnAcl' => true], ['acl' => [self::$writer->getPersonalGroup()->id => Acl::LEVEL_MANAGE]]] as $patch) {
			$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$a => $patch]]);
			$this->assertSame('forbidden', $set['notUpdated'][$a]['type'] ?? null, json_encode($set));
		}
		$this->assertSame($this->aclIdOf($this->root->id), $this->aclIdOf($a));
	}

	public function testProtectedFoldersCantBeRenamedMovedOrDestroyed(): void
	{
		$home = new FileNode();
		$home->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => 'home', 'parentId' => $this->root->id]);
		$home->setRoleInternal('home');
		$this->assertTrue($home->save());
		$a = $this->folder('a');
		$entityFolder = $this->folder('entity', $a);
		$e = FileNode::findById($entityFolder);
		$e->setEntityInternal(\go\core\model\User::entityType()->getId(), self::$manager->id);
		$this->assertTrue($e->save());

		foreach ([$home->id, $entityFolder] as $id) {
			$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['name' => 'renamed']]]);
			$this->assertSame('forbidden', $set['notUpdated'][$id]['type'] ?? null, json_encode($set));
			$target = $id === $entityFolder ? $this->root->id : $a;
			$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['parentId' => $target]]]);
			$this->assertSame('forbidden', $set['notUpdated'][$id]['type'] ?? null, json_encode($set));
			$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$id]]);
			$this->assertSame('forbidden', $set['notDestroyed'][$id]['type'] ?? null, json_encode($set));
		}

		// nor as part of a subtree
		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$a], 'onDestroyRemoveChildren' => true]);
		$this->assertSame('forbidden', $set['notDestroyed'][$a]['type'] ?? null, json_encode($set));
		$this->assertNotNull(FileNode::findById($entityFolder));
	}

	public function testDestroyingAFolderWithNodesNeedsOnDestroyRemoveChildren(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$file = $this->file('f.txt', $b);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$a]]);
		$this->assertSame('nodeHasChildren', $set['notDestroyed'][$a]['type'] ?? null, json_encode($set));

		// unless the children are destroyed in the same call
		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$file, $b]]);
		$this->assertEqualsCanonicalizing([$file, $b], $set['destroyed'], json_encode($set));

		$c = $this->folder('c', $a);
		$this->file('g.txt', $c);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$a], 'onDestroyRemoveChildren' => true]);
		$this->assertSame([$a], $set['destroyed'], json_encode($set));
		$this->assertNull(FileNode::findById($c));
		$this->assertEmpty($this->ancestorsOf($c));
	}

	public function testDestroyingASubtreeNeedsDeleteOnAllOfIt(): void
	{
		$a = $this->folder('a');
		$this->folder('locked', $a, ['acl' => [
			self::$manager->getPersonalGroup()->id => Acl::LEVEL_WRITE,
		]]);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['destroy' => [$a], 'onDestroyRemoveChildren' => true]);
		$this->assertSame('forbidden', $set['notDestroyed'][$a]['type'] ?? null, json_encode($set));
	}

	public function testWriteCountsAsDeleteInTheFolderOfAnEntity(): void
	{
		$this->assertFalse(FileNode::rightsForLevel(Acl::LEVEL_WRITE)['mayDelete']);
		$this->assertTrue(FileNode::rightsForLevel(Acl::LEVEL_WRITE, true)['mayDelete']);
		$this->assertFalse(FileNode::rightsForLevel(Acl::LEVEL_READ, true)['mayDelete']);
	}

	public function testAChangeOfTheAclIsLoggedForTheSubtree(): void
	{
		$a = $this->folder('a');
		$file = $this->file('f.txt', $a);

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['hasOwnAcl' => true]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));

		$aclId = go()->getDbConnection()->selectSingleValue('aclId')->from('core_change')
			->where(['entityTypeId' => FileNode::entityType()->getId(), 'entityId' => $file])
			->orderBy(['modSeq' => 'DESC'])->single();
		$this->assertSame($this->aclIdOf($a), (int) $aclId);
	}
}
