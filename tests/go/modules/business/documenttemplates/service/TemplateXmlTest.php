<?php

namespace go\modules\business\documenttemplates\service;

use go\core\exception\UserMessage;
use go\core\template\LegacyTemplateParser;
use go\core\TemplateParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The tags in the XML of documents: they can be split over markup, and blocks can go over paragraphs and table rows
 */
class TemplateXmlTest extends TestCase
{
	private const W = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
	private const ODF = 'xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0"';

	private const MODELS = [
		'contact' => ['name' => 'John <b> & {{contact.secret}} [if', 'first' => 'John', 'secret' => 'SECRET', 'lines' => "One\nTwo\tthree", 'empty' => ''],
		'items' => [['name' => 'Pen', 'price' => 1], ['name' => 'Ink', 'price' => 2]],
		'none' => []
	];

	private static function fill(string $xml): string
	{
		$template = new TemplateXml($xml);
		$old = new LegacyTemplateParser($template->encode(...));
		$parser = (new TemplateParser())->setValueEncoder($template->encode(...))->enableLegacyTags($old);
		foreach (self::MODELS as $name => $model) {
			$parser->addModel($name, $model);
		}
		return $template->fill($parser->parse(...));
	}

	private static function word(string $body): string
	{
		$xml = self::fill('<w:document ' . self::W . '><w:body>' . $body . '<w:sectPr/></w:body></w:document>');
		preg_match('/<w:body>(.*)<w:sectPr\/><\/w:body>/s', $xml, $m);
		return $m[1];
	}

	private static function odf(string $body): string
	{
		preg_match('/<office:text>(.*)<\/office:text>|<office:text\/>/s', self::fill('<office:document-content ' . self::ODF . '><office:text>' . $body . '</office:text></office:document-content>'), $m);
		return $m[1] ?? '';
	}

	/**
	 * A paragraph with a run for every text
	 */
	private static function p(string ...$texts): string
	{
		return '<w:p>' . implode('', array_map(fn($t) => '<w:r><w:rPr><w:b/></w:rPr><w:t>' . htmlspecialchars($t, ENT_NOQUOTES) . '</w:t></w:r>', $texts)) . '</w:p>';
	}

	private static function row(string ...$cells): string
	{
		return '<w:tr>' . implode('', array_map(fn($c) => '<w:tc><w:tcPr/>' . self::p($c) . '</w:tc>', $cells)) . '</w:tr>';
	}

