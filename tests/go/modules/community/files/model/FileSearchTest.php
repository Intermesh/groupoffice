<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;

/**
 * The search entries of nodes: who finds them, and that they follow renames, moves, ACL changes, the trash and deletes
 */
class FileSearchTest extends FileNodeTestCase
{
	/**
	 * A word that no other node has
	 */
	private function word(): string
	{
		return 'zq' . substr(str_shuffle(str_repeat('abcdefghijklmnopqrstuvwxy', 3)), 0, 12);
	}

	/**
	 * The search entry of a node, with its number of words
	 */
	private function entry(string $id): ?array
	{
		$row = go()->getDbConnection()->select('s.id, s.name, s.description, s.aclId, s.filter')->from('core_search', 's')
			->where('s.entityTypeId', '=', FileNode::entityType()->getId())->andWhere('s.entityId', '=', $id)->single();
		if (!$row) {
			return null;
		}
		$row['words'] = (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('core_search_word')
			->where('searchId', '=', $row['id'])->single();
		return $row;
	}

	/**
	 * The IDs of the nodes that a user finds with the text filter of FileNode/query
	 */
	private function find(int $userId, string $text): array
	{
		return $this->call($userId, 'FileNode/query', ['filter' => ['text' => $text]])['ids'];
	}

	/**
	 * The names that a user finds with the global search
	 */
	private function globalSearch(int $userId, string $text): array
	{
		$query = $this->call($userId, 'Search/query', ['filter' => ['text' => $text, 'entities' => ['FileNode']]]);
		if (!$query['ids']) {
			return [];
		}
		$get = $this->call($userId, 'Search/get', ['ids' => $query['ids'], 'properties' => ['name']]);
		return array_column($get['list'], 'name');
	}

	public function testANodeIsFoundByNameAndComment(): void
	{
		$word = $this->word();
		$folder = $this->folder('docs');
		$id = $this->file("$word report.txt", $folder);

		$this->assertSame([$id], $this->find(self::$reader->id, $word));
		$this->assertSame([$id], $this->find(self::$reader->id, substr($word, 0, 8)), 'By the start of a word');
		$this->assertSame(["$word report.txt"], $this->globalSearch(self::$reader->id, $word));
		$this->assertSame([], $this->find(self::$stranger->id, $word));
		$this->assertSame([], $this->globalSearch(self::$stranger->id, $word));

		$entry = $this->entry($id);
		$this->assertSame($this->root->name . '/docs', $entry['description']);
		$this->assertSame('File', $entry['filter']);
		$this->assertSame('Directory', $this->entry($folder)['filter']);

		$comment = $this->word();
		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$id => ['comment' => "about $comment"]]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertSame([$id], $this->find(self::$reader->id, $comment));
	}

	/**
	 * What macOS stores through WebDAV is in no list, but it exists
	 */
	public function testFilesOfMacOsAreHidden(): void
	{
		$word = $this->word();
		$folder = $this->folder('docs');
		$metadata = $this->file("._$word.txt", $folder);
		$store = $this->file('.DS_Store', $folder);
		$visible = [$this->file("$word.txt", $folder), $this->folder("._$word", $folder), $this->file("a._$word", $folder)];
		$hidden = [$metadata, $store];

		$list = fn(array $filter) => $this->call(self::$reader->id, 'FileNode/query', ['filter' => ['parentId' => $folder] + $filter])['ids'];
		$this->assertEqualsCanonicalizing($hidden, $list(['isSystemFile' => true]));
		$this->assertEqualsCanonicalizing($visible, $list(['isSystemFile' => false]));
		$this->assertEqualsCanonicalizing([...$visible, ...$hidden], $list([]));

		$this->assertSame(0, $this->entry($metadata)['words']);
		$this->assertGreaterThan(0, $this->entry($visible[0])['words']);

		$page = \go\modules\community\files\http\SharedPage::listing(FileNode::findById($folder), 'abc');
		$this->assertStringContainsString("$word.txt", $page);
		$this->assertStringNotContainsString("._$word.txt", $page);
		$this->assertStringNotContainsString('.DS_Store', $page);
	}

	public function testTopLevelFoldersAreNotSearchable(): void
	{
		$this->assertSame(0, $this->entry($this->root->id)['words'] ?? 0);
		$this->assertSame([], $this->find(self::$reader->id, $this->root->name));
	}

	public function testARenameOrMoveUpdatesThePathOfWhatsInIt(): void
	{
		$a = $this->folder('a');
		$sub = $this->folder('sub', $a);
		$id = $this->file('x.txt', $sub);

		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$a => ['name' => 'renamed']]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertSame($this->root->name . '/renamed/sub', $this->entry($id)['description']);
		$this->assertSame($this->root->name . '/renamed', $this->entry($sub)['description']);

