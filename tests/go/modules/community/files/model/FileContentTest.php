<?php

namespace go\modules\community\files\model;

use go\core\fs\Blob;
use go\core\fs\File;

/**
 * The content of files: size and media type, versions, reading the blobs, and reading and writing through HTTP
 */
class FileContentTest extends FileNodeTestCase
{
	/**
	 * Create a file as the manager through JMAP and return its ID
	 */
	private function createFile(string $name, string $content, array $props = []): string
	{
		$set = $this->create(self::$manager->id, ['f' => [
				'@type' => 'File', 'name' => $name, 'parentId' => $this->root->id,
				'blobId' => $this->blobId($content, self::$manager->id)
			] + $props]);
		$id = $set['created']['f']['id'] ?? null;
		$this->assertNotNull($id, json_encode($set));
		return $id;
	}

	private function replace(string $id, string $content): void
	{
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId($content, self::$manager->id)]]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
	}

	private function versionsOf(string $id): array
	{
		return go()->getDbConnection()->select('version, blobId')->from('files_version')
			->where('nodeId', '=', $id)->orderBy(['version' => 'ASC'])->all();
	}

	private function node(string $id): FileNode
	{
		return FileNode::findById($id);
	}

	public function testAFileTakesItsSizeAndMediaTypeFromItsBlob(): void
	{
		$id = $this->createFile('a.txt', 'hello');
		$node = $this->node($id);
		$this->assertSame(5, $node->getSize());
		$this->assertSame('text/plain', $node->mediaType);

		$id = $this->createFile('b.txt', 'hi', ['mediaType' => 'Text/Markdown; charset=utf-8']);
		$this->assertSame('text/markdown', $this->node($id)->mediaType);

		$set = $this->create(self::$manager->id, ['bad' => [
			'@type' => 'File', 'name' => 'c.txt', 'parentId' => $this->root->id,
			'blobId' => $this->blobId('x', self::$manager->id), 'mediaType' => 'not a type'
		]]);
		$this->assertSame('invalidProperties', $set['notCreated']['bad']['type'] ?? null, json_encode($set));
	}

	public function testReplacingTheContentKeepsTheOldContentAsAVersion(): void
	{
		$id = $this->createFile('a.txt', 'one');
		$first = $this->node($id)->blobId;

		$this->replace($id, 'three!');

		$node = $this->node($id);
		$this->assertSame(6, $node->getSize());
		$this->assertSame([['version' => 1, 'blobId' => $first]], $this->versionsOf($id));
	}

	public function testOnlyTheNewestVersionsAreKept(): void
	{
		$id = $this->createFile('a.txt', 'v0');
		for ($i = 1; $i <= FileNode::maxVersions() + 2; $i++) {
			$this->replace($id, 'v' . $i);
		}
		$versions = array_column($this->versionsOf($id), 'version');
		$this->assertSame(FileNode::maxVersions(), count($versions));
		$this->assertSame(FileNode::maxVersions() + 2, max($versions));
	}

	/**
	 * The number of the content goes up also when no versions are kept, so an editor doesn't serve the old content
	 */
	public function testTheContentVersionGoesUpWithoutKeptVersions(): void
	{
		$id = $this->createFile('a.txt', 'v1');
		$this->assertSame(1, $this->node($id)->contentVersion());

		$config = go()->getConfig();
		go()->setConfig(array_merge($config, ['max_file_versions' => 0]));
		try {
			$this->replace($id, 'v2');
		} finally {
			go()->setConfig($config);
		}
		$this->assertSame(2, $this->node($id)->contentVersion());
		$this->assertSame([], $this->versionsOf($id));

		$this->replace($id, 'v3');
		$this->assertSame(3, $this->node($id)->contentVersion());
		$this->assertSame([2], array_column($this->versionsOf($id), 'version'), 'a kept version has the number of the content it was');

		$this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['comment' => 'not the content']]]);
		$this->assertSame(3, $this->node($id)->contentVersion());
	}

	public function testReadersMayReadTheContentAndVersions(): void
	{
		$id = $this->createFile('a.txt', 'old content');
		$old = $this->node($id)->blobId;
		$this->replace($id, 'new content');
		$new = $this->node($id)->blobId;

		self::actAs(self::$reader->id);
		$this->assertNotNull(Blob::findReadable($new), 'The content');
		$this->assertNotNull(Blob::findReadable($old), 'A version');
		self::actAs(self::$stranger->id);
		$this->assertNull(Blob::findReadable($new));
		$this->assertNull(Blob::findReadable($old));
		self::actAs(\go\core\model\User::ID_SUPER_ADMIN);

		$versions = $this->call(self::$reader->id, 'FileVersion/query', ['filter' => ['nodeId' => $id]]);
		$this->assertCount(1, $versions['ids']);
		$versions = $this->call(self::$stranger->id, 'FileVersion/query', ['filter' => ['nodeId' => $id]]);
		$this->assertEmpty($versions['ids']);
	}

	public function testAWriteReplacesTheContentWhenItStillMatches(): void
	{
		$id = $this->createFile('a.txt', 'one');
		$old = $this->node($id)->blobId;

		[$status, $body] = $this->request(self::$writer->id, $id, 'PUT', [
			'Content-Type' => 'text/markdown; charset=utf-8',
			'If-Match' => '"' . $old . '"',
		], '# two');
		$this->assertSame(200, $status, $body);

		$node = $this->node($id);
		$this->assertSame(sha1('# two'), $node->blobId);
		$this->assertSame('text/markdown', $node->mediaType);
		$this->assertSame(['blobId' => $node->blobId, 'size' => 5, 'mediaType' => 'text/markdown'], json_decode($body, true));
		$this->assertSame([['version' => 1, 'blobId' => $old]], $this->versionsOf($id));

		// the client still has the first content
		[$status] = $this->request(self::$writer->id, $id, 'PUT', ['If-Match' => '"' . $old . '"'], 'three');
		$this->assertSame(412, $status);
		$this->assertSame(sha1('# two'), $this->node($id)->blobId);

		// a weak tag never matches
		[$status] = $this->request(self::$writer->id, $id, 'PUT', ['If-Match' => 'W/"' . $node->blobId . '"'], 'three');
		$this->assertSame(412, $status);

		[$status] = $this->request(self::$writer->id, $id, 'PUT', [], 'three');
		$this->assertSame(200, $status);
		$this->assertSame('application/octet-stream', $this->node($id)->mediaType);
	}

	/**
	 * Two writers that both expect the same content: the second one doesn't overwrite the first
	 */
	public function testReplacingChecksTheExpectedContentInTheSameTransaction(): void
	{
		$id = $this->createFile('a.txt', 'one');
		$first = $this->node($id);
		$second = $this->node($id);
		$expected = $first->blobId;

		$this->assertTrue($first->replaceContent($this->blobId('two'), null, $expected));
		$this->assertFalse($second->replaceContent($this->blobId('three'), null, $expected));
		$this->assertSame(sha1('two'), $this->node($id)->blobId);
	}

	public function testWritingNeedsPermissionToModifyTheContent(): void
	{
		$id = $this->createFile('a.txt', 'one');

		[$status] = $this->request(self::$reader->id, $id, 'PUT', [], 'two');
		$this->assertSame(403, $status);

		[$status] = $this->request(self::$stranger->id, $id, 'PUT', [], 'two');
		$this->assertSame(404, $status, "Not found, so the response doesn't tell that it exists");

		[$status] = $this->request(self::$stranger->id, $id, 'GET');
		$this->assertSame(404, $status);

		[$status] = $this->request(self::$manager->id, $this->root->id, 'PUT', [], 'two');
		$this->assertSame(404, $status, 'A folder has no content');

		$this->assertSame(sha1('one'), $this->node($id)->blobId);
	}

	public function testAWriteChecksItsDigest(): void
	{
		$id = $this->createFile('a.txt', 'one');
		$digest = fn(string $content) => 'sha-256=:' . base64_encode(hash('sha256', $content, true)) . ':';

		[$status] = $this->request(self::$writer->id, $id, 'PUT', ['Repr-Digest' => $digest('other')], 'two');
		$this->assertSame(400, $status);

		[$status] = $this->request(self::$writer->id, $id, 'PUT', ['Content-Digest' => 'md5=:abcd:'], 'two');
		$this->assertSame(400, $status, 'Only digests with an unsupported algorithm');

		$this->assertSame(sha1('one'), $this->node($id)->blobId);

		[$status] = $this->request(self::$writer->id, $id, 'PUT', ['Repr-Digest' => $digest('two')], 'two');
		$this->assertSame(200, $status);
	}

	public function testOtherRequestsAreRefused(): void
	{
		$id = $this->createFile('a.txt', 'one');

		[$status] = $this->request(self::$writer->id, $id, 'PATCH', ['Content-Type' => 'text/x-diff'], '');
		$this->assertSame(415, $status);

		[$status] = $this->request(self::$writer->id, $id, 'DELETE');
		$this->assertSame(405, $status);

		[$status] = $this->request(self::$writer->id, $id, 'PUT', ['Content-Type' => 'nonsense'], 'two');
		$this->assertSame(400, $status);

		[$status] = $this->request(self::$writer->id, 'abc', 'GET');
		$this->assertSame(404, $status);
	}

	public function testTheModifiedDateIsThatOfTheContent(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$past = '2020-01-02 03:04:05';
		go()->getDbConnection()->update('files_node', ['modified' => $past], ['id' => $id])->execute();
		$modified = fn() => substr(str_replace('T', ' ', $this->call(self::$reader->id, 'FileNode/get', ['ids' => [$id]])['list'][0]['modified'] ?? ''), 0, 19);
		$this->assertSame($past, $modified(), 'The client gets it');

		$folder = $this->folder('to');
		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['name' => 'b.txt', 'parentId' => $folder]]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertSame($past, $modified(), "A new name or folder doesn't change it");

		$set = $this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId('new', self::$manager->id)]]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertGreaterThan($past, $modified(), 'New content does');
	}

	public function testTheOldestVersionCanBeRestored(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$first = FileNode::findById($id)->blobId;
		// the limit is reached, so keeping the current content drops the version that is restored
		for ($i = 0; $i < 3; $i++) {
			$this->call(self::$manager->id, 'FileNode/set', ['update' => [$id => ['blobId' => $this->blobId(uniqid('v'), self::$manager->id)]]]);
		}
		$this->assertContains($first, array_column($this->versionsOf($id), 'blobId'));
		go()->getDbConnection()->delete('core_blob_grant', ['blobId' => $first])->execute();

		$set = $this->call(self::$writer->id, 'FileNode/set', ['update' => [$id => ['blobId' => $first, 'mediaType' => 'text/plain']]]);
		$this->assertArrayHasKey($id, $set['updated'] ?? [], json_encode($set));
		$this->assertSame($first, FileNode::findById($id)->blobId);
		$this->assertCount(3, $this->versionsOf($id));
	}

	public function testOnlyVersionsOfTheFileAreDownloaded(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$other = $this->file('b.txt', $this->root->id);
		$this->call(self::$manager->id, 'FileNode/set', ['update' => [$other => ['blobId' => $this->blobId('new', self::$manager->id)]]]);
		try {
			$_GET['version'] = '1';
			$this->assertSame(404, $this->request(self::$reader->id, $id, 'GET')[0], 'The file has no versions');
			$this->assertSame(404, $this->request(self::$stranger->id, $other, 'GET')[0]);
			$_GET['version'] = '99';
			$this->assertSame(404, $this->request(self::$reader->id, $other, 'GET')[0]);
		} finally {
			unset($_GET['version']);
		}
	}
}
