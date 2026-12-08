<?php
namespace go\modules\business\finance\install;

use go\core\fs\Blob;
use go\core\fs\Folder;
use go\core\model\PdfTemplate;
use go\core\TemplateParser;
use go\core\util\DateTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Billing PDF templates are converted to finance templates. The rows are like the templates of a real installation:
 * placeholders as %name% and {name}, <gotpl> conditions escaped by the editor and positions in points.
 */
class BillingPdfTemplateConverterTest extends TestCase
{
	private ?Folder $dataFolder = null;

	protected function setUp(): void
	{
		$this->dataFolder = Folder::tempFolder();
	}

	protected function tearDown(): void
	{
		$this->dataFolder?->delete();
	}

	private function row(array $values = []): array
	{
		return array_merge([
			'id' => 15,
			'name' => 'Factuur NL',
			'title' => 'FACTUUR',
			'right_col' => "Intermesh B.V.\nVeemarktkade 8\n\nKvK: 17284308",
			'left_col' => "%customer_to% \n%formatted_address%\n%customer_vat_no%\n",
			'margin_top' => 111,
			'margin_bottom' => 30,
			'margin_left' => 30,
			'margin_right' => 30,
			'page_format' => 'A4',
			'stationery_paper' => '',
			'footer' => '',
			'closing' => '<p>Graag binnen 14 dagen betalen.</p>',
			'number_name' => 'Factuurnummer',
			'reference_name' => 'Referentie',
			'date_name' => 'Factuurdatum',
			'logo' => '',
			'logo_width' => 191,
			'logo_height' => 51,
			'logo_top' => 30,
			'logo_left' => 365,
			'left_col_top' => 30,
			'left_col_left' => 30,
			'right_col_top' => 96,
			'right_col_left' => 365,
			'show_amounts' => 1,
			'show_nett_unit_price' => 1,
			'show_nett_total_price' => 1,
			'show_summary_totals' => 1,
			'show_vat' => 0,
			'show_reference' => 1,
			'show_date_sent' => 0,
			'show_units' => 0,
			'show_page_numbers' => 0,
			'logo_only_first_page' => 0,
			'repeat_header' => 0,
			'use_html_table' => 0,
		], $values);
	}

	private function convert(array $row, string $language = 'nl'): array
	{
		$converter = new BillingPdfTemplateConverter($this->dataFolder->getPath());
		$template = $converter->convert($row, $language, new PdfTemplate());
		$html = end($template->blocks)->content;
		return [$template, $html, $converter->getWarnings()];
	}

	public function testPageSettingsInMillimetres(): void
	{
		[$template] = $this->convert($this->row(['page_format' => 'A4-L']));

		$this->assertSame('Factuur NL', $template->name);
		$this->assertSame('nl', $template->language);
		$this->assertSame('mm', $template->measureUnit);
		$this->assertSame('A4', $template->pageSize);
		$this->assertTrue($template->landscape);
		$this->assertEqualsWithDelta(10.58, $template->marginLeft, 0.01);
		$this->assertEqualsWithDelta(39.16, $template->marginTop, 0.01);

		// The header starts at the top of the highest column, above the top margin of the next pages
		$this->assertEqualsWithDelta(10.58, end($template->blocks)->y, 0.01);
	}

	public function testHeaderPlaceholders(): void
	{
		[, $html, $warnings] = $this->convert($this->row([
			'left_col' => "%customer_to% \n{formatted_address}\n%customer_vat_no%\n%customer_extra%",
		]));

		$this->assertStringContainsString('<span style="font-size:16pt;font-weight:bold">FACTUUR</span>', $html);
		$this->assertStringContainsString('{{document.formattedAddress|nl2br}}', $html);
		// A line with only placeholders is left out when they are empty, like billing did
		$this->assertStringContainsString('[if {{document.customerTo}}]{{document.customerTo}}<br />[/if]', $html);
		$this->assertStringContainsString('[if {{customer.vatNo}}]{{customer.vatNo}}<br />[/if]', $html);
		$this->assertStringContainsString('Intermesh B.V.<br />', $html);

		$this->assertStringNotContainsString('customer_extra', $html);
		$this->assertCount(1, $warnings);
		$this->assertStringContainsString('%customer_extra%', $warnings[0]);
	}

	public function testRightColumnStartsLowerWithSpacer(): void
	{
		[, $html] = $this->convert($this->row());

		// right_col_top 96 - left_col_top 30
		$this->assertStringContainsString('<td height="66pt"></td>', $html);
		// The left column is as wide as the gap to the right column: (365 - 30) / (595.28 - 60)
		$this->assertStringContainsString('<td width="62.58%">', $html);
	}

	public function testOrderDataUnderLeftColumn(): void
	{
		[, $html] = $this->convert($this->row());

		$this->assertStringContainsString('<b>Factuurnummer:</b></td><td width="55%">{{document.number}}', $html);
		$this->assertStringContainsString('<b>Factuurdatum:</b></td><td width="55%">{{document.date|date:d-m-Y}}', $html);
		$this->assertStringContainsString("[if {{document.reference}}]\n<tr><td width=\"45%\"><b>Referentie:</b>", $html);
	}

	public function testOrderDataPlaceholderIsNotRepeated(): void
	{
		[, $html] = $this->convert($this->row(['left_col' => "{customer_to}\n\n{order_data}"]));

		$this->assertSame(1, substr_count($html, '{{document.number}}'));
	}

