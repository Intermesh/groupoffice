<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;

/**
 * FileNode through JMAP: the tree, names, the ACL model and the guards of FileNode/set
 */
class FileNodeTest extends FileNodeTestCase
{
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

	public function testChangingTheAclOfAnInheritingFolderLeavesTheInheritedOne(): void
	{
		$a = $this->folder('a');
		$file = $this->file('f.txt', $a);
		$rootAcl = $this->aclIdOf($this->root->id);
		$rootLevels = $this->groupLevels($rootAcl);

		// read first, as a client does, so the inherited ACL is loaded
		$this->call(self::$manager->id, 'FileNode/get', ['ids' => [$a], 'properties' => ['acl']]);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['acl' => [self::$reader->getPersonalGroup()->id => null]]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));

		$this->assertEquals($rootLevels, $this->groupLevels($rootAcl));
		$this->assertNotSame($rootAcl, $this->aclIdOf($a));
		$this->assertArrayNotHasKey(self::$reader->getPersonalGroup()->id, $this->groupLevels($this->aclIdOf($a)));
		$get = $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$file], 'properties' => ['id']]);
		$this->assertSame([$file], $get['notFound']);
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

	/**
	 * FileNode/path gives the names from the top, also of folders that the user may not read
	 */
	public function testPathOfWhatTheUserMayRead(): void
	{
		$closed = $this->folder('closed', null, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$open = $this->folder('open', $closed, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$file = $this->file('file.txt', $open);

		$path = $this->root->name . '/closed/open';
		$this->assertSame(['path' => $path], $this->call(self::$reader->id, 'FileNode/path', ['id' => $open]));
		$this->assertSame(['path' => $path . '/file.txt'], $this->call(self::$reader->id, 'FileNode/path', ['id' => $file]));

		foreach ([[self::$reader, $closed], [self::$stranger, $file], [self::$reader, '999999999']] as [$user, $id]) {
			$response = $this->callRaw($user->id, 'FileNode/path', ['id' => $id]);
			$this->assertSame(['error', 'notFound'], [$response[0], $response[1]['type'] ?? null], json_encode($response));
		}
		$this->assertSame('invalidArguments', $this->callRaw(self::$reader->id, 'FileNode/path', [])[1]['type'] ?? null);
	}
}
