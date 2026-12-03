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
			'Simplified Chinese' => ['cn', 'stsongstdlight'],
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
}
