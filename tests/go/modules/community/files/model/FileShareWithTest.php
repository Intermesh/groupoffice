<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;

/**
 * shareWith of JMAP FileNode: the users in the own ACL of a folder, by principal id
 */
class FileShareWithTest extends FileNodeTestCase
{
	private static function rights(int $level): array
	{
		return FileNode::rightsForLevel($level);
	}

	private function shareWith(int $userId, string $id): ?array
	{
		$get = $this->call($userId, 'FileNode/get', ['ids' => [$id], 'properties' => ['shareWith']]);
		$this->assertArrayHasKey(0, $get['list'], json_encode($get));
		return $get['list'][0]['shareWith'] ?? null;
	}

	private function update(int $userId, string $id, array $patch): array
	{
		return $this->call($userId, 'FileNode/set', ['update' => [$id => $patch]]);
	}

	public function testItListsTheUsersOfTheOwnAcl(): void
	{
		$shareWith = $this->shareWith(self::$manager->id, $this->root->id);
		$this->assertSame(self::rights(Acl::LEVEL_MANAGE), $shareWith[self::$manager->id] ?? null, json_encode($shareWith));
		$this->assertSame(self::rights(Acl::LEVEL_WRITE), $shareWith[self::$writer->id]);
		$this->assertSame(self::rights(Acl::LEVEL_READ), $shareWith[self::$reader->id]);
		$this->assertArrayNotHasKey(Group::ID_ADMINS, array_diff_key($shareWith, [User::ID_SUPER_ADMIN => true]), 'Groups have no principal');

		$this->assertNull($this->shareWith(self::$writer->id, $this->root->id), 'Only for who may share');
		$this->assertNull($this->shareWith(self::$manager->id, $this->folder('a')), 'Not what it inherits');
		$file = $this->file('f.txt', $this->root->id);
		$get = $this->call(self::$manager->id, 'FileNode/get', ['ids' => [$file], 'properties' => ['shareWith']]);
		$this->assertArrayNotHasKey('shareWith', $get['list'][0], 'A file has none');
	}

	public function testSettingItReplacesTheUsersButNotTheGroups(): void
	{
		$this->update(User::ID_SUPER_ADMIN, $this->root->id, ['acl' => [Group::ID_INTERNAL => Acl::LEVEL_READ]]);
		$set = $this->update(self::$manager->id, $this->root->id, ['shareWith' => [
			self::$manager->id => self::rights(Acl::LEVEL_MANAGE),
			self::$writer->id => self::rights(Acl::LEVEL_READ),
			self::$stranger->id => self::rights(Acl::LEVEL_DELETE),
		]]);
		$this->assertArrayHasKey($this->root->id, $set['updated'] ?? [], json_encode($set));

		$levels = $this->groupLevels($this->aclIdOf($this->root->id));
		$this->assertSame(Acl::LEVEL_READ, $levels[self::$writer->getPersonalGroup()->id] ?? null);
		$this->assertSame(Acl::LEVEL_DELETE, $levels[self::$stranger->getPersonalGroup()->id] ?? null);
		$this->assertArrayNotHasKey(self::$reader->getPersonalGroup()->id, $levels, 'Left out, so removed');
		$this->assertSame(Acl::LEVEL_READ, $levels[Group::ID_INTERNAL] ?? null, 'A group stays');

		// a patch of one entry, and rights that are all false remove it
		$set = $this->update(self::$manager->id, $this->root->id, [
			'shareWith/' . self::$writer->id => self::rights(Acl::LEVEL_WRITE),
			'shareWith/' . self::$stranger->id => array_fill_keys(array_keys(self::rights(0)), false),
		]);
		$this->assertArrayHasKey($this->root->id, $set['updated'] ?? [], json_encode($set));
		$levels = $this->groupLevels($this->aclIdOf($this->root->id));
		$this->assertSame(Acl::LEVEL_WRITE, $levels[self::$writer->getPersonalGroup()->id] ?? null);
		$this->assertArrayNotHasKey(self::$stranger->getPersonalGroup()->id, $levels);
		$this->assertSame(Acl::LEVEL_MANAGE, $levels[self::$manager->getPersonalGroup()->id] ?? null);
	}

	public function testAnInheritingFolderGetsItsOwnAcl(): void
	{
		$a = $this->folder('a');
		$file = $this->file('f.txt', $a);
		$rootAcl = $this->aclIdOf($this->root->id);
		$rootLevels = $this->groupLevels($rootAcl);
		$state = $this->call(self::$stranger->id, 'FileNode/get', ['ids' => []])['state'];

		// null, so the whole map
		$set = $this->update(self::$manager->id, $a, ['shareWith' => [self::$stranger->id => self::rights(Acl::LEVEL_READ)]]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));

