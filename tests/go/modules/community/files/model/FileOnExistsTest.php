<?php

namespace go\modules\community\files\model;

use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\model\Acl;
use go\core\model\User;

/**
 * A name that a sibling has already: the onExists argument of FileNode/set, and what it reveals of the sibling
 */
class FileOnExistsTest extends FileNodeTestCase
{
	protected function tearDown(): void
	{
		$this->setDiskQuota(null);
		parent::tearDown();
	}

	private function setDiskQuota(?int $megaBytes): void
	{
		go()->getDbConnection()->update('core_user', ['disk_quota' => $megaBytes], ['id' => self::$writer->id])->execute();
	}

	private function createFile(int $userId, string $name, ?string $parentId = null, array $args = [], string $content = 'new'): array
	{
		return $this->call($userId, 'FileNode/set', ['create' => ['f' => [
				'@type' => 'File', 'name' => $name, 'parentId' => $parentId ?? $this->root->id,
				'blobId' => $this->blobId($content, $userId),
			]]] + $args);
	}

	/**
	 * The method name and arguments of the response, also of an error
	 */
	private function rawCall(int $userId, string $method, array $params): array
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
		return json_decode(json_encode(end($responses)), true);
	}

	public function testTheNameOfASiblingFailsWithItsId(): void
	{
		$existing = $this->file('a.txt', $this->root->id);
		$set = $this->createFile(self::$writer->id, 'a.txt');
		$this->assertSame('alreadyExists', $set['notCreated']['f']['type'] ?? null, json_encode($set));
		$this->assertSame($existing, $set['notCreated']['f']['existingId']);

		$other = $this->file('b.txt', $this->root->id);
		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$other => ['name' => 'a.txt']]]);
		$this->assertSame('alreadyExists', $set['notUpdated'][$other]['type'] ?? null, json_encode($set));
		$this->assertSame($existing, $set['notUpdated'][$other]['existingId']);
	}

	public function testASiblingTheUserMayNotSeeIsNotRevealed(): void
	{
		$hidden = $this->folder('hidden', null, ['acl' => [self::$writer->getPersonalGroup()->id => null]]);
		foreach ([null, FileNode::ON_EXISTS_REPLACE] as $onExists) {
			$set = $this->call(self::$writer->id, 'FileNode/set', ['create' => ['f' => ['@type' => 'Directory', 'name' => 'hidden',
				'parentId' => $this->root->id]], 'onExists' => $onExists]);
			$error = $set['notCreated']['f'] ?? [];
			$this->assertSame('forbidden', $error['type'] ?? null, json_encode($set));
			$this->assertArrayNotHasKey('existingId', $error);
			$this->assertStringNotContainsString('exists', json_encode($error));
		}
		$this->assertNotNull(FileNode::findById($hidden));

		$set = $this->call(self::$writer->id, 'FileNode/set', ['create' => ['f' => ['@type' => 'Directory', 'name' => 'hidden',
			'parentId' => $this->root->id]], 'onExists' => 'rename']);
		$this->assertSame('hidden (1)', $set['created']['f']['name'] ?? null, 'A rename works anyway: ' . json_encode($set));
	}

	public function testOtherArgumentsAreRefused(): void
	{
		foreach (['onExists' => 'newest', 'compareCaseInsensitively' => true] as $arg => $value) {
			$response = $this->rawCall(self::$writer->id, 'FileNode/set', ['create' => ['f' => ['@type' => 'Directory',
				'name' => 'x', 'parentId' => $this->root->id]], $arg => $value]);
			$this->assertSame('error', $response[0], json_encode($response));
			$this->assertSame('invalidArguments', $response[1]['type']);
		}
		$this->assertSame([], $this->call(self::$writer->id, 'FileNode/query', ['filter' => ['parentId' => $this->root->id]])['ids']);
	}

	public function testRenameGivesANameWithANumber(): void
	{
		$this->file('a.txt', $this->root->id);
		$this->folder('a.b');
		$set = $this->call(self::$writer->id, 'FileNode/set', ['create' => [
			'1' => ['@type' => 'File', 'name' => 'a.txt', 'parentId' => $this->root->id, 'blobId' => $this->blobId('1', self::$writer->id)],
			'2' => ['@type' => 'File', 'name' => 'a.txt', 'parentId' => $this->root->id, 'blobId' => $this->blobId('2', self::$writer->id)],
			'3' => ['@type' => 'Directory', 'name' => 'a.b', 'parentId' => $this->root->id],
		], 'onExists' => 'rename']);
		$this->assertSame('a (1).txt', $set['created']['1']['name'] ?? null, json_encode($set));
		$this->assertSame('a (2).txt', $set['created']['2']['name'] ?? null);
		$this->assertSame('a.b (1)', $set['created']['3']['name'] ?? null, 'A folder has no extension');

		$long = str_repeat('é', 125) . '.txt';
		$this->file($long, $this->root->id);
		$set = $this->createFile(self::$writer->id, $long, null, ['onExists' => 'rename']);
		$name = $set['created']['f']['name'] ?? '';
		$this->assertStringEndsWith(' (1).txt', $name, json_encode($set));
		$this->assertLessThanOrEqual(FileNode::MAX_NAME_BYTES, strlen($name));
		$this->assertTrue(mb_check_encoding($name, 'UTF-8'));
	}

	public function testReplaceDestroysTheSibling(): void
	{
		$existing = $this->file('a.txt', $this->root->id);
		$set = $this->createFile(self::$manager->id, 'a.txt', null, ['onExists' => 'replace']);
		$this->assertArrayHasKey('f', $set['created'] ?? [], json_encode($set));
		$this->assertSame([$existing], $set['destroyed']);
		$this->assertNull(FileNode::findById($existing));
		$this->assertNotSame($existing, $set['created']['f']['id']);

		// a folder with what's in it, by a file
		$folder = $this->folder('b');
		$sub = $this->folder('sub', $folder);
		$file = $this->file('x.txt', $sub);
		$set = $this->createFile(self::$manager->id, 'b', null, ['onExists' => 'replace']);
		$this->assertSame('nodeHasChildren', $set['notCreated']['f']['type'] ?? null, json_encode($set));
		$this->assertNotNull(FileNode::findById($folder));

		$state = $this->call(self::$manager->id, 'FileNode/get', ['ids' => []])['state'];
		$set = $this->createFile(self::$manager->id, 'b', null, ['onExists' => 'replace', 'onDestroyRemoveChildren' => true]);
		$this->assertArrayHasKey('f', $set['created'] ?? [], json_encode($set));
		$this->assertEqualsCanonicalizing([$folder, $sub, $file], $set['destroyed']);

		$changes = $this->call(self::$manager->id, 'FileNode/changes', ['sinceState' => $state]);
		$this->assertEqualsCanonicalizing([$folder, $sub, $file], $changes['destroyed'], 'Clients that sync hear of them too');
	}

	public function testReplaceNeedsDeletePermission(): void
	{
		$existing = $this->file('a.txt', $this->root->id);
		$set = $this->createFile(self::$writer->id, 'a.txt', null, ['onExists' => 'replace']);
		$this->assertSame('forbidden', $set['notCreated']['f']['type'] ?? null, json_encode($set));
		$this->assertNotNull(FileNode::findById($existing));
	}

	public function testNotWhatAnotherUpdateRenamesOrMoves(): void
	{
		$existing = $this->file('a.txt', $this->root->id);
		$other = $this->folder('other');
		$set = $this->call(self::$manager->id, 'FileNode/set', [
			'create' => ['f' => ['@type' => 'File', 'name' => 'a.txt', 'parentId' => $this->root->id, 'blobId' => $this->blobId('x', self::$manager->id)]],
			'update' => [$existing => ['parentId' => $other]],
			'onExists' => 'replace',
		]);
		$this->assertSame('alreadyExists', $set['notCreated']['f']['type'] ?? null, json_encode($set));
		$this->assertSame($existing, $set['notCreated']['f']['existingId']);
	}

	public function testNotAFolderTheNodeIsIn(): void
	{
		$a = $this->folder('a');
		$b = $this->folder('b', $a);
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$b => ['parentId' => $this->root->id, 'name' => 'a']],
			'onExists' => 'replace', 'onDestroyRemoveChildren' => true]);
		$this->assertSame('invalidProperties', $set['notUpdated'][$b]['type'] ?? null, json_encode($set));
		$this->assertNotNull(FileNode::findById($a));
	}

	public function testNotAProtectedOrLockedNode(): void
	{
		$entityFolder = new FileNode();
		$entityFolder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => 'entity', 'parentId' => $this->root->id]);
		$entityFolder->setEntityInternal(User::entityType()->getId(), self::$reader->id);
		$this->assertTrue($entityFolder->save(), $entityFolder->getValidationErrorsAsString());
		$set = $this->call(self::$manager->id, 'FileNode/set', ['create' => ['f' => ['@type' => 'Directory', 'name' => 'entity',
			'parentId' => $this->root->id]], 'onExists' => 'replace']);
		$this->assertSame('forbidden', $set['notCreated']['f']['type'] ?? null, json_encode($set));

		$locked = $this->file('locked.txt', $this->root->id);
		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$locked => ['lockedBy' => (string) self::$writer->id]]]);
		$this->assertArrayHasKey($locked, $set['updated'] ?? [], json_encode($set));
		$set = $this->createFile(self::$manager->id, 'locked.txt', null, ['onExists' => 'replace']);
		$this->assertSame('forbidden', $set['notCreated']['f']['type'] ?? null, json_encode($set));
		$this->assertNotNull(FileNode::findById($locked));
	}

	public function testAFailedSaveKeepsTheSibling(): void
	{
		$this->root->setQuotaUserIdInternal((int) self::$writer->id);
		$this->assertTrue($this->root->save(), $this->root->getValidationErrorsAsString());
		$this->setDiskQuota(1);
		$existing = $this->file('a.txt', $this->root->id);
		$this->file('b.txt', $this->root->id);
		$big = str_pad('', 500 * 1024, '.');
		go()->getDbConnection()->update('files_node', ['size' => 450 * 1024], ['id' => $existing])->execute();
		$this->createFile(self::$manager->id, 'c.txt', null, [], $big . 'c');

		// 500 KB in use without it, of 1 MB
		$set = $this->createFile(self::$manager->id, 'a.txt', null, ['onExists' => 'replace'], str_pad('', 600 * 1024, '.'));
		$this->assertSame('overQuota', $set['notCreated']['f']['type'] ?? null, json_encode($set));
		$this->assertNotNull(FileNode::findById($existing), 'The destroy is rolled back');
		$this->assertEmpty($set['destroyed'] ?? null);

		$set = $this->createFile(self::$manager->id, 'a.txt', null, ['onExists' => 'replace'], $big . 'a');
		$this->assertArrayHasKey('f', $set['created'] ?? [], 'The space of what it replaces counts: ' . json_encode($set));
		$this->assertSame([$existing], $set['destroyed']);
	}

	public function testRestoreOnlyRevealsASiblingTheUserMaySee(): void
	{
		$file = $this->file('a.txt', $this->root->id);
		FileNode::findById($file)->moveToTrash();
		$hidden = $this->folder('a.txt', null, ['acl' => [self::$writer->getPersonalGroup()->id => null]]);
		go()->getDbConnection()->update('files_trash', ['deletedBy' => self::$writer->id], ['nodeId' => $file])->execute();

		$result = $this->call(self::$writer->id, 'FileNode/restore', ['ids' => [$file]]);
		$error = $result['notRestored'][$file] ?? [];
		$this->assertSame('forbidden', $error['type'] ?? null, json_encode($result));
		$this->assertArrayNotHasKey('existingId', $error);

		$result = $this->call(self::$manager->id, 'FileNode/restore', ['ids' => [$file]]);
		$this->assertSame($hidden, $result['notRestored'][$file]['existingId'] ?? null, json_encode($result));
	}
}
