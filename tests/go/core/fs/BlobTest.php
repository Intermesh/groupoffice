<?php
namespace go\core\fs;

use DateTimeZone;
use go\core\db\Query;
use go\core\model\User;
use go\core\util\DateTime;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BlobTest extends TestCase
{
	public function testGarbageCollection() {

		date_default_timezone_set("UTC");

		$blobsQuery = Blob::findStale();
		$blobsStmt = $blobsQuery->execute();

		//count may vary depending on fresh install or upgrade in bootstrap.php
		$staleCountAtStart = $blobsStmt->rowCount();

		//create unused blob

		$blob = Blob::fromString("test blob text " . uniqid());
		$blob->type = 'text/plain';
		$blob->name = 'test.txt';
		$blob->staleAt = new DateTime("-10 min", new DateTimeZone('UTC'));
//		go()->getDbConnection()->debug = true;
		$success = $blob->save();


//		echo $blob->staleAt->format('Y-m-d H:i:s')."\n\n";
//
//		echo go()->getDbConnection()->query("SELECT NOW()")->fetchColumn() . "\n\n";


		$this->assertEquals(true, $success);

		$this->assertEquals(true, $blob->getFile()->exists());

		$blobsStmt = $blobsQuery->execute();

//		echo $blobsQuery ."\n\n";
//		var_dump($blobsStmt->fetchAll());
		$this->assertEquals($staleCountAtStart + 1, $blobsStmt->rowCount());


		Blob::delete($blobsQuery);

		//expect file to be cleaned up
		$this->assertEquals(false, $blob->getFile()->exists());

		$this->assertEquals($staleCountAtStart + 1, Blob::$lastDeleteStmt->rowCount());

		$blobsStmt = $blobsQuery->execute();

		$this->assertEquals(0, $blobsStmt->rowCount());

		$blobCount = Blob::find()->selectSingleValue('count(*)')->single();


		$blackPixel = "R0lGODlhAQABAIAAAAUEBAAAACwAAAAAAQABAAACAkQBADs=";

		$blob = Blob::fromString(base64_decode($blackPixel));
		$blob->type = 'image/gif';
		$blob->name = 'black-pixel.gif';
		$blob->staleAt = new DateTime("-1 min", new DateTimeZone('UTC'));
		$success = $blob->save();
		$this->assertEquals(true, $success);


//		echo "\n\n\n" . $blobsQuery . "\n\n\n";

		$blobsStmt = $blobsQuery->execute();

		// an unused blob again
		$this->assertEquals(1, $blobsStmt->rowCount());


		$admin = User::findById(1);
		$admin->avatarId = $blob->id;
		$success = $admin->save();

		$this->assertEquals(true, $success);

		$blobsStmt = $blobsQuery->execute();

		// all blobs used?
		$this->assertEquals(0, $blobsStmt->rowCount());

		$contact= $admin->getProfile();

		//remove avatar again
		$admin->avatarId = $contact->photoBlobId  = null;

		$success = $admin->save() && $contact->save();
		$this->assertEquals(true, $success);

		Blob::delete($blobsQuery);
		$this->assertEquals(1, Blob::$lastDeleteStmt->rowCount());


		// count should be the same
		$this->assertEquals($blobCount, Blob::find()->selectSingleValue('count(*)')->single());


	}



	/**
	 * The logos of the system settings aren't referenced by a foreign key, so garbage collection must not see them as unused
	 */
	public function testLogosAreUsed()
	{
		$settings = go()->getSettings();
		$oldLogoId = $settings->logoId;
		$oldLogoIdDark = $settings->logoIdDark;

		$light = Blob::fromString("light logo " . uniqid());
		$light->type = 'text/plain';
		$light->name = 'logo.txt';
		$this->assertTrue($light->save());

		$dark = Blob::fromString("dark logo " . uniqid());
		$dark->type = 'text/plain';
		$dark->name = 'logo-dark.txt';
		$this->assertTrue($dark->save());

		try {
			$this->assertFalse($light->isUsed());
			$this->assertFalse($dark->isUsed());

			$settings->logoId = $light->id;
			$settings->logoIdDark = $dark->id;
			$this->assertTrue($settings->save());

			$this->assertTrue($light->isUsed());
			$this->assertTrue($dark->isUsed());

			// Saving the settings makes both logos permanent
			foreach([$light->id, $dark->id] as $id) {
				$staleAt = go()->getDbConnection()->selectSingleValue('staleAt')->from('core_blob')->where('id', '=', $id)->single();
				$this->assertNull($staleAt, "Logo blob $id is still stale");
			}
		} finally {
			$settings->logoId = $oldLogoId;
			$settings->logoIdDark = $oldLogoIdDark;
			$settings->save();
			Blob::delete(['id' => [$light->id, $dark->id]]);
		}
	}

	public function testParse() {
		$id1 = sha1("a");
		$id2 = sha1("b");
		$id3 = sha1("c");
		$id4 = sha1("d");

		$html = '<p><img src="https://example.com/api/download.php?blob=' . $id1 . '" alt="a"></p>' .
			'<img data-blob-id="' . $id2 . '" src="blob:https://example.com/123">' .
			'<a href="download.php?foo=bar&amp;blob=' . $id3 . '">c</a>' .
			'<img src="https://example.com/api/download.php?blob=' . $id1 . '">';

		$this->assertEquals([$id1, $id2, $id3], Blob::parse($html));

		$markdown = "![a.png](https://example.com/api/download.php?blob=$id1)\n" .
			"[d.pdf](../api/download.php?foo=bar&blob=$id4)\n" .
			"Again ![a](https://example.com/api/download.php?blob=$id1)\n" .
			"Not a blob: noblob=$id2 and blob=tooshort and blob={$id3}0";

		$this->assertEquals([$id1, $id4], Blob::parse($markdown));
		$this->assertEquals([], Blob::parse(null));
		$this->assertEquals([], Blob::parse("No images"));

		// deprecated alias
		$this->assertEquals([$id1, $id2, $id3], Blob::parseFromHtml($html));
	}

	public static function invalidIdProvider(): array
	{
		return [
			'path traversal' => ['../../../../../../etc/passwd'],
			'traversal with hash length' => ['../../../../../../../../../../etc/passwd'],
			'absolute path' => ['/etc/passwd'],
			'too short' => ['abc123'],
			'too long' => [str_repeat('a', 41)],
			'uppercase' => [strtoupper(sha1('blob'))],
			'not hex' => [str_repeat('g', 40)],
			'empty' => [''],
			'trailing newline' => [sha1('blob') . "\n"],
		];
	}

	/**
	 * Blob IDs may come from the client, so buildPath() must not return a path outside the blob folder
	 */
	#[DataProvider('invalidIdProvider')]
	public function testBuildPathRefusesInvalidId(string $id)
	{
		$this->assertFalse(Blob::isValidId($id));

		$this->expectException(InvalidArgumentException::class);
		Blob::buildPath($id);
	}

	public static function routes(): array
	{
		return [
			'stored blob' => [sha1('blob'), null],
			'slash form' => ['community/addressbook/vcard/1', ['community', 'addressbook', 'vcard', '1']],
			'slash form with a dash in an argument' => ['community/files/folder/a-b', ['community', 'files', 'folder', 'a-b']],
			'JMAP ID form' => ['community-email-part-8421-2_1', ['community', 'email', 'part', '8421', '2_1']],
			'module with underscore' => ['business-multi_instance-backup-3', ['business', 'multi_instance', 'backup', '3']],
			'no divider' => ['notablob', null],
			'other characters' => ['community-email-part-1-2.1', null],
			'path' => ['community-email-part-..%2F1', null],
		];
	}

	/**
	 * A blob ID is a stored blob, or a route to a download method of a module in one of two forms
	 */
	#[DataProvider('routes')]
	public function testRouteSegments(string $id, ?array $segments)
	{
		$this->assertSame($segments, Blob::routeSegments($id));
	}

	public function testBuildPathOfValidId()
	{
		$id = sha1('blob');
		$this->assertTrue(Blob::isValidId($id));

		$path = Blob::buildPath($id);
		$this->assertStringEndsWith(DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . substr($id, 0, 2) . DIRECTORY_SEPARATOR . substr($id, 2, 2) . DIRECTORY_SEPARATOR . $id, $path);
	}

	public function testSavedBlobHasValidId()
	{
		$blob = Blob::fromString("valid id test " . uniqid());
		$blob->type = 'text/plain';
		$blob->name = 'test.txt';
		$blob->staleAt = new DateTime("-10 min", new DateTimeZone('UTC'));
		$this->assertTrue($blob->save());

		$this->assertTrue(Blob::isValidId($blob->id));
		$this->assertFileExists($blob->path());

		Blob::delete(['id' => $blob->id]);
	}

	/**
	 * Uploading the same content as an existing blob, like someone else's attachment, must not rename that blob
	 */
	public function testUploadDoesNotRenameExistingBlob()
	{
		$content = "upload test " . uniqid();
		$existing = Blob::fromString($content);
		$existing->type = 'text/plain';
		$existing->name = 'original.txt';
		$this->assertTrue($existing->save());

		try {
			$tmpFile = File::tempFile('renamed.txt');
			$tmpFile->putContents($content);

			$blob = Blob::fromUpload($tmpFile, 'renamed.txt', new DateTime('2020-01-01'));
			$this->assertSame($existing->id, $blob->id);
			// The client gets the name it uploaded
			$this->assertSame('renamed.txt', $blob->name);
			$this->assertFalse($tmpFile->exists());

			$stored = go()->getDbConnection()->selectSingleValue('name')->from('core_blob')->where('id', '=', $existing->id)->single();
			$this->assertSame('original.txt', $stored);
		} finally {
			Blob::delete(['id' => $existing->id]);
		}
	}

	public function testUploadOfNewContentIsSaved()
	{
		$tmpFile = File::tempFile('new.txt');
		$tmpFile->putContents("new upload " . uniqid());

		$blob = Blob::fromUpload($tmpFile, 'new.txt', new DateTime());
		try {
			$this->assertFalse($blob->isNew());
			$this->assertFileExists($blob->path());
			$stored = go()->getDbConnection()->selectSingleValue('name')->from('core_blob')->where('id', '=', $blob->id)->single();
			$this->assertSame('new.txt', $stored);
		} finally {
			Blob::delete(['id' => $blob->id]);
		}
	}
	/**
	 * Like File::getBlob() for a file in an item's folder: the blob of the same content keeps its stored name
	 */
	public function testFromFileDoesNotRenameExistingBlob()
	{
		$content = "from file test " . uniqid();
		$existing = Blob::fromString($content);
		$existing->type = 'text/plain';
		$existing->name = 'original.txt';
		$this->assertTrue($existing->save());

		$file = File::tempFile('other.txt');
		try {
			$file->putContents($content);
			$blob = Blob::fromFile($file);
			$this->assertTrue($blob->save());
			// The caller still sees the name of its own file
			$this->assertSame($file->getName(), $blob->name);
			$this->assertSame('original.txt', $this->storedName($existing->id));

			$again = Blob::fromString($content);
			$again->name = 'renamed.txt';
			$this->assertTrue($again->save());
			$this->assertSame('original.txt', $this->storedName($existing->id));

			// Renaming a blob that was loaded on purpose still works
			$loaded = Blob::findById($existing->id);
			$loaded->name = 'renamed.txt';
			$this->assertTrue($loaded->save());
			$this->assertSame('renamed.txt', $this->storedName($existing->id));
		} finally {
			$file->delete();
			Blob::delete(['id' => $existing->id]);
		}
	}

	private function newBlob(string $content): Blob
	{
		$blob = Blob::fromString($content);
		$blob->type = 'text/plain';
		$blob->name = 'test.txt';
		return $blob;
	}

	private function hasRow(string $id): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('core_blob')->where('id', '=', $id)->single();
	}

	public function testRollbackRemovesCreatedFile()
	{
		$blob = $this->newBlob("rollback " . uniqid());
		go()->getDbConnection()->beginTransaction();
		try {
			$this->assertTrue($blob->save());
			$this->assertFileExists($blob->path());
		} finally {
			go()->getDbConnection()->rollBack();
		}

		$this->assertFalse($this->hasRow($blob->id));
		$this->assertFileDoesNotExist($blob->path());
	}

	/**
	 * There are no savepoints: after an inner rollback the outer commit still commits the row, so the file must stay
	 */
	public function testInnerRollbackThenCommitKeepsFile()
	{
		$blob = $this->newBlob("inner rollback " . uniqid());
		$conn = go()->getDbConnection();
		$conn->beginTransaction();
		$conn->beginTransaction();
		$this->assertTrue($blob->save());
		$conn->rollBack();
		$this->assertFileExists($blob->path());
		$conn->commit();

		try {
			$this->assertTrue($this->hasRow($blob->id));
			$this->assertFileExists($blob->path());
		} finally {
			Blob::delete(['id' => $blob->id]);
		}
	}

	public function testRollbackKeepsFileThatExistedBefore()
	{
		$content = "existing file " . uniqid();
		$path = Blob::buildPath(bin2hex(sha1($content, true)));
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0775, true);
		}
		file_put_contents($path, $content);

		try {
			go()->getDbConnection()->beginTransaction();
			try {
				$this->assertTrue($this->newBlob($content)->save());
			} finally {
				go()->getDbConnection()->rollBack();
			}
			$this->assertFileExists($path);
		} finally {
			unlink($path);
		}
	}

	public function testFailedValidationRemovesFileInCommittedTransaction()
	{
		$blob = $this->newBlob("invalid " . uniqid());
		$blob->type = str_repeat('a', 200);

		$conn = go()->getDbConnection();
		$conn->beginTransaction();
		try {
			$this->assertFalse($blob->save());
		} finally {
			$conn->commit();
		}

		$this->assertFalse($this->hasRow($blob->id));
		$this->assertFileDoesNotExist($blob->path());
	}

	public function testRollbackMovesTempFileBack()
	{
		$tmpFile = File::tempFile('txt');
		$tmpFile->putContents("from tmp " . uniqid());
		$blob = Blob::fromTmp($tmpFile);

		try {
			go()->getDbConnection()->beginTransaction();
			try {
				$this->assertTrue($blob->save());
				$this->assertFalse($tmpFile->exists());
			} finally {
				go()->getDbConnection()->rollBack();
			}

			$this->assertTrue($tmpFile->exists());
			$this->assertFileDoesNotExist($blob->path());

			// the caller can retry
			$this->assertTrue(Blob::fromTmp($tmpFile)->save());
			$this->assertFileExists($blob->path());
		} finally {
			Blob::delete(['id' => $blob->id]);
			if ($tmpFile->exists()) {
				$tmpFile->delete();
			}
		}
	}

	public static function raceProvider(): array
	{
		return ['string' => [false], 'temp file' => [true]];
	}

	/**
	 * Request A writes a new file, request B saves the same content and finds the file, A rolls back and removes it,
	 * B commits. B's row must not end up without a file.
	 */
	#[DataProvider('raceProvider')]
	public function testFileRemovedByOtherRollbackIsRestoredOnCommit(bool $fromTmp)
	{
		$content = "race " . uniqid();
		$path = Blob::buildPath(bin2hex(sha1($content, true)));
		// the file of request A, whose row is not committed
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0775, true);
		}
		file_put_contents($path, $content);

		$tmpFile = null;
		if ($fromTmp) {
			$tmpFile = File::tempFile('txt');
			$tmpFile->putContents($content);
			$blob = Blob::fromTmp($tmpFile);
		} else {
			$blob = $this->newBlob($content);
		}

		try {
			go()->getDbConnection()->beginTransaction();
			try {
				$this->assertTrue($blob->save());
				// request A rolls back and removes its file, because it sees no committed row
				unlink($path);
			} finally {
				go()->getDbConnection()->commit();
			}

			$this->assertTrue($this->hasRow($blob->id));
			$this->assertFileExists($path);
			$this->assertSame($content, file_get_contents($path));
		} finally {
			Blob::delete(['id' => $blob->id]);
			if ($tmpFile && $tmpFile->exists()) {
				$tmpFile->delete();
			}
		}
	}

	/**
	 * A dry run, so that the test doesn't delete orphan files of the installation it runs on
	 */
	public function testRemoveMissingFromFilesystemReportsOrphans()
	{
		$orphanContent = "orphan " . uniqid();
		$orphan = Blob::buildPath(bin2hex(sha1($orphanContent, true)));
		if (!is_dir(dirname($orphan))) {
			mkdir(dirname($orphan), 0775, true);
		}
		file_put_contents($orphan, $orphanContent);
		$notABlob = dirname($orphan) . '/notablob.txt';
		file_put_contents($notABlob, 'x');

		$blob = $this->newBlob("referenced " . uniqid());
		$this->assertTrue($blob->save());

		try {
			ob_start();
			try {
				Blob::removeMissingFromFilesystem(false);
			} finally {
				$output = ob_get_clean();
			}
			$this->assertStringContainsString(basename($orphan) . ": NOT FOUND\n", $output);
			$this->assertStringContainsString($blob->id . ": found\n", $output);
			$this->assertStringContainsString("notablob.txt: not a blob\n", $output);
			$this->assertFileExists($orphan);
		} finally {
			unlink($orphan);
			unlink($notABlob);
			Blob::delete(['id' => $blob->id]);
		}
	}

	private function storedName(string $id): string
	{
		return go()->getDbConnection()->selectSingleValue('name')->from('core_blob')->where('id', '=', $id)->single();
	}

	private function blobOfType(string $type, string $name): Blob
	{
		$blob = new Blob();
		$blob->type = $type;
		$blob->name = $name;
		return $blob;
	}

	/**
	 * An SVG opened in the browser is downloaded as text/plain, also when it's asked inline. The disposition is
	 * decided on the real type, because text/plain itself is safe to show inline.
	 */
	public function testSvgOpenedAsPageIsDownloadedAsText()
	{
		$headers = $this->blobOfType('image/svg+xml', 'logo.svg')->getOutputHeaders(true, 'document');

		$this->assertSame('text/plain', $headers['Content-Type']);
		$this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
		$this->assertSame('Sec-Fetch-Dest', $headers['Vary']);
	}

	public function testSvgWithoutFetchDestIsDownloadedAsText()
	{
		// the CLI request has no Sec-Fetch-Dest header, like a browser that doesn't send it
		$headers = $this->blobOfType('image/svg+xml', 'logo.svg')->getOutputHeaders(true);

		$this->assertSame('text/plain', $headers['Content-Type']);
		$this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
	}

	public function testSvgLoadedAsImageKeepsType()
	{
		$headers = $this->blobOfType('image/svg+xml', 'logo.svg')->getOutputHeaders(true, 'image');

		$this->assertSame('image/svg+xml', $headers['Content-Type']);
		$this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
		$this->assertSame('Sec-Fetch-Dest', $headers['Vary']);
	}

	public function testSafeTypeIsShownInline()
	{
		$headers = $this->blobOfType('image/png', 'photo.png')->getOutputHeaders(true, 'document');

		$this->assertSame('image/png', $headers['Content-Type']);
		$this->assertStringStartsWith('inline;', $headers['Content-Disposition']);
		$this->assertArrayNotHasKey('Vary', $headers);
	}

	/**
	 * A routed ID gives the blob that the module's blob<Method>() stores
	 */
	public function testFindByRoutedId(): void
	{
		$text = 'routed ' . uniqid();
		$blob = Blob::findById('community-test-echo-' . str_replace(' ', '_', $text));
		$this->assertInstanceOf(Blob::class, $blob);
		$this->assertSame(sha1('echo ' . str_replace(' ', '_', $text)), $blob->id);
		$this->assertSame('echo ' . str_replace(' ', '_', $text), $blob->getFile()->getContents());

		// the slash form too
		$this->assertSame(sha1('echo ' . $text), Blob::findById('community/test/echo/' . $text)->id);

		Blob::delete(['id' => [$blob->id, sha1('echo ' . $text)]]);
	}

	public static function unroutableIds(): array
	{
		return [
			'no blob' => ['community-test-echo-none'],
			'missing argument' => ['community-test-echo'],
			'unknown method' => ['community-test-nothing-1'],
			// only methods that start with "blob" are called, not eg. Module::get()
			'other method' => ['community-test-get'],
			'private method' => ['community-test-private'],
			'no identifier' => ['community/test/echo(1)/x'],
			'unknown module' => ['community-nothing-echo-1'],
			'module not installed' => ['community-email-part-1-1'],
			'path in package' => ['../test/echo/x'],
		];
	}

	/**
	 * A route that doesn't give a stored blob finds nothing
	 */
	#[DataProvider('unroutableIds')]
	public function testUnroutableIdFindsNothing(string $id): void
	{
		if ($id === 'community-email-part-1-1' && \go\core\model\Module::isInstalled('community', 'email', true)) {
			$this->markTestSkipped('The e-mail module is installed');
		}
		$this->assertNull(Blob::findById($id));
	}
}