		$this->assertEquals($rootLevels, $this->groupLevels($rootAcl), "The parent's ACL doesn't change");
		$this->assertNotSame($rootAcl, $this->aclIdOf($a));
		$shareWith = $this->shareWith(self::$manager->id, $a);
		$this->assertSame(self::rights(Acl::LEVEL_READ), $shareWith[self::$stranger->id] ?? null);
		$this->assertSame(self::rights(Acl::LEVEL_WRITE), $shareWith[self::$writer->id] ?? null, 'Nobody loses access');

		$this->assertSame([$file], array_column($this->call(self::$stranger->id, 'FileNode/get', ['ids' => [$file], 'properties' => ['id']])['list'], 'id'));
		$changes = $this->call(self::$stranger->id, 'FileNode/changes', ['sinceState' => $state]);
		$this->assertEqualsCanonicalizing([$a, $file], array_merge($changes['created'] ?? [], $changes['updated']), 'A client that syncs gets them');
	}

	public function testTheRightsMustBeThoseOfOneLevel(): void
	{
		$before = $this->groupLevels($this->aclIdOf($this->root->id));
		foreach ([
			[self::$reader->id => ['mayRead' => true, 'mayShare' => true]],
			[self::$reader->id => self::rights(Acl::LEVEL_READ) + ['mayFly' => true]],
			[self::$reader->id => ['mayRead' => 'yes']],
			['999999999' => self::rights(Acl::LEVEL_READ)],
			['Contact:1' => self::rights(Acl::LEVEL_READ)],
		] as $entries) {
			$set = $this->update(self::$manager->id, $this->root->id, ['shareWith' => $entries + [self::$manager->id => self::rights(Acl::LEVEL_MANAGE)]]);
			$this->assertSame('invalidProperties', $set['notUpdated'][$this->root->id]['type'] ?? null, json_encode($set));
			$this->assertSame(['shareWith'], $set['notUpdated'][$this->root->id]['properties']);
		}
		$this->assertEquals($before, $this->groupLevels($this->aclIdOf($this->root->id)));

		// missing rights are false
		$set = $this->update(self::$manager->id, $this->root->id, ['shareWith/' . self::$reader->id => ['mayRead' => true]]);
		$this->assertArrayHasKey($this->root->id, $set['updated'] ?? [], json_encode($set));
	}

	public function testALevelThatReadsTheSameStays(): void
	{
		$this->update(User::ID_SUPER_ADMIN, $this->root->id, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_CREATE]]);
		$shareWith = $this->shareWith(self::$manager->id, $this->root->id);
		$this->assertSame(self::rights(Acl::LEVEL_READ), $shareWith[self::$reader->id]);

		$set = $this->update(self::$manager->id, $this->root->id, ['shareWith' => $shareWith]);
		$this->assertArrayHasKey($this->root->id, $set['updated'] ?? [], json_encode($set));
		$this->assertSame(Acl::LEVEL_CREATE, $this->groupLevels($this->aclIdOf($this->root->id))[self::$reader->getPersonalGroup()->id] ?? null);

		// a new entry with these rights gets read
		$this->update(self::$manager->id, $this->root->id, ['shareWith/' . self::$stranger->id => self::rights(Acl::LEVEL_READ)]);
		$this->assertSame(Acl::LEVEL_READ, $this->groupLevels($this->aclIdOf($this->root->id))[self::$stranger->getPersonalGroup()->id] ?? null);
	}

	public function testChangingItNeedsMayShare(): void
	{
		$before = $this->groupLevels($this->aclIdOf($this->root->id));
		$set = $this->update(self::$writer->id, $this->root->id, ['shareWith' => [self::$writer->id => self::rights(Acl::LEVEL_MANAGE)]]);
		$this->assertSame('forbidden', $set['notUpdated'][$this->root->id]['type'] ?? null, json_encode($set));
		$this->assertEquals($before, $this->groupLevels($this->aclIdOf($this->root->id)));

		// what they read, null, changes nothing
		$set = $this->update(self::$writer->id, $this->root->id, ['shareWith' => null]);
		$this->assertArrayHasKey($this->root->id, $set['updated'] ?? [], json_encode($set));
		$this->assertEquals($before, $this->groupLevels($this->aclIdOf($this->root->id)));
	}

	public function testNotTogetherWithAcl(): void
	{
		$set = $this->update(self::$manager->id, $this->root->id, [
			'acl' => [self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ],
			'shareWith/' . self::$writer->id => self::rights(Acl::LEVEL_READ),
		]);
		$this->assertSame('invalidProperties', $set['notUpdated'][$this->root->id]['type'] ?? null, json_encode($set));
	}

	public function testNotOnAFileOrTheAclOfAnItem(): void
	{
		$file = $this->file('f.txt', $this->root->id);
		$set = $this->update(self::$manager->id, $file, ['shareWith' => [self::$stranger->id => self::rights(Acl::LEVEL_READ)]]);
		$this->assertSame('invalidProperties', $set['notUpdated'][$file]['type'] ?? null, json_encode($set));

		$bookAcl = (int) go()->getDbConnection()->selectSingleValue('aclId')->from('addressbook_addressbook')->single();
		$this->assertGreaterThan(0, $bookAcl);
		$bookLevels = $this->groupLevels($bookAcl);
		$a = $this->folder('a');
		go()->getDbConnection()->update('files_node', ['aclId' => $bookAcl, 'hasOwnAcl' => 1], ['id' => $a])->execute();
		try {
			foreach ([['shareWith' => [self::$stranger->id => self::rights(Acl::LEVEL_READ)]], ['acl' => [self::$stranger->getPersonalGroup()->id => Acl::LEVEL_READ]]] as $patch) {
				$set = $this->update(User::ID_SUPER_ADMIN, $a, $patch);
				$this->assertSame('invalidProperties', $set['notUpdated'][$a]['type'] ?? null, json_encode($set));
			}
			$this->assertEquals($bookLevels, $this->groupLevels($bookAcl), "The address book's ACL doesn't change");
			$node = $this->call(User::ID_SUPER_ADMIN, 'FileNode/get', ['ids' => [$a]])['list'][0];
			$this->assertFalse($node['myRights']['mayShare'], 'The client knows that it would be refused');
		} finally {
			go()->getDbConnection()->update('files_node', ['aclId' => $this->aclIdOf($this->root->id), 'hasOwnAcl' => 0], ['id' => $a])->execute();
		}
	}

	/**
	 * What the share dialog sends: the levels of all groups, or that the folder inherits again
	 */
	public function testAFolderGetsItsOwnPermissionsAndInheritsAgain(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$group = self::$stranger->getPersonalGroup()->id;
		$get = fn(int $userId, string $id) => $this->call($userId, 'FileNode/get', ['ids' => [$id]])['list'][0] ?? null;
		$inherited = $get(self::$manager->id, $a);
		$this->assertFalse($inherited['hasOwnAcl']);
		$this->assertNull($get(self::$stranger->id, $b));

		$acl = [$group => Acl::LEVEL_READ, self::$reader->getPersonalGroup()->id => null] + (array) json_decode(json_encode($inherited['acl']), true);
		$this->assertSame('forbidden', $this->update(self::$writer->id, $a, ['acl' => $acl])['notUpdated'][$a]['type'] ?? null);
		$set = $this->update(self::$manager->id, $a, ['acl' => $acl]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertTrue($get(self::$manager->id, $a)['hasOwnAcl']);
		$this->assertNotNull($get(self::$stranger->id, $b), "Also what's in it");
		$this->assertNull($get(self::$reader->id, $b));
		$this->assertNull($get(self::$stranger->id, $this->root->id));

		$this->assertSame('forbidden', $this->update(self::$writer->id, $a, ['hasOwnAcl' => false])['notUpdated'][$a]['type'] ?? null);
		$set = $this->update(self::$manager->id, $a, ['hasOwnAcl' => false]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertNull($get(self::$stranger->id, $b));
		$this->assertNotNull($get(self::$reader->id, $b));
	}

	public function testAFolderIsSharedWhenOthersThanTheOwnerHaveAccess(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$isShared = fn(string $id) => $this->call(User::ID_SUPER_ADMIN, 'FileNode/get', ['ids' => [$id]])['list'][0]['isShared'];
		$this->assertTrue($isShared($this->root->id));
		$this->assertFalse($isShared($a), 'It inherits');

		$groups = array_fill_keys(array_keys($this->groupLevels($this->aclIdOf($a))), null);
		$owner = User::findById(FileNode::findById($a)->createdBy)->getPersonalGroup()->id;
		$set = $this->update(User::ID_SUPER_ADMIN, $a, ['acl' => [$owner => Acl::LEVEL_MANAGE, \go\core\model\Group::ID_ADMINS => Acl::LEVEL_MANAGE] + $groups]);
		$this->assertArrayHasKey($a, $set['updated'] ?? [], json_encode($set));
		$this->assertFalse($isShared($a), 'Only for the owner and administrators');

		$set = $this->update(User::ID_SUPER_ADMIN, $a, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$this->assertTrue($set['updated'][$a]['isShared'] ?? null, 'The client gets the change: ' . json_encode($set));
		$this->assertTrue($isShared($a));
		$this->assertFalse($isShared($b));
	}
}
