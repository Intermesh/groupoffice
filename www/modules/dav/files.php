<?php
/**
 * WebDAV access to the files module, see go/modules/community/files/dav
 *
 * Web servers have an alias for it, so it stays at this address:
 * Alias /webdav /path/to/modules/dav/files.php
 */

use go\core\dav\auth\BasicBackend;
use go\core\model\Module;
use go\modules\community\files\dav\ServerFactory;
use Sabre\DAV\Auth\Plugin as AuthPlugin;

define("GO_NO_SESSION", true);

require('../../GO.php');

if (!\GO::modules()->isInstalled('dav') || !Module::isInstalled('community', 'files')) {
	$msg = 'DAV module not installed. Install it at Start menu -> Apps.';

	trigger_error($msg, E_USER_WARNING);

	exit($msg);
}

go()->getDebugger()->setRequestId("WebDAV " . ($_SERVER['REQUEST_METHOD'] ?? ""));

$server = ServerFactory::create(strpos($_SERVER['REQUEST_URI'], 'files.php') ? \GO::config()->host . 'modules/dav/files.php/' : '/webdav/');
// it also checks that the user may use the dav module
$server->addPlugin(new AuthPlugin(new BasicBackend()));

$server->start();
