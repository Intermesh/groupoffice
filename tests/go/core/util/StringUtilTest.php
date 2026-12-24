<?php

namespace go\core;

use GO\Base\Model\Module;
use go\core\model\User;
use go\core\util\ClassFinder;
use go\core\util\StringUtil;

class StringUtilTest extends \PHPUnit\Framework\TestCase {
	public function testCyrillicSearch() {
		$str = "Гугъл гъл";

		$words = StringUtil::splitTextKeywords($str);

		$this->assertEquals(2 ,count($words));

		$this->assertEquals(mb_strtolower("Гугъл") ,$words[0]);

		$this->assertEquals(mb_strtolower("гъл") ,$words[1]);
	}

	/**
	 * Words joined with an underscore, like in file names, must be found on each part (#38385)
	 */
	public function testSplitTextKeywordsOnUnderscore() {
		$words = StringUtil::splitTextKeywords("CV_Daria_Sikorska_PITERSON sp. z o.o.pdf");

		$this->assertContains("cv_daria_sikorska_piterson", $words);
		$this->assertContains("daria", $words);
		$this->assertContains("sikorska", $words);
		$this->assertContains("piterson", $words);

		$words = StringUtil::splitTextKeywords("Zeta-Jones");
		$this->assertContains("zeta", $words);
		$this->assertContains("jones", $words);

		// When searching the query is not split
		$this->assertSame(["daria_sikorska"], array_values(StringUtil::splitTextKeywords("Daria_Sikorska", false)));
	}

	public function testXSS() {

		$xss[] = '<script>alert("XSS");</script>';
		$xss[] = '<script>alert(\'XSS\');</script>';
		$xss[] = '<script>alert(\'XSS\')</script>';
		$xss[] = '<<script>alert("XSS");//<</script>';
		$xss[] = '<sCripT>alert("XSS")</scRipt>';
		$xss[] = '<scr<script>ipt>alert(\'XSS\')</script>';
		$xss[] = '<sCripT>alert(\'XSS\')</scRipt>';
		$xss[] = '<img src="/" onerror="alert(\'XSS\')"/>';
		$xss[] = '<img src=x onMouseOver=alert(\'XSS\')>';
		$xss[] = '<svg/onload=eval("ale"+"rt")(`XSS${alert`XSS`}`)>';
		$xss[] = '<img src=\'nevermind\' onerror="alert(\'XSS\');" />';
		$xss[] = '<< script>alert("XSS");//<</ script>';
		$xss[] = '<svg/onload=alert(\'XSS\')>';
		$xss[] = 'div.innerHTML = \'<script deferred>alert("XSS");</script>\';';
		$xss[] = '<img src="aaa" onerror=alert(\'xxs\')>';
		$xss[] = '<body onload="alert(\'XSS\')">';


		foreach($xss as $x) {
			$result = StringUtil::detectXSS($x);
			$this->assertEquals(true, $result);
		}

		$false[] = '<img alt="Download on the App Store" height="40" src="">';

		foreach($false as $x) {
			$result = StringUtil::detectXSS($x);
			$this->assertEquals(false, $result);
		}
	}

	public static function hexEntityProvider(): array
	{
		return [
			'too large for an integer' => ['<p>&#xFFFFFFFFFFFFFFFFFFFF;</p>', false],
			'too large escape sequence #1669' => ['<p>\x1234567890abcdef123456</p>', false],
			'above the last code point' => ['<p>&#x110000;</p>', false],
			'surrogate' => ['<p>&#xD800;</p>', false],
			'euro sign' => ['<p>&#x20AC;</p>', false],
			'script after too large entity' => ['&#xFFFFFFFFFFFFFFFFFFFF;<script>alert(1)</script>', true],
			'encoded javascript url' => ['&#x6a;avascript:alert(1)', true],
			'encoded javascript url after too large entity' => ['&#xFFFFFFFFFFFFFFFFFFFF; &#x6a;avascript:alert(1)', true],
			'encoded javascript url after euro sign' => ['&#x20AC; &#x6a;avascript:alert(1)', true],
		];
	}

