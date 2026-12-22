<?php

namespace go\modules\community\files\dav;

use go\core\http\Response;
use go\modules\community\files\http\NodeContent;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Makes a download through WebDAV the same as one in the files module: it fires the download event, which can refuse
 * it, and it's in the history. A browser never runs what's in the file.
 */
class DownloadPlugin extends ServerPlugin
{
	private Server $server;

	public function initialize(Server $server): void
	{
		$this->server = $server;
		// before the core plugin of Sabre sends the content
		$server->on('method:GET', [$this, 'onGet'], 50);
	}

	public function getPluginName(): string
	{
		return 'groupoffice-files-download';
	}

	/**
	 * @throws Forbidden When a listener refuses the download
	 */
	public function onGet(RequestInterface $request, ResponseInterface $response): void
	{
		try {
			$file = $this->server->tree->getNodeForPath($request->getPath());
		} catch (NotFound) {
			return;
		}
		if (!$file instanceof File) {
			return;
		}

		// Sabre handles a HEAD request as a GET request without content
		$method = $request->getHeader('X-Sabre-Original-Method') === 'HEAD' ? 'HEAD' : 'GET';
		if (!NodeContent::beforeDownload($file->getNode(), $method, $request->getHeader('Range'))) {
			throw new Forbidden();
		}

		// The address has the origin of GroupOffice
		$response->setHeader('Content-Disposition', Response::contentDisposition(
			Response::isSafeInlineContentType($file->getContentType()) ? 'inline' : 'attachment', $file->getNode()->name));
		$response->setHeader('X-Content-Type-Options', 'nosniff');
	}
}
