<?php
namespace go\core\fs;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileTest extends TestCase
{
	public static function hostileNames(): array
	{
		return [
			['/../../../pwned.php'],
			['../pwned.php'],
			['\\..\\..\\pwned.php'],
			['/../' . str_repeat('../', 10) . 'etc/cron.d/pwned'],
			['..'],
			["/../pwned.php\0.txt"],
		];
	}

	public function testTempFileWithoutExtension()
	{
		$this->assertStringNotContainsString('.', File::tempFile()->getName());
		$this->assertSame('txt', File::tempFile('txt')->getExtension());
	}

	#[DataProvider('hostileNames')]
	public function testTempFileStaysInTmpFolder(string $name)
	{
		$tmp = go()->getTmpFolder()->create();
		$file = File::tempFile($name);

		$this->assertSame(
			$tmp->getPath(),
			dirname($file->getPath()),
			"Temp file for '" . addcslashes($name, "\0") . "' escaped the tmp folder: " . $file->getPath()
		);
	}

	/**
	 * Reproduces api/upload.php: the file is opened for writing, which creates missing parent folders.
	 */
	#[DataProvider('hostileNames')]
	public function testOpenDoesNotWriteOutsideTmpFolder(string $name)
	{
		$tmp = go()->getTmpFolder()->create();
		$marker = dirname($tmp->getPath()) . '/pwned.php';
		$this->assertFileDoesNotExist($marker);

		$file = File::tempFile($name);
		$fp = $file->open('w+');
		$this->assertNotFalse($fp);
		fwrite($fp, 'x');
		fclose($fp);

		$this->assertFileDoesNotExist($marker);
		$this->assertSame($tmp->getPath(), dirname(realpath($file->getPath())));

		$file->delete();
	}

	public function testStripInvalidCharsRemovesControlCharacters()
	{
		$this->assertSame('a.txt', File::stripInvalidChars("a\0.txt"));
		$this->assertSame('ab.txt', File::stripInvalidChars("a\r\nb.txt"));
		$this->assertSame('pwned.php', File::stripInvalidChars('/../pwned.php'));
		$this->assertSame('unnamed', File::stripInvalidChars("\0"));
		$this->assertSame('Ünïcödé résumé.pdf', File::stripInvalidChars('Ünïcödé résumé.pdf'));
	}

	public function testTempFileKeepsNormalExtension()
	{
		$file = File::tempFile('txt');
		$this->assertSame('txt', $file->getExtension());

		$file = File::tempFile('my report.final.pdf');
		$this->assertSame('pdf', $file->getExtension());

		$file = File::tempFile('');
		$this->assertSame(go()->getTmpFolder()->getPath(), dirname($file->getPath()));
	}

	private const OUTPUT_HEADERS = ['Content-Type', 'Content-Length', 'Content-Disposition', 'Content-Transfer-Encoding',
		'X-Content-Type-Options', 'Content-Security-Policy', 'Cache-Control', 'Expires', 'Pragma', 'Last-Modified'];

	/**
	 * Set the download headers of a temporary file with this content and return them
	 */
	private function outputHeaders(string $name, string $data, array $headers = [], bool $inline = true): array
	{
		$file = File::tempFile($name);
		$file->putContents($data);
		$r = \go\core\http\Response::get();
		try {
			$file->setOutputHeaders(false, $headers, $inline);
			$result = [];
			foreach (self::OUTPUT_HEADERS as $header) {
				$result[$header] = $r->getHeader($header)[0] ?? null;
			}
			return $result;
		} finally {
			foreach (self::OUTPUT_HEADERS as $header) {
				$r->removeHeader($header);
			}
			$file->delete();
		}
	}

	public static function scriptFileProvider(): array
	{
		$xhtml = '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></html>';
		return [
			'xhtml without extension' => ['file', $xhtml],
			'xhtml with xml extension' => ['file.xml', $xhtml],
			'xhtml with txt extension' => ['file.txt', $xhtml],
			'html' => ['file.html', '<html><body><script>alert(1)</script></body></html>'],
			'svg' => ['file.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'],
		];
	}

	/**
	 * Files that can run scripts are downloaded, also when the content type is detected from the contents
	 */
	#[DataProvider('scriptFileProvider')]
	public function testScriptFileIsNotShownInline(string $name, string $data)
	{
		$headers = $this->outputHeaders($name, $data);

		$this->assertFalse(\go\core\http\Response::isSafeInlineContentType($headers['Content-Type']), $headers['Content-Type']);
		$this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
	}

