<?php
namespace go\modules\legacy\billing;

use GO\Base\Fs\File;
use GO\Billing\Model\Template;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The logo of a document template is stored in the public folder, where anybody can open it in the browser. A file
 * that the browser shows as a page, or that the server could run, may not be stored as logo.
 */
class TemplateLogoTest extends TestCase
{
	private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';
	private const GIF = 'R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7';

	private array $files = [];

	protected function tearDown(): void
	{
		foreach ($this->files as $file) {
			if ($file->exists()) {
				$file->delete();
			}
		}
	}

	private function file(string $extension, string $content): File
	{
		$file = File::tempFile(uniqid('logo'), $extension);
		$file->putContents($content);
		return $this->files[] = $file;
	}

	/**
	 * @return array<string, array{string, string, bool}>
	 */
	public static function logos(): array
	{
		$png = base64_decode(self::PNG);
		$gif = base64_decode(self::GIF);
		$svg = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';

		return [
			'png' => ['png', $png, true],
			'gif' => ['gif', $gif, true],
			'upper case extension' => ['PNG', $png, true],
			'html' => ['html', '<script>alert(1)</script>', false],
			'svg' => ['svg', $svg, false],
			'php' => ['php', '<?php echo 1;', false],
			'image with php extension' => ['php', $png, false],
			'image with html extension' => ['html', $gif . '<script>alert(1)</script>', false],
			'html with image extension' => ['png', '<script>alert(1)</script>', false],
			'gif with png extension' => ['png', $gif, false],
			'no extension' => ['', $png, false],
		];
	}

	#[DataProvider('logos')]
	public function testOnlyRealImagesAreAllowed(string $extension, string $content, bool $allowed): void
	{
		$this->assertSame($allowed, Template::isAllowedLogo($this->file($extension, $content)));
	}
}