		$b = $this->folder('b');
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$a => ['parentId' => $b]]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertSame($this->root->name . '/b/renamed/sub', $this->entry($id)['description']);
	}

	public function testAnOwnAclOfAFolderHidesWhatsInItFromThoseWhoLostAccess(): void
	{
		$word = $this->word();
		$folder = $this->folder('secret');
		$sub = $this->folder('sub', $folder);
		$id = $this->file("$word.txt", $sub);
		$this->assertSame(["$word.txt"], $this->globalSearch(self::$reader->id, $word));

		$rootLevels = $this->groupLevels($this->aclIdOf($this->root->id));
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['acl' => [
			self::$reader->getPersonalGroup()->id => null,
		]]]]);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));
		$this->assertEquals($rootLevels, $this->groupLevels($this->aclIdOf($this->root->id)), 'Not the ACL it inherited');

		$this->assertSame($this->aclIdOf($id), (int) $this->entry($id)['aclId']);
		$this->assertSame([], $this->globalSearch(self::$reader->id, $word));
		$this->assertSame([], $this->find(self::$reader->id, $word));
		$this->assertSame(["$word.txt"], $this->globalSearch(self::$manager->id, $word));
	}

	public function testAMoveGivesWhatsInItTheSearchAclOfItsNewPlace(): void
	{
		$word = $this->word();
		$private = $this->folder('private', null, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$folder = $this->folder('moving');
		$id = $this->file("$word.txt", $this->folder('sub', $folder));
		$this->assertSame(["$word.txt"], $this->globalSearch(self::$reader->id, $word));

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['parentId' => $private]]]);
		$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));
		$this->assertSame([], $this->globalSearch(self::$reader->id, $word));
	}

	public function testWhatsInTheTrashIsNotFoundUntilItIsRestored(): void
	{
		$word = $this->word();
		$folder = $this->folder("$word folder");
		$id = $this->file("$word.txt", $this->folder('sub', $folder));
		$file = $this->file("$word single.txt", $this->root->id);
		$this->assertCount(3, $this->find(self::$manager->id, $word));

		FileNode::findById($folder)->moveToTrash();
		FileNode::findById($file)->moveToTrash();
		$this->assertSame([], $this->find(self::$manager->id, $word));
		$this->assertSame([], $this->globalSearch(self::$reader->id, $word));
		$this->assertNotNull($this->entry($id), 'The entry stays for the links of the node');

		FileNode::findById($folder)->restore();
		FileNode::findById($file)->restore();
		$this->assertCount(3, $this->find(self::$manager->id, $word));
		$this->assertSame($this->root->name . "/$word folder/sub", $this->entry($id)['description']);
	}

	public function testTheFolderOfAnExcludedEntityIsNotSearchable(): void
	{
		$word = $this->word();
		$typeId = \go\core\model\User::entityType()->getId();
		$cache = new \ReflectionProperty(FileNode::class, 'searchExcludedEntityTypeIds');
		$cache->setValue(null, [$typeId]);
		try {
			$entityFolder = new FileNode();
			$entityFolder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => 'ticket', 'parentId' => $this->root->id]);
			$entityFolder->setEntityInternal($typeId, self::$reader->id);
			$this->assertTrue($entityFolder->save(), $entityFolder->getValidationErrorsAsString());
			$id = $this->file("$word.txt", $this->folder('sub', $entityFolder->id));
			$this->assertSame([], $this->find(self::$manager->id, $word));
			$this->assertSame(0, $this->entry($entityFolder->id)['words'], 'Not the entity folder itself');

			$folder = $this->folder("$word folder");
			$this->file("$word inside.txt", $folder);
			$this->assertCount(2, $this->find(self::$manager->id, $word));
			$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$folder => ['parentId' => $entityFolder->id]]]);
			$this->assertArrayHasKey($folder, $set['updated'] ?? [], json_encode($set));
			$this->assertSame([], $this->find(self::$manager->id, $word), 'Not what moves into it');
		} finally {
			$cache->setValue(null, null);
		}
	}

	public function testTheTextFilterUsesTheNameWhenFilesAreLeftOutOfTheSearch(): void
	{
		$word = $this->word();
		$id = $this->file("$word.txt", $this->root->id);
		$settings = go()->getSettings();
		$old = $settings->getSearchExcludedEntities();
		$settings->setSearchExcludedEntities(array_merge($old, ['FileNode']));
		\go\core\model\Search::resetExcludedEntityTypeIds();
		try {
			$this->assertTrue(FileNode::findById($id)->saveSearch());
			$this->assertSame(0, $this->entry($id)['words']);
			$this->assertSame([$id], $this->find(self::$reader->id, $word));
			$this->assertSame([], $this->find(self::$stranger->id, $word));
		} finally {
			$settings->setSearchExcludedEntities($old);
			\go\core\model\Search::resetExcludedEntityTypeIds();
		}
	}

	public function testDeletingAFolderDeletesTheEntriesOfWhatsInIt(): void
	{
		$folder = $this->folder('gone');
		$sub = $this->folder('sub', $folder);
		$id = $this->file('x.txt', $sub);
		$this->assertNotNull($this->entry($id));

		$this->assertTrue(FileNode::delete(['id' => $folder]));
		$this->assertNull($this->entry($folder));
		$this->assertNull($this->entry($sub));
		$this->assertNull($this->entry($id));
	}

	public function testALongNameIsSaved(): void
	{
		$name = str_repeat('a', 246) . '.txt';
		$id = $this->file($name, $this->root->id);
		$this->assertStringStartsWith('aaaa', $this->entry($id)['name']);
		$this->assertLessThanOrEqual(100, mb_strlen($this->entry($id)['name']));
	}
}
