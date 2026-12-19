<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\db\Query;
use go\core\fs\Blob;
use go\core\model\User;
use GO\Files\Fs\Prehasher;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * Pre-hashing puts the files in the blob store before the new files module replaces this one. A blob must keep the
 * content of its hash, also when the file it's linked to changes.
 */
class PrehasherTest extends TestCase
{
	private $authState;
	private bool $ignoreAcl;
	private Folder $folder;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		$this->ignoreAcl = \GO::$ignoreAclPermissions;
		\GO::$ignoreAclPermissions = true;

		// Not in the root of the file storage, which the test storage refuses to delete from
		$home = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN));
		$this->folder = $home->addFolder('prehashtest' . uniqid());
	}

	protected function tearDown(): void
	{
		$this->folder->delete(true);
		\GO::$ignoreAclPermissions = $this->ignoreAcl;
		go()->setAuthState($this->authState);
	}

	private function addFile(string $name, string $content): File
	{
		file_put_contents($this->folder->fsFolder->path() . '/' . $name, $content);
		return $this->folder->addFile($name);
	}

	private function row(File $file): ?array
	{
		return (new Query())
			->select('*')
			->from('fs_file_blob')
			->where('fileId', '=', $file->id)
			->fetchMode(\PDO::FETCH_ASSOC)
			->single() ?: null;
	}

	public function testFileIsHashedIntoTheBlobStore(): void
	{
		$content = uniqid('prehash ', true);
		$file = $this->addFile('file.txt', $content);

		$prehasher = new Prehasher();
		$this->assertTrue($prehasher->run());

		$row = $this->row($file);
		$this->assertNotNull($row);
		$this->assertSame(sha1($content), $row['blobId']);
		$this->assertSame($content, file_get_contents(Blob::buildPath($row['blobId'])));
		$this->assertSame(fileinode($file->fsFile->path()), (int) $row['inode']);

		if ($prehasher->isBlobStoreOnSameFileSystem()) {
			$this->assertSame(1, (int) $row['linked']);
			$this->assertSame(fileinode($file->fsFile->path()), fileinode(Blob::buildPath($row['blobId'])));
		}

		// A file that didn't change isn't hashed again
		$this->assertTrue($prehasher->run());
		$this->assertSame($row['hashedAt'], $this->row($file)['hashedAt']);
	}

	/**
	 * WebDAV saves with putContents(), which writes into the existing file
	 */
	public function testWriteIntoFileKeepsTheBlobContent(): void
	{
		$content = uniqid('before ', true);
		$file = $this->addFile('changed.txt', $content);
		(new Prehasher())->run();
		$oldBlobId = $this->row($file)['blobId'];

		$file = File::model()->findByPk($file->id);
		$file->putContents('after ' . uniqid('', true));

		$this->assertSame($oldBlobId, sha1_file(Blob::buildPath($oldBlobId)), "The blob's content no longer matches its hash");

		// The next run finds the change and hashes the new content
		$file->mtime = $file->mtime - 10; // a write in the same second keeps the mtime
		$file->save(true);
		(new Prehasher())->run();
		$row = $this->row($file);
		$this->assertSame(sha1_file($file->fsFile->path()), $row['blobId']);
		$this->assertNotSame($oldBlobId, $row['blobId']);
	}

	public function testGarbageCollectionKeepsPrehashedBlobs(): void
	{
		$file = $this->addFile('kept.txt', uniqid('kept ', true));
		(new Prehasher())->run();
		$blobId = $this->row($file)['blobId'];

		// As if the hour of a new blob has passed
		go()->getDbConnection()->update('core_blob', ['staleAt' => new \go\core\util\DateTime('-1 day')], ['id' => $blobId])->execute();

		$stale = Blob::findStale()->selectSingleValue('b.id')->where('b.id', '=', $blobId)->all();
		$this->assertEmpty($stale, 'Garbage collection would delete a pre-hashed blob');
	}

	public function testMissingFileIsRecordedOnce(): void
	{
		$file = $this->addFile('missing.txt', 'missing');
		unlink($file->fsFile->path());

		$prehasher = new Prehasher();
		$prehasher->run();
		$row = $this->row($file);
		$this->assertNotNull($row);
		$this->assertNull($row['blobId']);
		$this->assertGreaterThanOrEqual(1, $prehasher->missing);

		$again = new Prehasher();
		$again->run();
		$this->assertSame($row['hashedAt'], $this->row($file)['hashedAt'], 'A missing file is tried again on every run');
	}

	public function testVersionIsHashed(): void
	{
		if (\GO::config()->max_file_versions < 0) {
			$this->markTestSkipped('Versions are switched off');
		}

		$first = uniqid('first ', true);
		$file = $this->addFile('versioned.txt', $first);
		$new = \GO\Base\Fs\File::tempFile();
		$new->putContents(uniqid('second ', true));
		$this->assertTrue($file->replace($new));

		(new Prehasher())->run();

		$blobId = (new Query())
			->selectSingleValue('vb.blobId')
			->from('fs_version_blob', 'vb')
			->join('fs_versions', 'v', 'v.id = vb.versionId')
			->where('v.file_id', '=', $file->id)
			->single();
		$this->assertSame(sha1($first), $blobId);
	}

	public function testDeletedFileReleasesItsRow(): void
	{
		$file = $this->addFile('deleted.txt', uniqid('deleted ', true));
		(new Prehasher())->run();
		$this->assertNotNull($this->row($file));

		$id = $file->id;
		$file->delete(true);

		$this->assertEmpty((new Query())->selectSingleValue('fileId')->from('fs_file_blob')->where('fileId', '=', $id)->single());
	}

	public function testRunStopsWhenTheTimeIsUp(): void
	{
		$file = $this->addFile('later.txt', uniqid('later ', true));

		$this->assertFalse((new Prehasher())->run(0));
		$this->assertNull($this->row($file));
	}

	public function testVerifyForgetsAFileThatWasWrittenOutsideGroupOffice(): void
	{
		$content = uniqid('verify ', true);
		$file = $this->addFile('verify.txt', $content);
		$prehasher = new Prehasher();
		$prehasher->run();
		$this->assertSame(sha1($content), $this->row($file)['blobId']);

		$this->assertTrue($prehasher->verify());
		$this->assertSame(0, $prehasher->changed, 'a file that didn\'t change keeps its blob');
		$this->assertNotNull($this->row($file));

		// written in place, as rsync --inplace does: the size and the modification time stay the same
		$path = $file->fsFile->path();
		$mtime = filemtime($path);
		$changed = strrev($content);
		$handle = fopen($path, 'r+');
		fwrite($handle, $changed);
		fclose($handle);
		touch($path, $mtime);
		if ($prehasher->isBlobStoreOnSameFileSystem()) {
			// the blob is the same file on disk: this is the risk that verify() can't undo, only detect
			$this->assertSame($changed, file_get_contents(Blob::buildPath(sha1($content))));
		}
		// the ctime of the file changed with the write; wait for a new second, so the check can see it
		sleep(1);
		touch($path, $mtime);

		$this->assertTrue($prehasher->verify());
		$this->assertSame(1, $prehasher->changed);
		$this->assertNull($this->row($file), 'the file is hashed again');

		$prehasher->run();
		$this->assertSame(sha1($changed), $this->row($file)['blobId']);
	}
}
