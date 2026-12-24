<?php

namespace go\modules\business\filesearch\service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SearchTermsTest extends TestCase
{
	public static function expressions(): array
	{
		return [
			['contract jansen', '+contract* +jansen*'],
			['"to be built" office', '+"to be built" +office*'],
			['jansen-pietersen', '+"jansen pietersen"'],
			['info@example.com', '+"info example com"'],
			// short words aren't in the index
			['EU contract', '+contract*'],
			['EU', null],
			['', null],
			['""', null],
			// no operators of the database
			['+-><()~*@', null],
			['-contract* (jansen) >office', '+contract* +jansen* +office*'],
			['"unclosed quote', '+unclosed* +quote*'],
		];
	}

	#[DataProvider('expressions')]
	public function testBooleanMode(string $text, ?string $expression): void
	{
		$this->assertSame($expression, (new SearchTerms($text))->toBooleanMode());
	}

	public function testHighlightEscapesTheText(): void
	{
		$terms = new SearchTerms('zurich "a b"');
		$this->assertSame('&lt;b&gt;<mark>Zürich</mark>&lt;/b&gt; &amp; <mark>A, b</mark> bc a bc',
			$terms->highlight('<b>Zürich</b> & A, b bc a bc'));
		$this->assertSame('&lt;script&gt;', (new SearchTerms(''))->highlight('<script>'));
	}

	public function testAWordMatchesItsStartOnly(): void
	{
		$this->assertSame('<mark>contract</mark>en subcontract', (new SearchTerms('contract'))->highlight('contracten subcontract'));
	}

	public function testSnippet(): void
	{
		$text = str_repeat("lorem\n ipsum é ", 100) . 'the Needle here ' . str_repeat('dolor ', 100);
		$snippet = (new SearchTerms('needle'))->snippet($text, 60);
		$this->assertStringContainsString('the <mark>Needle</mark> here', $snippet);
		$this->assertStringStartsWith('… ', $snippet);
		$this->assertStringEndsWith(' …', $snippet);
		$this->assertLessThan(100, mb_strlen($snippet));
		$this->assertNull((new SearchTerms('other'))->snippet($text));
	}
}