	/**
	 * The text with a line for every paragraph, and a line with the cells for every row
	 */
	private static function text(string $xml): string
	{
		$xml = preg_replace('/<\/w:p>(?=<\/w:tc>)|<\/text:p>(?=<\/table:table-cell>)/', '|', $xml);
		$xml = preg_replace('/<\/w:(p|tr)>|<w:p\/>|<\/text:(p|h)>|<text:p[^>]*\/>|<\/table:table-row>/', "\n", $xml);
		return trim(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1));
	}

	public static function wordTemplates(): array
	{
		return [
			'plain' => [self::p('Dear {{contact.first}},'), 'Dear John,'],
			'old tag' => [self::p('Dear {contact:first}, {CONTACT:FIRST} %contact:first%'), 'Dear John, John John'],
			'split over runs' => [self::p('Dear {', '{cont', 'act.fir', 'st}', '}!'), 'Dear John!'],
			'old tag split over runs' => [self::p('Dear {contact', ':first', '}!'), 'Dear John!'],
			'unknown tags stay' => [self::p('{unknown} [note] 50% {x:y} 100%'), '{unknown} [note] 50% {x:y} 100%'],
			'values are text' => [self::p('{{contact.name}}'), 'John <b> & {{contact.secret}} [if'],
			'values in a block are text' => [self::p('[if {{contact.first}}]{{contact.name}} {contact:name}[/if]'), 'John <b> & {{contact.secret}} [if John <b> & {{contact.secret}} [if'],
			'if in a text' => [self::p('a[if {{contact.first}} == "John"]b[else]c[/if]d'), 'abd'],
			'typographic quotes' => [self::p("a[if {{contact.first}} == \u{201C}Pete\u{201D}]b[else]c[/if]d"), 'acd'],
			'operators' => [self::p('[if {{contact.first}} && 3 > 2]yes[/if]'), 'yes'],
			'if over runs' => [self::p('a[if {{contact.empty}}]b', 'c', 'd[/if]e', 'f'), 'aef'],
			'gotpl' => [self::p('a<gotpl if="contact:first">b</gotpl><gotpl if="contact:empty">c</gotpl>d'), 'abd'],
			'gotpl over paragraphs' => [self::p('<gotpl if="contact:empty">') . self::p('hidden') . self::p('</gotpl>') . self::p('shown'), 'shown'],
			'each over paragraphs' => [self::p('[each i in items]') . self::p('{{i.name}}') . self::p('[/each]') . self::p('end'), "Pen\nInk\nend"],
			'each in one paragraph' => [self::p('[each i in items]{{i.name}}, [/each]'), 'Pen, Ink,'],
			'text around a block' => [self::p('before [if {{contact.empty}}]hidden') . self::p('hidden') . self::p('hidden[/if] after'), "before \n after"],
			'else in paragraphs' => [self::p('[if {{contact.empty}}]') . self::p('A') . self::p('[else]') . self::p('B') . self::p('[/if]'), 'B'],
			'each in if' => [self::p('[if {{contact.first}}][each i in items]') . self::p('{{i.name}}') . self::p('[/each][/if]'), "Pen\nInk"],
			'assign' => [self::p('[assign x = contact.first]') . self::p('{{x}}'), 'John'],
			'assign in each' => [self::p('[assign total = 0]') . self::p('[each i in items][assign parent.total = {{parent.total}} + {{i.price}}][/each]') . self::p('{{total}}'), '3'],
			'row' => ['<w:tbl>' . self::row('Name', 'Price') . self::row('[each i in items]{{i.name}}', '{{i.price}}[/each]') . '</w:tbl>', "Name|Price|\nPen|1|\nInk|2|"],
			'if in a row of each' => ['<w:tbl>' . self::row('[each i in items][if {{i.price}} > 1]{{i.name}}', '{{i.price}}[/if][/each]') . '</w:tbl>', 'Ink|2|'],
			'rows of tags' => ['<w:tbl>' . self::row('[each i in items]', '') . self::row('{{i.name}}', '{{i.price}}') . self::row('[/each]', '') . '</w:tbl>', "Pen|1|\nInk|2|"],
			'else in rows' => ['<w:tbl>' . self::row('[if {{contact.empty}}]') . self::row('A') . self::row('[else]') . self::row('B') . self::row('[/if]') . '</w:tbl>', 'B|'],
			'block around a table' => [self::p('[if {{contact.empty}}]') . '<w:tbl>' . self::row('A') . '</w:tbl>' . self::p('[/if]') . self::p('B'), 'B'],
			'control' => ['<w:sdt><w:sdtPr/><w:sdtContent>' . self::p('[if {{contact.empty}}]') . '</w:sdtContent></w:sdt>' . self::p('A') . self::p('[/if]') . self::p('B'), 'B'],
		];
	}

	#[DataProvider('wordTemplates')]
	public function testWord(string $body, string $expected): void
	{
		$this->assertSame($expected, self::text(self::word($body)));
	}

	public function testValuesKeepTheirLinesAndFormatting(): void
	{
		$xml = self::word(self::p('{{contact', '.lines}}'));
		$this->assertStringContainsString('<w:rPr><w:b/></w:rPr><w:t xml:space="preserve">One</w:t><w:br/><w:t xml:space="preserve">Two</w:t><w:tab/><w:t xml:space="preserve">three</w:t>', $xml);
	}

	public function testACellAlwaysHasAParagraph(): void
	{
		$cell = fn(string $content) => '<w:tbl><w:tr><w:tc><w:tcPr/>' . $content . '</w:tc></w:tr></w:tbl>';
		$xml = self::word($cell(self::p('[if {{contact.empty}}]') . self::p('A') . self::p('[/if]')));
		$this->assertStringContainsString('<w:tcPr/><w:p/></w:tc>', $xml);
	}

	public function testATableWithoutRowsIsRemoved(): void
	{
		$xml = self::word('<w:tbl><w:tblPr/>' . self::row('[each i in none]{{i.name}}[/each]', '') . '</w:tbl>' . self::p('end'));
		// the block is in one cell, so the row stays
		$this->assertStringContainsString('<w:tbl>', $xml);
		$xml = self::word('<w:tbl><w:tblPr/>' . self::row('[each i in none]{{i.name}}', '[/each]') . '</w:tbl>' . self::p('end'));
		$this->assertStringNotContainsString('<w:tbl>', $xml);
	}

	public function testTheEndOfASectionStays(): void
	{
		$xml = self::word(self::p('[if {{contact.first}}]') . self::p('A') . '<w:p><w:pPr><w:sectPr/></w:pPr><w:r><w:t>[/if]</w:t></w:r></w:p>');
		$this->assertSame(1, substr_count($xml, '<w:sectPr/>'));
	}

	public static function openDocuments(): array
	{
		return [
			'spans' => ['<text:p>Dear <text:span>{{con</text:span>tact.first}}!</text:p>', 'Dear John!'],
			'if from a span' => ['<text:p>a<text:span>b[if {{contact.empty}}]c</text:span>d[/if]e</text:p>', 'abe'],
			'spaces in a tag' => ['<text:p>[if<text:s/>{{contact.first}}]yes[/if]</text:p>', 'yes'],
			'list' => ['<text:list><text:list-item><text:p>[each i in items]</text:p></text:list-item><text:list-item><text:p>{{i.name}}</text:p></text:list-item><text:list-item><text:p>[/each]</text:p></text:list-item></text:list>', "Pen\nInk"],
			'row' => ['<table:table><table:table-row><table:table-cell><text:p>[each i in items]{{i.name}}</text:p></table:table-cell><table:table-cell><text:p>{{i.price}}[/each]</text:p></table:table-cell></table:table-row></table:table>', "Pen|1|\nInk|2|"],
			'gotpl' => ['<text:p>&lt;gotpl if="contact:empty"&gt;x&lt;/gotpl&gt;{contact:first}</text:p>', 'John'],
		];
	}

	#[DataProvider('openDocuments')]
	public function testOpenDocument(string $body, string $expected): void
	{
		$this->assertSame($expected, self::text(self::odf($body)));
	}

	public function testOpenDocumentLines(): void
	{
		$this->assertSame('<text:p>One<text:line-break/>Two<text:tab/>three</text:p>', self::odf('<text:p>{{contact.lines}}</text:p>'));
		$template = new TemplateXml('<office:document-content ' . self::ODF . '/>');
		$this->assertSame('a <text:s text:c="2"/>b', $template->encode('a   b'));
	}

	public static function mistakes(): array
	{
		return [
			'no end' => [self::p('[if {{contact.first}}]a'), '[if {{contact.first}}]'],
			'no start' => [self::p('a[/each]'), '[/each]'],
			'crossed' => [self::p('[if {{contact.first}}][each i in items]a[/if][/each]'), '[each i in items]'],
			'else without if' => [self::p('a[else]b'), '[else]'],
			'from a table to the text' => ['<w:tbl>' . self::row('[if {{contact.first}}]a', 'b') . '</w:tbl>' . self::p('[/if]'), '[if {{contact.first}}]'],
			'else in another cell' => ['<w:tbl>' . self::row('[if {{contact.first}}]a', '[else]b[/if]') . '</w:tbl>', '[else]'],
		];
	}

	#[DataProvider('mistakes')]
	public function testMistakesNameTheTag(string $body, string $tag): void
	{
		try {
			self::word($body);
			$this->fail('No error');
		} catch (UserMessage $e) {
			$this->assertStringContainsString($tag, $e->getMessage());
		}
	}

	public function testEntitiesAreRefused(): void
	{
		$this->expectException(UserMessage::class);
		new TemplateXml('<!DOCTYPE w [<!ENTITY a SYSTEM "file:///etc/passwd">]><w:document ' . self::W . '>&a;</w:document>');
	}
}
