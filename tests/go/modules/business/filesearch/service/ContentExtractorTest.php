<?php

namespace go\modules\business\filesearch\service;

use go\core\fs\File;
use go\core\util\Program;
use go\modules\business\filesearch\FileSearchFixtureTrait;
use go\modules\business\filesearch\model\Settings;
use PHPUnit\Framework\TestCase;
use ZipArchive;

require_once __DIR__ . '/../FileSearchFixtureTrait.php';

/**
 * The text that the index gets of each type of file
 */
class ContentExtractorTest extends TestCase
{
	use FileSearchFixtureTrait;

	/** @var File[] */
	private array $files = [];

	public static function setUpBeforeClass(): void
	{
		self::installFileSearch();
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallFileSearch();
	}

	protected function tearDown(): void
	{
		foreach ($this->files as $file) {
			$file->delete();
		}
	}

	private function extract(string $content, string $name, array $settings = []): ExtractedContent
	{
		$file = File::tempFile();
		$file->putContents($content);
		$this->files[] = $file;
		$model = clone Settings::get();
		foreach ($settings as $property => $value) {
			$model->$property = $value;
		}
		return (new ContentExtractor($model))->extract($file->getPath(), $name);
	}

	private function need(string $program): void
	{
		if (!Program::find($program)) {
			$this->markTestSkipped("$program is not installed");
		}
	}

	private function docx(string $text, string $author): string
	{
		$file = File::tempFile('docx');
		$this->files[] = $file;
		$zip = new ZipArchive();
		$zip->open($file->getPath(), ZipArchive::CREATE);
		$zip->addFromString('word/document.xml', "<w:document xmlns:w=\"w\"><w:body><w:p><w:r><w:t>$text</w:t></w:r></w:p></w:body></w:document>");
		$zip->addFromString('docProps/core.xml', "<cp:coreProperties><dc:creator>$author</dc:creator></cp:coreProperties>");
		$zip->close();
		return $file->getContents();
	}

	private function png(string $text): string
	{
		$small = imagecreatetruecolor(8 * strlen($text) + 20, 30);
		imagefill($small, 0, 0, imagecolorallocate($small, 255, 255, 255));
		imagestring($small, 5, 10, 8, $text, imagecolorallocate($small, 0, 0, 0));
		$image = imagescale($small, imagesx($small) * 4, imagesy($small) * 4, IMG_BICUBIC);
		ob_start();
		imagepng($image);
		return ob_get_clean();
	}

	public function testWordWithAuthor(): void
	{
		$content = $this->extract($this->docx('Hello world', 'Jan &amp; Co'), 'a.docx');
		$this->assertSame('Hello world', $content->text);
		$this->assertSame('Jan & Co', $content->author);
	}

	public function testOldWord(): void
	{
		$this->need('catdoc');
		$content = $this->extract(file_get_contents(__DIR__ . '/../fixtures/old.doc'), 'old.doc');
		$this->assertStringContainsString('De offerte voor de Zuiderzeewerken', $content->text);
	}

	public function testRtf(): void
	{
		$this->need('catdoc');
		$this->assertStringContainsString('Rich words', $this->extract('{\rtf1\ansi Rich words\par}', 'a.rtf')->text);
	}

	public function testPlainText(): void
	{
		$this->assertSame('één', $this->extract('één', 'a.txt')->text);
		$this->assertSame('één', $this->extract("\xE9\xE9n", 'a.txt')->text, 'Windows-1252');
		$this->assertSame('één', $this->extract("\xFF\xFE" . mb_convert_encoding('één', 'UTF-16LE'), 'a.txt')->text, 'UTF-16');
	}

	public function testALongTextIsCut(): void
	{
		$content = $this->extract(str_repeat('é word ', 200000), 'a.txt');
		$this->assertTrue($content->truncated);
		$this->assertSame(ContentExtractor::MAX_TEXT, mb_strlen($content->text));
	}

	public function testHtmlHasNoScripts(): void
	{
		$text = $this->extract('<!DOCTYPE html><html><head><script>var secret</script></head><body><p>Hello</p></body></html>', 'a.html')->text;
		$this->assertSame('Hello', $text);
	}

	public function testUnsupported(): void
	{
		$this->assertFalse($this->extract("some words in a log\n", 'a.log')->supported);
		$this->assertFalse($this->extract("\0\1\2\3\xFF\xFE\0", 'a.bin')->supported);
		$this->assertFalse($this->extract($this->png('A photo'), 'a.png')->supported, 'Without the setting for images');
	}

	public function testMessageWithAttachments(): void
	{
		$message = "From: Jan Jansen <jan@example.com>\r\nTo: piet@example.com\r\nSubject: The offer\r\nDate: Thu, 24 Dec 2026 10:00:00 +0100\r\n"
			. "MIME-Version: 1.0\r\nContent-Type: multipart/mixed; boundary=\"b1\"\r\n\r\n"
			. "--b1\r\nContent-Type: text/plain; charset=utf-8\r\n\r\nSee the attachment\r\n"
			. "--b1\r\nContent-Type: application/octet-stream; name=\"offer.docx\"\r\nContent-Disposition: attachment; filename=\"offer.docx\"\r\n"
			. "Content-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($this->docx('Words in the attachment', 'X'))) . "\r\n--b1--\r\n";
		$content = $this->extract($message, 'message.eml');
		foreach (['The offer', 'piet@example.com', 'See the attachment', 'offer.docx', 'Words in the attachment'] as $text) {
			$this->assertStringContainsString($text, $content->text);
		}
		$this->assertSame('Jan Jansen <jan@example.com>', $content->author);
	}

	public function testCharacterRecognition(): void
	{
		$this->need('tesseract');
		$png = $this->png('Scanned invoice from Amsterdam harbour');
		$this->assertStringContainsString('Amsterdam', $this->extract($png, 'a.png', ['ocrImages' => true])->text);

		$this->need('pdftoppm');
		$pdf = new \TCPDF();
		$pdf->setPrintHeader(false);
		$pdf->setPrintFooter(false);
		$pdf->AddPage();
		$pdf->Image('@' . $png, 10, 10, 180);
		$pdf->AddPage();
		$pdf->Image('@' . $this->png('Second page about Rotterdam city centre'), 10, 10, 180);
		$scan = $pdf->Output('', 'S');

		$content = $this->extract($scan, 'scan.pdf');
		$this->assertStringContainsString('Amsterdam', $content->text);
		$this->assertStringContainsString('Rotterdam', $content->text);
		$this->assertStringNotContainsString('Amsterdam', $this->extract($scan, 'scan.pdf', ['ocrScans' => false])->text);
	}

	public function testLanguagesCantBeAnOption(): void
	{
		foreach (['eng', 'eng+nld', 'chi_sim'] as $valid) {
			$this->assertTrue(Settings::isValidLanguages($valid), $valid);
		}
		foreach (['', '-l', 'eng nld', '../x', "eng\n", 'eng+'] as $invalid) {
			$this->assertFalse(Settings::isValidLanguages($invalid), $invalid);
		}
	}
}
