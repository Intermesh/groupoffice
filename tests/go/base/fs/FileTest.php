<?php
namespace GO\Base\Fs;

use go\core\http\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * \GO\Base\Util\Http::outputDownloadHeaders() sends the content type of mimeType() when a file is shown inline, for
 * example for e-mail attachments and file versions. Files that can run scripts must not be shown inline.
 */
class FileTest extends TestCase
{
	public static function scriptExtensionProvider(): array
	{
		return [['html'], ['htm'], ['HTML'], ['xhtml'], ['xht'], ['svg'], ['xml'], ['xsl']];
	}

	#[DataProvider('scriptExtensionProvider')]
	public function testMimeTypeOfScriptFileIsNotShownInline(string $extension)
	{
		$file = new File('/tmp/file.' . $extension);
		$this->assertFalse(Response::isSafeInlineContentType($file->mimeType()), $extension . ': ' . $file->mimeType());
	}

	public function testMimeTypeOfPdfIsShownInline()
	{
		$file = new File('/tmp/file.pdf');
		$this->assertTrue(Response::isSafeInlineContentType($file->mimeType()));
	}

	public static function mimeTypeProvider(): array
	{
		return [
			// commented lines in mime.types are skipped
			['wav', 'audio/wav'],
			// extension in the middle of a line
			['mp3', 'audio/mpeg'],
			['MP3', 'audio/mpeg'],
			// whole extensions only: "mp" must not match "mpeg" of audio/mpeg
			['mpg', 'video/mpeg'],
			['c', 'text/x-csrc'],
			['d', 'text/x-dsrc'],
		];
	}

	#[DataProvider('mimeTypeProvider')]
	public function testMimeType(string $extension, string $mimeType)
	{
		$file = new File('/nonexistent/file.' . $extension);
		$this->assertSame($mimeType, $file->mimeType());
	}

	/**
	 * Pre-hashing links files into the blob store. A write into a linked file must leave the other link unchanged, also
	 * when it appends.
	 */
	public function testPutContentsLeavesOtherHardLinkUnchanged(): void
	{
		$folder = \go\core\fs\Folder::tempFolder();
		try {
			$path = $folder->getPath() . '/file.txt';
			$file = new File($path);
			$file->putContents('original');
			$this->assertTrue(link($path, $folder->getPath() . '/link.txt'));

			$file->putContents(' appended', FILE_APPEND);

			$this->assertSame('original appended', file_get_contents($path));
			$this->assertSame('original', file_get_contents($folder->getPath() . '/link.txt'));
		} finally {
			$folder->delete();
		}
	}

	public function testCopyOntoLinkedFileLeavesOtherHardLinkUnchanged(): void
	{
		$folder = \go\core\fs\Folder::tempFolder();
		try {
			file_put_contents($folder->getPath() . '/source.txt', 'new content');
			file_put_contents($folder->getPath() . '/target.txt', 'original');
			$this->assertTrue(link($folder->getPath() . '/target.txt', $folder->getPath() . '/link.txt'));

			(new File($folder->getPath() . '/source.txt'))->copy(new Folder($folder->getPath()), 'target.txt');

			$this->assertSame('new content', file_get_contents($folder->getPath() . '/target.txt'));
			$this->assertSame('original', file_get_contents($folder->getPath() . '/link.txt'));
		} finally {
			$folder->delete();
		}
	}
}
