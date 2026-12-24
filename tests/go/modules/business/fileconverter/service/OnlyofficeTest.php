<?php
namespace go\modules\business\fileconverter\service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The conversion service answers with the URL of the converted file, which GroupOffice downloads. Only a URL on the
 * configured service may be downloaded, never a local file or a page of another server.
 */
class OnlyofficeTest extends TestCase
{
	private const SERVICE = 'https://docs.example.com/ConvertService.ashx';

	private static function answer(string $url): string
	{
		return '<?xml version="1.0" encoding="utf-8"?><FileResult><FileUrl>' . htmlspecialchars($url, ENT_XML1) . '</FileUrl><Percent>100</Percent><EndConvert>True</EndConvert></FileResult>';
	}

	public function testUrlOnServiceIsAccepted(): void
	{
		$url = 'https://docs.example.com/cache/files/key/output.pdf?md5=abc&expires=1';

		$this->assertSame($url, Onlyoffice::findFileUrl(self::answer($url), self::SERVICE));
		$this->assertSame($url, Onlyoffice::findFileUrl(self::answer($url), 'https://docs.example.com:443/'));
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function refused(): array
	{
		return [
			'local file' => [self::answer('file:///etc/passwd')],
			'config file' => [self::answer('/etc/groupoffice/config.php')],
			'php filter' => [self::answer('php://filter/read=convert.base64-encode/resource=/etc/passwd')],
			'cloud metadata' => [self::answer('http://169.254.169.254/latest/meta-data/')],
			'localhost' => [self::answer('http://localhost/server-status')],
			'other host' => [self::answer('https://evil.example.org/output.pdf')],
			'look-alike host' => [self::answer('https://docs.example.com.evil.example.org/output.pdf')],
			'user in URL' => [self::answer('https://docs.example.com@evil.example.org/output.pdf')],
			'other scheme' => [self::answer('http://docs.example.com/output.pdf')],
			'other port' => [self::answer('https://docs.example.com:8443/output.pdf')],
			'gopher' => [self::answer('gopher://docs.example.com/_x')],
			'no URL' => ['<FileResult><Error>-4</Error></FileResult>'],
			'no XML' => ['not xml'],
			'entity with local file' => ['<?xml version="1.0"?><!DOCTYPE r [<!ENTITY x SYSTEM "file:///etc/passwd">]><FileResult><FileUrl>https://docs.example.com/&x;</FileUrl></FileResult>'],
		];
	}

	#[DataProvider('refused')]
	public function testOtherUrlIsRefused(string $body): void
	{
		try {
			$url = Onlyoffice::findFileUrl($body, self::SERVICE);
		} catch (\Exception $e) {
			$this->assertStringStartsWith('Could not convert file', $e->getMessage());
			return;
		}

		// An entity may be kept as text, but never be replaced with the content of a file
		$this->assertStringNotContainsString('root:', $url);
		$this->assertStringStartsWith('https://docs.example.com/', $url);
		$this->assertSame('entity with local file', $this->dataName());
	}
}