	/**
	 * Hexadecimal entities that are invalid or not ASCII must not cause an error or hide what follows them.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('hexEntityProvider')]
	public function testDetectXSSDecodesHexEntities(string $html, bool $expected)
	{
		$this->assertSame($expected, StringUtil::detectXSS($html), $html);
	}

	/**
	 * detectXSS() with style skips the style block that Group-Office adds to the start of a mail. A copy of its opening
	 * tag in the content must not hide what follows it.
	 */
	public function testDetectXSSWithStyleOnlySkipsExtractedStyle()
	{
		$extracted = '<style id="groupoffice-extracted-style">p{color:red}</style>';

		$this->assertFalse(StringUtil::detectXSS($extracted . '<p>Hello</p>', true));
		$this->assertTrue(StringUtil::detectXSS($extracted . '<p>Hello</p><script>alert(1)</script><style id="groupoffice-extracted-style"></style>', true));
		$this->assertTrue(StringUtil::detectXSS('<p>Hello</p><style id="groupoffice-extracted-style"></style><script>alert(1)</script><style>p{}</style>', true));
		$this->assertTrue(StringUtil::detectXSS($extracted . '<style>p{}</style>', true));
	}

	/**
	 * HTML that runs scripts. Some of these fooled the regular expressions of sanitizeHtml(), filterXSS() and detectXSS().
	 */
	public static function activeHtmlProvider(): array
	{
		return [
			'slash before handler' => ['<svg/onload=alert(1)>'],
			'slash before handler on img' => ['<img/src=x/onerror=alert(1)>'],
			'greater than in double quoted value' => ['<img alt=">" onerror=alert(1) src=x>'],
			'greater than in single quoted value' => ["<img src=x alt='>'onerror=alert(1)>"],
			'handler right after quote' => ['<a href="x"onclick="alert(1)">x</a>'],
			'uppercase handler' => ['<IMG SRC=x ONERROR=alert(1)>'],
			'handler with newline' => ["<img src=x\nonerror=alert(1)>"],
			'spaces before equals sign' => ['<img src=x onerror  =alert(1)>'],
			'script element' => ['<p>a</p><script>alert(1)</script>'],
			'javascript url' => ['<a href="javascript:alert(1)">x</a>'],
			'javascript url with tab' => ["<a href=\"java\tscript:alert(1)\">x</a>"],
			'javascript url with entities' => ['<a href="&#106;avascript:alert(1)">x</a>'],
			'data html url' => ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>'],
			'iframe' => ['<iframe src="https://example.com"></iframe>'],
			'object' => ['<object data="x.swf"></object>'],
			'math' => ['<math><mtext><img src=x onerror=alert(1)></mtext></math>'],
			'css expression' => ['<div style="width: expression(alert(1))">x</div>'],
			'formaction' => ['<button formaction="javascript:alert(1)">x</button>'],
			'nested in table' => ['<table><tr><td><img src=x onerror=alert(1)></td></tr></table>'],
			'greater than in value after other attributes' => ['<p>x</p><img src="x" title="a>b" onerror="alert(1)">'],
			'comment ended with --!>' => ['<!-- --!><img alt=">" onerror=alert(1) src=x> -->'],
			'after stray end tag' => ['</div><img alt=">" onerror=alert(1) src=x>'],
			'ExtJS tooltip' => ['<div ext:qtip="&lt;img src=x onerror=alert(1)&gt;">hover</div>'],
			'ExtJS tooltip title' => ['<span EXT:QTITLE="&lt;img src=x onerror=alert(1)&gt;" ext:qtip="x">hover</span>'],
			'ExtJS tooltip after stray end tag' => ['</div><p ext:qtip="&lt;img src=x onerror=alert(1)&gt;">hover</p>'],
			'svg after stray end tag' => ['</div><svg><a xlink:href="&#106;avascript:alert(1)"><text>x</text></a></svg>'],
			'after text and stray end tags' => ['<p>a</p></div></div><p>b</p><img alt=">" onerror=alert(1) src=x>'],
			'after stray end tag and end of document' => ['</div></body></html><img alt=">" onerror=alert(1) src=x>'],
			'after copy of the wrapper element' => ['</div><div id="go-active-content-root">x</div><img alt=">" onerror=alert(1) src=x>'],
			'tag split by conditional markers' => ['<scr<![endif]>ipt>alert(1)</scr<![if !x]>ipt><img src=x <![endif]>onerror=alert(1)>'],
		];
	}

