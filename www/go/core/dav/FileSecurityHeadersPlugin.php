<?php

namespace go\core\dav;

use go\core\http\Response;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Sends the security headers of a file download with files that are fetched through WebDAV.
 *
 * A browser shows a file from a WebDAV URL as a page of GroupOffice. Without these headers a script in an HTML or SVG
 * file of a user runs with the session of the one who opens the link. The link may even hold the user name and
 * password of the owner of the file, so the file doesn't need to be shared. WebDAV clients ignore the headers.
 */
class FileSecurityHeadersPlugin extends ServerPlugin
{
	/**
	 * @inheritDoc
	 */
	public function initialize(Server $server): void
	{
		$server->on('afterMethod:GET', [$this, 'addHeaders']);
		$server->on('afterMethod:HEAD', [$this, 'addHeaders']);
	}

	/**
	 * @inheritDoc
	 */
	public function getPluginName(): string
	{
		return 'go-file-security-headers';
	}

	/**
	 * Add the headers to the response, unless it has its own, like the pages of the browser plugin of SabreDAV.
	 *
	 * @param RequestInterface $request
	 * @param ResponseInterface $response
	 */
	public function addHeaders(RequestInterface $request, ResponseInterface $response): void
	{
		foreach (Response::fileSecurityHeaders($response->getHeader('Content-Type'), true) as $name => $value) {
			if (!$response->hasHeader($name)) {
				$response->setHeader($name, $value);
			}
		}
	}
}
