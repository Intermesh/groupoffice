<?php

namespace go\core\model;

use go\core\util\PdfRenderer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SettingsTest extends TestCase
{
	private ?string $language;
	private ?string $pdfFont;

	protected function setUp(): void
	{
		$settings = go()->getSettings();
		$this->language = $settings->language;
		$this->pdfFont = $settings->pdfFont;
	}

	protected function tearDown(): void
	{
		// Only changed in memory, never saved
		$settings = go()->getSettings();
		$settings->language = $this->language;
		$settings->pdfFont = $this->pdfFont;
	}

	public static function languageFontProvider(): array
	{
		return [
			'English' => ['en', 'dejavusans'],
			'Dutch' => ['nl', 'dejavusans'],
			'Japanese' => ['ja', 'kozgopromedium'],
			'Simplified Chinese' => ['zh_cn', 'stsongstdlight'],
			'Traditional Chinese' => ['zh_tw', 'msungstdlight'],
			'Korean' => ['ko', 'hysmyeongjostdmedium'],
		];
	}

	#[DataProvider('languageFontProvider')]
	public function testResolvePdfFontFollowsLanguage(string $language, string $font): void
	{
		$settings = go()->getSettings();
		$settings->pdfFont = null;
		$settings->language = $language;

		$this->assertSame($font, $settings->resolvePdfFont());
	}

	public function testResolvePdfFontUsesFallbackForWesternLanguages(): void
	{
		$settings = go()->getSettings();
		$settings->pdfFont = null;

		$settings->language = 'en';
		$this->assertSame('helvetica', $settings->resolvePdfFont('helvetica'));

		$settings->language = 'ja';
		$this->assertSame('kozgopromedium', $settings->resolvePdfFont('helvetica'));
	}

	public function testPdfFontSettingWins(): void
	{
		$settings = go()->getSettings();
		$settings->language = 'ja';
		$settings->pdfFont = 'kozminproregular';

		$this->assertSame('kozminproregular', $settings->resolvePdfFont());
	}

	public function testPdfFontFilesExist(): void
	{
		foreach (Settings::PDF_LANGUAGE_FONTS as $font) {
			$this->assertFileExists(K_PATH_FONTS . $font . '.php');
		}
	}

	public function testPdfRendererUsesLanguageFont(): void
	{
		$settings = go()->getSettings();
		$settings->pdfFont = null;
		$settings->language = 'ja';

		$pdf = new PdfRenderer();
		$this->assertSame('kozgopromedium', $pdf->defaultFont);

		// CID fonts have no bold or italic font files
		$pdf->AddPage();
		$pdf->h1('カレンダー');
		$pdf->bold();
		$pdf->Cell(0, 0, '予定');
		$pdf->italic();
		$pdf->Cell(0, 0, '日本語');
		$pdf->normal();

		$this->assertStringStartsWith('%PDF', $pdf->Output('', 'S'));
	}

	public function testPdfRendererKeepsExplicitFont(): void
	{
		$settings = go()->getSettings();
		$settings->pdfFont = null;
		$settings->language = 'ja';

		$pdf = new class extends PdfRenderer {
			public $defaultFont = 'helvetica';
		};

		$this->assertSame('helvetica', $pdf->defaultFont);
	}

	/**
	 * The header of a calendar print showed Japanese month names as "???", because TCPDF used helvetica there #38438
	 */
	public function testPdfRendererUsesLanguageFontInHeaderAndFooter(): void
	{
		$settings = go()->getSettings();
		$settings->pdfFont = null;
		$settings->language = 'ja';

		// Static, because Output() unsets the properties of the PDF object
		$pdf = new class extends PdfRenderer {
			public static array $usedFonts = [];

			public function Header() {
				$this->SetFont(null, 'B', 16);
				self::$usedFonts['header'] = $this->FontFamily;
			}

			public function Footer() {
				$this->SetFont(null, '', 8);
				self::$usedFonts['footer'] = $this->FontFamily;
			}
		};
		$class = get_class($pdf);

		$pdf->AddPage();
		$pdf->Cell(0, 0, '予定');
		$this->assertStringStartsWith('%PDF', $pdf->Output('', 'S'));

		$this->assertSame(['header' => 'kozgopromedium', 'footer' => 'kozgopromedium'], $class::$usedFonts);
	}

	public static function browserLanguageProvider(): array
	{
		return [
			'Language with region' => ['ja-JP,ja;q=0.9,en;q=0.8', 'ja'],
			'Region file exists' => ['pt-BR,pt;q=0.9', 'pt_br'],
			'First supported language' => ['xx-XX,nl;q=0.8', 'nl'],
			'Simplified Chinese' => ['zh-CN,zh;q=0.9', 'zh_cn'],
			'Chinese without region' => ['zh', 'zh_cn'],
			'Traditional Chinese' => ['zh-TW,zh;q=0.9', 'zh_tw'],
			'Unsupported' => ['xx', 'en'],
			'Path traversal' => ['../../index', 'en'],
		];
	}

	#[DataProvider('browserLanguageProvider')]
	public function testDefaultLanguageFromBrowser(string $acceptLanguage, string $expected): void
	{
		$old = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
		$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $acceptLanguage;
		try {
			$method = new \ReflectionMethod(Settings::class, 'getDefaultLanguage');
			$this->assertSame($expected, $method->invoke(go()->getSettings()));
		} finally {
			if($old === null) {
				unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
			} else {
				$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $old;
			}
		}
	}

	public function testSetLanguageParameterIsValidated(): void
	{
		$method = new \ReflectionMethod(Settings::class, 'getDefaultLanguage');
		$old = $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null;
		unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
		try {
			$_GET['SET_LANGUAGE'] = 'ko';
			$this->assertSame('ko', $method->invoke(go()->getSettings()));

			$_GET['SET_LANGUAGE'] = '../../../index';
			$this->assertSame('en', $method->invoke(go()->getSettings()));
		} finally {
			unset($_GET['SET_LANGUAGE']);
			if($old !== null) {
				$_SERVER['HTTP_ACCEPT_LANGUAGE'] = $old;
			}
		}
	}

	public static function pdfFontValidationProvider(): array
	{
		return [
			'Automatic' => ['', true],
			'Installed font' => ['kozgopromedium', true],
			'Unknown font' => ['nosuchfont', false],
			'Path traversal' => ['../../tcpdf', false],
		];
	}

	#[DataProvider('pdfFontValidationProvider')]
	public function testPdfFontMustBeInstalled(string $font, bool $valid): void
	{
		$settings = go()->getSettings();
		$settings->pdfFont = $font;

		$this->assertSame($valid, $settings->validate());
		$this->assertSame(!$valid, $settings->hasValidationErrors('pdfFont'));
	}
}
