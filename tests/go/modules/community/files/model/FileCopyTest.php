<?php

namespace go\modules\community\files\model;

use go\core\model\Acl;

/**
 * FileNode/copy: files and folders with what's in them, for who may read them and may add to the folder they go to
 */
class FileCopyTest extends FileNodeTestCase
{
	private function copy(int $userId, array $create, ?string $onExists = null): array
	{
		return $this->call($userId, 'FileNode/copy', ['create' => $create, 'onExists' => $onExists]);
	}

	/**
	 * @return array<string, FileNode> By name
	 */
	private function childrenOf(string $id): array
	{
		$nodes = [];
		foreach (FileNode::find()->where('node.parentId', '=', $id)->all() as $node) {
			$nodes[$node->name] = $node;
		}
		ksort($nodes);
		return $nodes;
	}

	public function testAFileIsCopiedWithItsContent(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$to = $this->folder('to');

		$result = $this->copy(self::$writer->id, ['c' => ['id' => $id, 'parentId' => $to]]);
		$this->assertNull($result['notCreated'], json_encode($result));
		$this->assertSame('a.txt', $result['created']['c']['name']);
		$copy = FileNode::findById($result['created']['c']['id']);
		$original = FileNode::findById($id);
		$this->assertNotSame($id, $copy->id);
		$this->assertSame($to, $copy->parentId);
		$this->assertSame($original->blobId, $copy->blobId);
		$this->assertSame((string) self::$writer->id, $copy->createdBy);
		$this->assertEquals($original->modified->format('U'), $copy->modified->format('U'));
		$this->assertSame($this->root->id, $original->parentId, 'The original stays');
	}

	public function testReadOnTheNodeAndWriteOnTheFolderAreNeeded(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$to = $this->folder('to');
		$create = ['c' => ['id' => $id, 'parentId' => $to]];

		foreach ([[self::$reader->id, 'forbidden'], [self::$stranger->id, 'notFound']] as [$userId, $type]) {
			$result = $this->copy($userId, $create);
			$this->assertSame($type, $result['notCreated']['c']['type'] ?? null, json_encode($result));
			$this->assertNull($result['created']);
		}
		$result = $this->copy(self::$manager->id, ['c' => ['id' => $id, 'parentId' => null]]);
		$this->assertSame('forbidden', $result['notCreated']['c']['type'] ?? null, 'Only administrators add to the top level');
		$this->assertSame([], $this->childrenOf($to));
	}

