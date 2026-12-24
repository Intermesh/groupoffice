<?php
namespace go\modules\community\autoconfig;

use PHPUnit\Framework\TestCase;

/**
 * autodiscover.php answers without a login and puts the e-mail address from the request in its XML. A browser reads
 * XML with markup in it as a page, so every value must be escaped.
 */
class AutodiscoverTest extends TestCase
{
	public function testAllOutputIsEscaped(): void
	{
		$source = file_get_contents(go()->getEnvironment()->getInstallFolder()->getPath() . '/go/modules/community/autoconfig/autodiscover.php');

		preg_match_all('/<\?=(.*?)\?>/s', $source, $matches);

		$this->assertNotEmpty($matches[1]);
		foreach ($matches[1] as $expression) {
			$this->assertMatchesRegularExpression('/^\s*\$xml\(.*\);?\s*$/s', $expression, "Output without escaping: " . $expression);
		}
		$this->assertStringNotContainsString('echo', $source);
	}

	public function testEscaping(): void
	{
		// the same function as in autodiscover.php
		$source = file_get_contents(go()->getEnvironment()->getInstallFolder()->getPath() . '/go/modules/community/autoconfig/autodiscover.php');
		$this->assertStringContainsString("htmlspecialchars((string) \$value, ENT_XML1 | ENT_QUOTES, 'UTF-8')", $source);

		$this->assertSame(
			'&lt;script xmlns=&quot;http://www.w3.org/1999/xhtml&quot;&gt;alert(1)&lt;/script&gt;',
			htmlspecialchars('<script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script>', ENT_XML1 | ENT_QUOTES, 'UTF-8')
		);
	}
}