	/**
	 * Check that the HTML has nothing left that can run a script, like the browser would see it
	 */
	private function assertNoActiveContent(string $html): void
	{
		$doc = new \DOMDocument();
		libxml_use_internal_errors(true);
		$doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
		libxml_clear_errors();

		$xpath = new \DOMXPath($doc);
		foreach ($xpath->query('//*') as $element) {
			$this->assertNotContains(strtolower($element->nodeName), ['script', 'iframe', 'object', 'embed', 'svg', 'math'], $html);
			foreach ($element->attributes as $attribute) {
				$name = strtolower($attribute->nodeName);
				$value = strtolower(preg_replace('/[\x00-\x20]+/', '', $attribute->value));
				$this->assertStringStartsNotWith('on', $name, "Event handler left in: " . $html);
				$this->assertNotSame('formaction', $name, $html);
				$this->assertStringStartsNotWith('ext:', $name, "ExtJS attribute left in: " . $html);
				$this->assertStringNotContainsString('javascript:', $value, $html);
				$this->assertStringNotContainsString('expression(', $value, $html);
				$this->assertStringStartsNotWith('data:text', $value, $html);
			}
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('activeHtmlProvider')]
	public function testSanitizeHtmlRemovesActiveContent(string $html)
	{
		$this->assertNoActiveContent(StringUtil::sanitizeHtml($html));
		$this->assertNoActiveContent(StringUtil::sanitizeHtml($html, false));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('activeHtmlProvider')]
	public function testFilterXSSRemovesActiveContent(string $html)
	{
		$this->assertNoActiveContent(\GO\Base\Util\StringHelper::filterXSS($html));
	}

	/**
	 * detectXSS() guards HTML custom fields, notes and comments, where nothing is sanitized after it. The regular
	 * expressions can't see an event handler after a ">" in a quoted attribute value.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('activeHtmlProvider')]
	public function testDetectXSSFindsActiveContent(string $html)
	{
		$this->assertTrue(StringUtil::detectXSS($html), $html);
	}

	public static function safeHtmlProvider(): array
	{
		return [
			'paragraph' => ['<p>Hello <b>world</b></p>'],
			'link' => ['<a href="https://www.group-office.com" target="_blank">GroupOffice</a>'],
			'mailto' => ['<a href="mailto:info@example.com">Mail</a>'],
			'inline image' => ['<img src="data:image/png;base64,iVBORw0KGgo=" alt="x">'],
			'greater than in value' => ['<span title="a > b">compare</span>'],
			'table' => ['<table style="width:100%"><tr><td>1</td><td>2</td></tr></table>'],
			'list' => ['<ul><li>one</li><li>two</li></ul>'],
			'comment' => ['<!-- from Word --><p>text</p>'],
			'stray end tag' => ['<p>one</p></div><p>two</p>'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('safeHtmlProvider')]
	public function testDetectXSSAllowsSafeHtml(string $html)
	{
		$this->assertFalse(StringUtil::detectXSS($html), $html);
		$this->assertFalse(StringUtil::containsActiveContent($html), $html);
	}

	/**
	 * Mail style that tries to end the <style> element that sanitizeHtml() adds with the extracted style, so that the
	 * HTML after it is not sanitized.
	 */
	public static function styleBreakoutProvider(): array
	{
		$img = '<img alt=">" src=x onerror=alert(1)>';
		return [
			'end tag with attribute' => ['<style>a{color:red}</style x>' . $img . '</style><p>hi</p>'],
			'end tag with slash' => ['<style>a{color:red}</style/>' . $img . '</style><p>hi</p>'],
			'uppercase end tag with space' => ['<STYLE>a{color:red}</STYLE >' . $img . '</STYLE><p>hi</p>'],
			'end tag with newline' => ["<style>a{color:red}</style\n>" . $img . '</style><p>hi</p>'],
			'end tag with newline and attribute' => ["<style>a{color:red}</style\nx=\"1\">" . $img . '</style><p>hi</p>'],
			'end tag with tab' => ["<style>a{color:red}</style\tx>" . $img . '</style><p>hi</p>'],
			'end tag in css string' => ['<style>a{content:"</style>' . $img . '"}</style><p>hi</p>'],
			'end tag with attribute in css string' => ['<style>a{content:"</style x>' . $img . '"}</style><p>hi</p>'],
			'end tag in comment' => ['<style><!-- a{color:red} </style x>' . $img . ' --></style><p>hi</p>'],
			'end tag in body style' => ['<html><body style="color:red</style>' . $img . '"><p>hi</p></body></html>'],
			'unclosed style' => ['<p>hi</p><style>a{color:red}</style x>' . $img],
		];
	}

	/**
	 * Check that no <style> element in the HTML can be ended early by the browser. The browser ends it at the first
	 * "</style" followed by white space, "/" or ">", so a style element must not contain any "<".
	 */
	private function assertStyleCannotBreakOut(string $html): void
	{
		preg_match_all('#<style[^>]*>(.*?)</style[\s/>]#is', $html, $matches);
		foreach ($matches[1] as $css) {
			$this->assertStringNotContainsString('<', $css, "Style can be ended early: " . $html);
		}
		// Everything after the style elements must be sanitized too
		$this->assertNoActiveContent(preg_replace('#<style[^>]*>.*?</style[^>]*>#is', '', $html));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('styleBreakoutProvider')]
	public function testSanitizeHtmlStyleCannotBreakOut(string $html)
	{
		$result = StringUtil::sanitizeHtml($html);
		$this->assertStyleCannotBreakOut($result);
		$this->assertNoActiveContent($result);

		$result = StringUtil::sanitizeHtml($html, false);
		$this->assertStyleCannotBreakOut($result);
		$this->assertNoActiveContent($result);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('styleBreakoutProvider')]
	public function testFilterXSSStyleCannotBreakOut(string $html)
	{
		$result = \GO\Base\Util\StringHelper::filterXSS($html);
		$this->assertStyleCannotBreakOut($result);
		$this->assertNoActiveContent($result);
	}

	/**
	 * Browsers read the content of textarea and title as text and end it at the first end tag, also inside an attribute
	 * value. libxml parses elements in it and writes an attribute value with the HTML 4 script macro "&{" without
	 * escaping "<" and ">".
	 */
	public static function rcdataBreakoutProvider(): array
	{
		return [
			'textarea with script macro' => ['<div>Hello</div><textarea><p title="&{</textarea><img src=x onerror  =alert(1)>}">x</p></textarea>'],
			'textarea with script macro later in value' => ['<textarea><p title="a &{</textarea><img src=x onerror=alert(1)>}">x</p></textarea>'],
			'uppercase textarea' => ['<TEXTAREA><p title="&{</TEXTAREA ><img src=x onerror=alert(1)>}">x</p></TEXTAREA>'],
			'title with script macro' => ['<title><p title="&{</title><img src=x onerror=alert(1)>}">x</p></title>'],
			'script macro in body' => ['<p title="&{</p><img src=x onerror=alert(1)>}">x</p>'],
		];
	}

	/**
	 * Check the HTML like the browser reads it: textarea and title end at the first end tag and everything after it
	 * must be sanitized.
	 */
	private function assertRcdataCannotBreakOut(string $html): void
	{
		$this->assertDoesNotMatchRegularExpression('#onerror#i', $html, "Event handler left in: " . $html);
		preg_match_all('#<(textarea|title)[^>]*>(.*?)</\1[\s/>]#is', $html, $matches);
		foreach ($matches[2] as $text) {
			$this->assertStringNotContainsString('<', $text, "Element can be ended early: " . $html);
		}
		$this->assertNoActiveContent(preg_replace('#<(textarea|title)[^>]*>.*?</\1[^>]*>#is', '', $html));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('rcdataBreakoutProvider')]
	public function testSanitizeHtmlRcdataCannotBreakOut(string $html)
	{
		$this->assertRcdataCannotBreakOut(StringUtil::sanitizeHtml($html));
		$this->assertRcdataCannotBreakOut(StringUtil::sanitizeHtml($html, false));
		$this->assertRcdataCannotBreakOut(\GO\Base\Util\StringHelper::filterXSS($html));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('rcdataBreakoutProvider')]
	public function testDetectXSSFindsRcdataBreakout(string $html)
	{
		$this->assertTrue(StringUtil::detectXSS($html), $html);
		$this->assertTrue(StringUtil::containsActiveContent($html), $html);
	}

	public function testSanitizeHtmlKeepsTextareaText()
	{
		$this->assertSame('<textarea>a &lt; b</textarea>', StringUtil::sanitizeHtml('<textarea>a &lt; b</textarea>'));
		$this->assertSame('<textarea>x</textarea>', StringUtil::sanitizeHtml('<textarea><b>x</b></textarea>'));
		$this->assertSame('<span title="a &{b}">x</span>', StringUtil::sanitizeHtml('<span title="a &{b}">x</span>'));
	}

	public function testSanitizeHtmlKeepsMailStyle()
	{
		$html = '<style><!-- p.MsoNormal, li { margin: 0; font-family: "Calibri", sans-serif; } a > b { color: #00f; }'
			. ' @media (max-width: 600px) { td { display: block; } } p::before { content: "<3"; } --></style>'
			. '<p class="MsoNormal">Hello</p>';

		$result = StringUtil::sanitizeHtml($html);

		$this->assertStringContainsString('font-family: "Calibri", sans-serif;', $result);
		$this->assertStringContainsString('a > b{ color: #00f;}', $result);
		$this->assertStringContainsString('@media (max-width: 600px)', $result);
		// "<" in a CSS string is escaped and still means "<"
		$this->assertStringContainsString('content: "\\3c 3";', $result);
		$this->assertStringContainsString('<p class="MsoNormal">Hello</p>', $result);
		$this->assertStyleCannotBreakOut($result);
	}

	/**
	 * Word and Outlook write "downlevel-revealed" conditional markers around list bullets. Browsers ignore them, but the
	 * HTML parser of libxml read them as text, so they were shown in the mail. #1641
	 */
	public function testSanitizeHtmlRemovesOfficeConditionalMarkers()
	{
		$html = '<p class="MsoListParagraph" style="mso-list:l0 level1 lfo2"><![if !supportLists]><span style="mso-list:Ignore">&middot;&nbsp;</span><![endif]><span>17.15 &ndash; 18.00 Uhr</span></p>'
			. '<p><![IF !VML]><img src="cid:image001.png" alt="logo"><![ENDIF]></p>'
			. '<!--[if gte mso 9]><xml><o:shapedefaults/></xml><![endif]--><p>After</p>';

		foreach ([StringUtil::sanitizeHtml($html), StringUtil::removeActiveContent($html)] as $result) {
			$this->assertStringNotContainsString('[if', strtolower(html_entity_decode($result)));
			$this->assertStringNotContainsString('endif', strtolower($result));
			$this->assertStringContainsString('<span style="mso-list:Ignore">', $result);
			$this->assertStringContainsString('17.15 – 18.00 Uhr', html_entity_decode($result, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			$this->assertStringContainsString('<img src="cid:image001.png" alt="logo">', $result);
			$this->assertStringContainsString('<p>After</p>', $result);
		}
	}

	/**
	 * A mail with one </div> too many lost everything after it
	 */
	public function testSanitizeHtmlKeepsContentAfterStrayEndTag()
	{
		$html = '<div>one</div></div><p>two</p></div><p>three</p>';

		foreach ([StringUtil::sanitizeHtml($html), StringUtil::removeActiveContent($html)] as $result) {
			$this->assertSame('<div>one</div><p>two</p><p>three</p>', $result);
		}
	}

	public function testSanitizeHtmlKeepsNormalMail()
	{
		$html = '<style>p { color: red; }</style><table width="100%"><tr><td style="color:#333">Hëllo wörld € ✓</td></tr></table>'
			. '<p><a href="https://example.com/?a=1&amp;b=2" target="_blank">Link</a> <a href="mailto:test@example.com">Mail</a></p>'
			. '<img src="cid:image001.png@01D" alt="logo" width="10"><img src="data:image/png;base64,iVBORw0KGgo=" alt="pixel">'
			. '<p online="1">Online</p>';

		$result = StringUtil::sanitizeHtml($html);

		$this->assertStringContainsString('Hëllo wörld € ✓', html_entity_decode($result, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
		$this->assertStringContainsString('href="https://example.com/?a=1&amp;b=2"', $result);
		$this->assertStringContainsString('href="mailto:test@example.com"', $result);
		$this->assertStringContainsString('src="cid:image001.png@01D"', $result);
		$this->assertStringContainsString('src="data:image/png;base64,iVBORw0KGgo="', $result);
		$this->assertStringContainsString('style="color:#333"', $result);
		$this->assertStringContainsString('<table width="100%">', $result);
		// The extracted mail style is kept
		$this->assertStringContainsString('groupoffice-extracted-style', $result);
		$this->assertNoActiveContent($result);
	}

	public static function csvValues(): array
	{
		return [
			'formula' => ['=1+1', "'=1+1"],
			'at' => ['@SUM(A1)', "'@SUM(A1)"],
			'plus formula' => ['+HYPERLINK("https://example.com")', "'+HYPERLINK(\"https://example.com\")"],
			'minus formula' => ['-2+3+cmd|\' /C calc\'!A0', "'-2+3+cmd|' /C calc'!A0"],
			'minus sum' => ['-1+1', "'-1+1"],
			'tab' => ["\t=1", "'\t=1"],
			'carriage return' => ["\r=1", "'\r=1"],
			'lone minus' => ['-', "'-"],
			'negative number' => ['-12.5', '-12.5'],
			'negative formatted number' => ['-1.234,56', '-1.234,56'],
			'negative swiss number' => ["-1'234.56", "-1'234.56"],
			'phone number' => ['+31 (0)20 1234567', '+31 (0)20 1234567'],
			'float' => [-12.5, -12.5],
			'int' => [-3, -3],
			'null' => [null, null],
			'text' => ['Hello = world', 'Hello = world'],
			'empty' => ['', ''],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('csvValues')]
	public function testEscapeCsvFormula(mixed $value, mixed $expected): void
	{
		$this->assertSame($expected, StringUtil::escapeCsvFormula($value));
		$this->assertSame($value, StringUtil::unescapeCsvFormula($expected), "Import must restore the value");
	}

	public function testUnescapeCsvFormulaKeepsOtherQuotes(): void
	{
		$this->assertSame("'quoted'", StringUtil::unescapeCsvFormula("'quoted'"));
		$this->assertSame("'-12", StringUtil::unescapeCsvFormula("'-12"));
	}

	public static function textToHtmlProvider(): array
	{
		return [
			'plain text' => ["Hello world", "Hello world"],
			'escapes html' => ['<b>bold</b> & "q"', '&lt;b&gt;bold&lt;/b&gt; &amp; &quot;q&quot;'],
			'url' => ["Visit https://example.com/a?b=1&c=2 now", 'Visit <a href="https://example.com/a?b=1&amp;c=2" target="_blank">https://example.com/a?b=1&amp;c=2</a> now'],
			'e-mail' => ["Mail info@example.com now", 'Mail <a href="mailto:info@example.com">info@example.com</a> now'],
			'e-mail in brackets' => ["Mail <info@example.com> now", 'Mail &lt;info@example.com&gt; now'],
			'e-mail at end' => ["info@example.com", '<a href="mailto:info@example.com">info@example.com</a>'],
			'e-mail followed by dot is not linked' => ["test@test.nl.", "test@test.nl."],
			'url with user' => ["http://user@example.com/path", '<a href="http://user@example.com/path" target="_blank">http://user@example.com/path</a>'],
			'spaces and new lines' => ["two  spaces\nline", "two&nbsp;&nbsp;spaces<br />\nline"],
			// The function used {lt}, {gt} and {quot} internally and turned them into markup when they were in the text
			'placeholders stay text' => ['{lt}img src=x onerror={quot}alert(1){quot}{gt}', '{lt}img src=x onerror={quot}alert(1){quot}{gt}'],
			'placeholders after url stay text' => ['https://example.com/?q={lt}b{gt}', '<a href="https://example.com/?q" target="_blank">https://example.com/?q</a>={lt}b{gt}'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('textToHtmlProvider')]
	public function testTextToHtml(string $text, string $expected): void
	{
		$this->assertSame($expected, StringUtil::textToHtml($text));
	}

	public function testTextToHtmlWithoutLinks(): void
	{
		$this->assertSame('https://example.com &lt;a@b.nl&gt;', StringUtil::textToHtml('https://example.com <a@b.nl>', false));
	}

	public function testLegacyTextToHtml(): void
	{
		$this->assertSame('', \GO\Base\Util\StringHelper::text_to_html(null));
		$this->assertSame('<a href="https://example.com" target="_blank" class="normal-link">https://example.com</a> &lt;img src=x&gt;', \GO\Base\Util\StringHelper::text_to_html('https://example.com <img src=x>'));
		$this->assertSame('{lt}img src=x onerror={quot}alert(1){quot}{gt}', \GO\Base\Util\StringHelper::text_to_html('{lt}img src=x onerror={quot}alert(1){quot}{gt}'));
	}
}
