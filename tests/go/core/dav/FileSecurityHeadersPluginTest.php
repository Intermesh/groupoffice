<?php

namespace go\core\dav;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Browser\Plugin as BrowserPlugin;
use Sabre\DAV\Server;
use Sabre\DAV\SimpleCollection;
use Sabre\DAV\SimpleFile;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;

/**
 * A file that a browser opens from a WebDAV URL is a page of GroupOffice, so a script in it must not run.
 */
class FileSecurityHeadersPluginTest extends TestCase
{
	private function request(string $method, string $path, bool $withPlugin = true): Response
	{
		$server = new Server(new SimpleCollection('root', [
			new SimpleFile('evil.html', '<script>alert(1)</script>', 'text/html'),
			new SimpleFile('evil.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml'),
			new SimpleFile('unknown', '<script>alert(1)</script>'),
			new SimpleFile('doc.pdf', '%PDF-1.4', 'application/pdf'),
		]));
		$server->setBaseUri('/');
		$server->addPlugin(new BrowserPlugin());
		if ($withPlugin) {
			$server->addPlugin(new FileSecurityHeadersPlugin());
		}

		$response = new Response();
		$server->invokeMethod(new Request($method, $path), $response, false);

		return $response;
	}

	public static function scriptFiles(): array
	{
		return [
			'HTML' => ['GET', '/evil.html'],
			'SVG' => ['GET', '/evil.svg'],
			'no content type' => ['GET', '/unknown'],
			'HEAD' => ['HEAD', '/evil.html'],
		];
	}

	#[DataProvider('scriptFiles')]
	public function testFileIsSandboxed(string $method, string $path): void
	{
		$response = $this->request($method, $path);

		$this->assertSame(200, $response->getStatus());
		$this->assertSame('sandbox', $response->getHeader('Content-Security-Policy'));
		$this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
	}

	public function testFileIsNotSandboxedWithoutThePlugin(): void
	{
		$response = $this->request('GET', '/evil.html', false);

		$this->assertSame('text/html', $response->getHeader('Content-Type'));
		$this->assertNull($response->getHeader('Content-Security-Policy'), 'SabreDAV sandboxes files itself now: is the plugin still needed?');
	}

	public function testPdfIsNotSandboxed(): void
	{
		// The PDF viewer of the browser doesn't work in a sandbox
		$response = $this->request('GET', '/doc.pdf');

		$this->assertNull($response->getHeader('Content-Security-Policy'));
		$this->assertSame('nosniff', $response->getHeader('X-Content-Type-Options'));
	}

	public function testFolderPageKeepsItsOwnPolicy(): void
	{
		$response = $this->request('GET', '/');

		$this->assertStringContainsString("default-src 'none'", $response->getHeader('Content-Security-Policy'));
	}
}