	public function testClosingConditions(): void
	{
		$closing = '<p>Betalen naar IBAN.</p><p>&lt;gotpl if="partially_paid"&gt;Er moet nog <b>{to_be_paid}</b> worden betaald.&lt;/gotpl&gt;</p>'
			. '<gotpl if="fully_paid">Bedankt!</gotpl>';

		[, $html, $warnings] = $this->convert($this->row(['closing' => $closing]));

		$this->assertStringContainsString('[if {{document.paidAmount}} > 0 && {{outstanding}} > 0]Er moet nog <b>{{book.currency}} {{outstanding|number}}</b> worden betaald.[/if]', $html);
		$this->assertStringContainsString('[if {{outstanding}} <= 0]Bedankt![/if]', $html);
		$this->assertSame([], $warnings);
	}

	public function testUnknownConditionIsReported(): void
	{
		[, $html, $warnings] = $this->convert($this->row(['closing' => '<gotpl if="contact:name">Text</gotpl>']));

		$this->assertStringContainsString('[if 1]Text[/if]', $html);
		$this->assertCount(1, $warnings);
	}

	public static function itemColumnProvider(): array
	{
		return [
			'all prices' => [['show_vat' => 1], ['Quantity', 'Unit price', 'VAT', 'Total', 'Subtotal'], []],
			'no unit price' => [['show_nett_unit_price' => 0], ['Quantity', 'Total', 'Subtotal'], ['Unit price', '>VAT<']],
			'no quantity or totals' => [['show_amounts' => 0, 'show_summary_totals' => 0], ['Description', 'Unit price'], ['Quantity', 'Subtotal', 'document.showTotals']],
		];
	}

	#[DataProvider('itemColumnProvider')]
	public function testItemColumnsFollowFlags(array $flags, array $present, array $absent): void
	{
		[, $html] = $this->convert($this->row($flags), 'en');

		foreach ($present as $text) {
			$this->assertStringContainsString($text, $html);
		}
		foreach ($absent as $text) {
			$this->assertStringNotContainsString($text, $html);
		}
	}

	public function testUnsupportedFlagIsReported(): void
	{
		[, , $warnings] = $this->convert($this->row(['show_units' => 1]));

		$this->assertSame(['These options are not converted: show_units.'], $warnings);
	}

	public function testLogoOnEveryPage(): void
	{
		$this->dataFolder->getFolder('public/billing/templates')->create();
		$file = $this->dataFolder->getFile('public/billing/templates/15.jpg');
		$im = imagecreatetruecolor(10, 10);
		imagejpeg($im, $file->getPath());

		[$template, , $warnings] = $this->convert($this->row(['logo' => 'public/billing/templates/15.jpg']));

		$logo = $template->getLogo();
		Blob::delete(['id' => $logo->id]);

		$this->assertSame([], $warnings);
		$this->assertNotNull($logo);
		$this->assertStringContainsString('<img src="{{logo}}" width="191pt" height="51pt" />', $template->header);
		$this->assertEqualsWithDelta(10.58, $template->headerY, 0.01);
		$this->assertCount(1, $template->blocks);
	}

	public function testMissingLogoIsReported(): void
	{
		[$template, , $warnings] = $this->convert($this->row(['logo' => 'public/billing/templates/99.jpg']));

		$this->assertNull($template->getLogo());
		$this->assertNull($template->header);
		$this->assertCount(1, $warnings);
		$this->assertStringContainsString('99.jpg', $warnings[0]);
	}

	public function testFooterWithPageNumbers(): void
	{
		[$template] = $this->convert($this->row(['footer' => 'Intermesh B.V.', 'show_page_numbers' => 1]));

		$this->assertSame('Intermesh B.V.<br />{{pageNumberWithTotal}}', $template->footer);
		// The content stops above the footer: 30pt margin + 3 lines of 12pt
		$this->assertEqualsWithDelta(23.28, $template->marginBottom, 0.01);
		$this->assertEqualsWithDelta(-23.28, $template->footerY, 0.01);
	}

	/**
	 * The generated template must be valid for the template parser
	 */
	public function testParsesWithDocument(): void
	{
		[, $html] = $this->convert($this->row([
			'closing' => '<gotpl if="nothing_paid">Nog te betalen: {to_be_paid}</gotpl>',
		]));

		$parser = new TemplateParser();
		$parser->addModel('book', ['currency' => '€']);
		$parser->addModel('customer', ['name' => 'Acme', 'vatNo' => 'NL123']);
		$parser->addModel('document', [
			'customerTo' => 'Acme B.V.',
			'formattedAddress' => "Street 1\n1234 AB City",
			'number' => 'I2022-0001',
			'date' => new DateTime('2022-09-15'),
			'reference' => '',
			'greeting' => '',
			'closing' => '',
			'showPricePerLine' => true,
			'showTotals' => true,
			'vatReverseCharge' => false,
			'subTotalPrice' => 81,
			'totalPrice' => 98.01,
			'paidAmount' => 0,
			'vatTotals' => [['rate' => 21, 'price' => 17.01]],
			'itemGroups' => [['showAs' => 'normal', 'title' => '', 'subTotalPrice' => 81, 'items' => [
				['description' => 'Hosting', 'quantity' => 1, 'unitPrice' => 36, 'vatRate' => 21],
				['description' => 'Module', 'quantity' => 1, 'unitPrice' => 45, 'vatRate' => 21],
			]]],
		]);

		$out = $parser->parse($html);

		$this->assertStringNotContainsString('[if', $out);
		$this->assertStringNotContainsString('{{', $out);
		$this->assertStringContainsString('Acme B.V.', $out);
		$this->assertStringContainsString('NL123', $out);
		$this->assertStringContainsString('I2022-0001', $out);
		$this->assertStringContainsString('15-09-2022', $out);
		$this->assertStringContainsString('€ 98,01', $out);
		$this->assertStringContainsString('Nog te betalen: € 98,01', $out);
		$this->assertStringNotContainsString('Referentie', $out);
	}
}
