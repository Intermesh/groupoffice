<?php

namespace go\modules\community\files\dav;

use go\core\model\User;
use go\modules\community\files\model\FileNodeTestCase;
use Sabre\DAV\Exception;
use Sabre\HTTP\Request;
use Sabre\HTTP\Response;
use Sabre\HTTP\ResponseInterface;
use Sabre\HTTP\Sapi;

require_once __DIR__ . '/../model/FileNodeTestCase.php';

/**
 * Sends requests to the WebDAV server of the files module as a user, in the same process
 *
 * The folder of the test is at the top level, so everyone but the stranger has it in "Shared".
 */
abstract class DavTestCase extends FileNodeTestCase
{
	/**
	 * @param string $path The decoded path below the root
	 * @return array{status: int, headers: array<string, string>, body: string}
	 */
	protected function dav(int $userId, string $method, string $path, array $headers = [], string $body = ''): array
	{
		self::actAs($userId);
		try {
			$server = ServerFactory::create('/webdav/');
			$url = '/webdav/' . implode('/', array_map('rawurlencode', explode('/', $path)));
			$server->httpRequest = new Request($method, $url, $headers, $body);
			$server->httpRequest->setBaseUrl('/webdav/');
			$server->httpResponse = new Response();
			// Sabre sends a response like "304 Not Modified" by itself, which can't be done in a test
			$server->sapi = new class extends Sapi {
				public static function sendResponse(ResponseInterface $response): void
				{
				}
			};
			try {
				$server->invokeMethod($server->httpRequest, $server->httpResponse, false);
			} catch (Exception $e) {
				return ['status' => $e->getHTTPCode(), 'headers' => [], 'body' => $e->getMessage()];
			}
			$response = $server->httpResponse;
			$body = $response->getBodyAsStream();
			return [
				'status' => (int) $response->getStatus(),
				'headers' => array_map(fn($values) => implode(', ', $values), array_change_key_case($response->getHeaders())),
				// like the server, which sends only the range
				'body' => (string) stream_get_contents($body, $response->hasHeader('Content-Length') ? (int) $response->getHeader('Content-Length') : -1)
			];
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	/**
	 * The names in a folder, in order
	 *
	 * @return string[]
	 */
	protected function listing(int $userId, string $path): array
	{
		$response = $this->dav($userId, 'PROPFIND', $path, ['Depth' => '1']);
		$this->assertSame(207, $response['status'], $response['body']);

		$xml = new \SimpleXMLElement($response['body']);
		$names = array_map(fn($href) => rawurldecode(basename(rtrim((string) $href, '/'))), $xml->xpath('//*[local-name()="href"]'));
		// the first is the folder itself
		return array_slice($names, 1);
	}

	/** The path of the test folder in WebDAV */
	protected function shared(string $path = ''): string
	{
		return SharedDirectory::NAME . '/' . $this->root->name . ($path === '' ? '' : '/' . $path);
	}
}
