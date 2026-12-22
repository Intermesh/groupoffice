<?php

namespace go\modules\community\files\dav;

use go\core\ErrorHandler;
use Sabre\DAV\Browser;
use Sabre\DAV\Exception\NotAuthenticated;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Server;

/**
 * Makes the WebDAV server of the files module
 */
class ServerFactory
{
	/**
	 * The server with the files of the current user. It doesn't authenticate: the caller adds a plugin for that.
	 *
	 * @param string $baseUri The path of the root, like "/webdav/"
	 */
	public static function create(string $baseUri): Server
	{
		$server = new Server(new RootDirectory());
		$server->setBaseUri($baseUri);
		$server->debugExceptions = go()->getDebugger()->enabled;
		$server->on('exception', function ($e) {
			if (!($e instanceof NotAuthenticated) && !($e instanceof NotFound)) {
				ErrorHandler::logException($e);
			}
		});

		$server->addPlugin(new DownloadPlugin());
		$server->addPlugin(new WritePlugin());
		$server->addPlugin(new LockPlugin());
		// Shows the folders in a browser. It can't change anything: another website could make the browser do that.
		$server->addPlugin(new Browser\Plugin(false));

		return $server;
	}
}