	public function testInlineDispositionHeaderOfHtmlIsRefused()
	{
		$headers = $this->outputHeaders('file.html', '<p>x</p>', [
			'Content-Type' => 'text/html; charset=utf-8',
			'Content-Disposition' => 'inline; filename="file.html"'
		]);

		$this->assertSame('attachment; filename="file.html"', $headers['Content-Disposition']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
	}

	public function testPlainTextIsShownInlineInSandbox()
	{
		$headers = $this->outputHeaders('file.txt', 'Hello');

		$this->assertSame('text/plain', $headers['Content-Type']);
		$this->assertStringStartsWith('inline;', $headers['Content-Disposition']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);
		$this->assertSame('sandbox', $headers['Content-Security-Policy']);
	}

	public static function utf8Texts(): array
	{
		return [
			['Bestätigt'],
			["'Confirmed' => 'Confirmé',"],
			['één geïnstalleerd'],
			['Plain ASCII'],
		];
	}

	/**
	 * Short UTF-8 texts with a few accents were taken for SJIS, so "ä" became "ﾃ､"
	 */
	#[DataProvider('utf8Texts')]
	public function testConvertToUtf8KeepsUtf8(string $text)
	{
		$file = File::tempFile('csv');
		$file->putContents($text);
		$file->convertToUtf8();
		$this->assertSame($text, $file->getContents());
		$file->delete();
	}

	public function testConvertToUtf8ConvertsLatin1()
	{
		$file = File::tempFile('csv');
		$file->putContents(mb_convert_encoding('Bestätigt café', 'ISO-8859-1', 'UTF-8'));
		$file->convertToUtf8();
		$this->assertSame('Bestätigt café', $file->getContents());
		$file->delete();
	}

	/**
	 * A zip file like the Office formats make, with the entry that tells libmagic which format it is
	 */
	private static function officeZip(string $folder): string
	{
		$path = tempnam(sys_get_temp_dir(), 'officezip');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>');
		$zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships/>');
		$zip->addFromString($folder . '/document.xml', '<?xml version="1.0"?><x/>');
		$zip->close();
		$data = file_get_contents($path);
		unlink($path);
		return $data;
	}

	public static function officeFileProvider(): array
	{
		return [
			'xlsm' => ['report.xlsm', 'xl', 'application/vnd.ms-excel.sheet.macroEnabled.12'],
			'xlsx' => ['report.xlsx', 'xl', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
			'docm' => ['letter.docm', 'word', 'application/vnd.ms-word.document.macroEnabled.12'],
			'pptm' => ['slides.pptm', 'ppt', 'application/vnd.ms-powerpoint.presentation.macroEnabled.12'],
		];
	}

	/**
	 * The contents don't tell the Office formats with macros from those without, so their extension decides #38444
	 */
	#[DataProvider('officeFileProvider')]
	public function testContentTypeOfOfficeFileWithMacros(string $name, string $folder, string $contentType)
	{
		$file = File::tempFile($name);
		$file->putContents(self::officeZip($folder));
		try {
			$this->assertSame($contentType, $file->getContentType());
		} finally {
			$file->delete();
		}
	}

	/**
	 * The extension only refines the type of a zip file. It doesn't change what the contents say.
	 */
	public function testExtensionDoesNotOverruleContents()
	{
		$headers = $this->outputHeaders('report.xlsm', '<html><body><script>alert(1)</script></body></html>');
		$this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
		$this->assertStringNotContainsString('macroEnabled', $headers['Content-Type']);

		$file = File::tempFile('page.html');
		$file->putContents(self::officeZip('xl'));
		try {
			$this->assertStringNotContainsString('html', $file->getContentType());
		} finally {
			$file->delete();
		}
	}

	public function testContentTypeOfExtension()
	{
		$this->assertSame('application/vnd.ms-excel.sheet.macroEnabled.12', File::contentTypeOfExtension('xlsm'));
		$this->assertSame('application/vnd.ms-excel', File::contentTypeOfExtension('xls'));
		$this->assertNull(File::contentTypeOfExtension('notanextension'));
		$this->assertNull(File::contentTypeOfExtension(''));
	}

	/**
	 * Pre-hashing links files into the blob store. Writing into a linked file must leave the other link unchanged, or
	 * the blob's content no longer matches its hash.
	 */
	public function testPutContentsLeavesOtherHardLinkUnchanged(): void
	{
		$folder = go()->getTmpFolder()->getFolder(uniqid('hardlink'))->create();
		try {
			$file = $folder->getFile('file.txt');
			$file->putContents('original');
			$link = $folder->getFile('link.txt');
			$this->assertTrue($file->link($link));

			$file->putContents('changed');

			$this->assertSame('changed', $file->getContents());
			$this->assertSame('original', $link->getContents());
			$this->assertSame(1, stat($file->getPath())['nlink']);
		} finally {
			$folder->delete();
		}
	}

	public function testBreakHardLinkKeepsContentAndMode(): void
	{
		$folder = go()->getTmpFolder()->getFolder(uniqid('hardlink'))->create();
		try {
			$file = $folder->getFile('file.txt');
			$file->putContents('original');
			chmod($file->getPath(), 0640);
			$this->assertTrue($file->link($folder->getFile('link.txt')));
			$inode = fileinode($file->getPath());

			File::breakHardLink($file->getPath());

			clearstatcache();
			$this->assertNotSame($inode, fileinode($file->getPath()));
			$this->assertSame('original', $file->getContents());
			$this->assertSame(0640, fileperms($file->getPath()) & 0777);
			$this->assertCount(2, $folder->getFiles(), 'No temporary file is left');
		} finally {
			$folder->delete();
		}
	}

	public function testBreakHardLinkLeavesSingleLinkAndMissingFileAlone(): void
	{
		$folder = go()->getTmpFolder()->getFolder(uniqid('hardlink'))->create();
		try {
			$file = $folder->getFile('file.txt');
			$file->putContents('original');
			$inode = fileinode($file->getPath());

			File::breakHardLink($file->getPath());
			File::breakHardLink($folder->getPath() . '/missing.txt');

			clearstatcache();
			$this->assertSame($inode, fileinode($file->getPath()));
		} finally {
			$folder->delete();
		}
	}
}