	public function testAFolderIsCopiedWithWhatTheUserMayRead(): void
	{
		$from = $this->folder('from');
		$sub = $this->folder('sub', $from);
		$this->file('a.txt', $from);
		$this->file('b.txt', $sub);
		$secret = $this->folder('secret', $from);
		$this->file('secret.txt', $secret);
		$node = FileNode::findById($secret);
		$node->setAcl([
			self::$writer->getPersonalGroup()->id => null,
			self::$reader->getPersonalGroup()->id => null,
			self::$manager->getPersonalGroup()->id => Acl::LEVEL_MANAGE,
		]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		$to = $this->folder('to');

		$result = $this->copy(self::$writer->id, ['c' => ['id' => $from, 'parentId' => $to]]);
		$copy = $result['created']['c']['id'] ?? $this->fail(json_encode($result));
		$children = $this->childrenOf($copy);
		$this->assertSame(['a.txt', 'sub'], array_keys($children), 'Not the folder that the user may not read');
		$this->assertSame(['b.txt'], array_keys($this->childrenOf($children['sub']->id)));

		$result = $this->copy(self::$manager->id, ['c' => ['id' => $from, 'parentId' => $to, 'name' => 'all']]);
		$copy = $result['created']['c']['id'] ?? $this->fail(json_encode($result));
		$children = $this->childrenOf($copy);
		$this->assertSame(['a.txt', 'secret', 'sub'], array_keys($children));
		$this->assertSame($this->aclIdOf($to), $this->aclIdOf($children['secret']->id), 'A copy has the permissions of where it goes');
	}

	public function testACopyInTheSameFolderGetsANumber(): void
	{
		$folder = $this->folder('folder');
		$this->file('in.txt', $folder);
		$file = $this->file('a.txt', $this->root->id);
		$create = ['d' => ['id' => $folder, 'parentId' => $this->root->id], 'f' => ['id' => $file, 'parentId' => $this->root->id]];

		$result = $this->copy(self::$writer->id, $create);
		$this->assertNull($result['created']);
		$this->assertSame('alreadyExists', $result['notCreated']['f']['type'], json_encode($result));
		$this->assertSame($file, $result['notCreated']['f']['existingId']);

		$result = $this->copy(self::$writer->id, $create, 'rename');
		$this->assertNull($result['notCreated'], json_encode($result));
		$this->assertSame('a (1).txt', $result['created']['f']['name']);
		$this->assertSame('folder (1)', $result['created']['d']['name']);
		$this->assertSame(['in.txt'], array_keys($this->childrenOf($result['created']['d']['id'])));
	}

	public function testAFolderIsNotCopiedIntoItself(): void
	{
		$folder = $this->folder('folder');
		$sub = $this->folder('sub', $folder);
		foreach ([$folder, $sub] as $to) {
			$result = $this->copy(self::$manager->id, ['c' => ['id' => $folder, 'parentId' => $to]], 'rename');
			$this->assertSame('invalidProperties', $result['notCreated']['c']['type'] ?? null, json_encode($result));
		}
		$this->assertSame(['sub'], array_keys($this->childrenOf($folder)));
	}

	public function testNothingIsCopiedToTheTrashOrWithAnInvalidName(): void
	{
		$hadTrash = FileNode::findTrashId() !== null;
		$trashId = FileNode::trash()->id;
		try {
			$file = $this->file('a.txt', $this->root->id);
			$result = $this->copy(self::$manager->id, ['c' => ['id' => $file, 'parentId' => $trashId]]);
			$this->assertArrayHasKey('c', $result['notCreated'] ?? [], json_encode($result));
			$result = $this->copy(\go\core\model\User::ID_SUPER_ADMIN, [
				'file' => ['id' => $file, 'parentId' => $trashId],
				'trash' => ['id' => $trashId, 'parentId' => $this->root->id],
				'name' => ['id' => $file, 'parentId' => $this->root->id, 'name' => 'a/b'],
			]);
			$this->assertNull($result['created'], json_encode($result));
			$this->assertEqualsCanonicalizing(['file', 'trash', 'name'], array_keys($result['notCreated']));
		} finally {
			if (!$hadTrash) {
				go()->getDbConnection()->delete('files_node', ['id' => $trashId])->execute();
				(new \ReflectionProperty(FileNode::class, 'trashId'))->setValue(null, null);
			}
		}
	}

	public function testAFolderThatDoesntFitInTheQuotaIsNotCopiedAtAll(): void
	{
		$from = $this->folder('from');
		$this->file('a.txt', $from);
		$this->file('b.txt', $from);
		$to = $this->folder('to');
		$node = FileNode::findById($to);
		$node->setQuotaUserIdInternal((int) self::$reader->id);
		$this->assertTrue($node->save());
		$db = go()->getDbConnection();
		$fill = $this->folder('fill', $to);
		$full = $this->file('full.txt', $fill);
		try {
			// 5 bytes left of 1 MB: one file fits, both don't
			$db->update('core_user', ['disk_quota' => 1], ['id' => self::$reader->id])->execute();
			$db->update('files_node', ['size' => 1048576 - 5], ['id' => $full])->execute();

			$result = $this->copy(self::$manager->id, ['c' => ['id' => $from, 'parentId' => $to]]);
			$this->assertSame('overQuota', $result['notCreated']['c']['type'] ?? null, json_encode($result));
			$this->assertSame(['fill'], array_keys($this->childrenOf($to)));
		} finally {
			$db->update('core_user', ['disk_quota' => null], ['id' => self::$reader->id])->execute();
		}
	}
}
