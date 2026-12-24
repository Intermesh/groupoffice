<?php

namespace go\modules\legacy\files;

use go\core\http\Response;
use GO\Files\Controller\FileController;
use PHPUnit\Framework\TestCase;

/**
 * files/file/download is a guest action and its errors can hold the path from the request. A link to it with markup
 * in the path may not show that markup as a page.
 */
class DownloadErrorTest extends TestCase
{
	public function testErrorIsPlainText(): void
	{
		$controller = new FileController();
		$method = new \ReflectionMethod($controller, 'actionDownload');
		$method->setAccessible(true);

		ob_start();
		try {
			$method->invoke($controller, ['path' => 'nofolder<img src=x onerror=alert(1)>/file.txt']);
		} catch (\ErrorException $e) {
			// the HTTP status can't be sent in a test, the headers are set before it
			$this->assertStringContainsString('headers already sent', $e->getMessage());
		} finally {
			ob_end_clean();
		}

		try {
			$this->assertStringStartsWith('text/plain', implode(',', (array) Response::get()->getHeader('Content-Type')));
			$this->assertSame('nosniff', implode(',', (array) Response::get()->getHeader('X-Content-Type-Options')));
		} finally {
			// the response is shared with the other tests
			Response::get()->removeHeader('Content-Type');
			Response::get()->removeHeader('X-Content-Type-Options');
		}
	}
}
