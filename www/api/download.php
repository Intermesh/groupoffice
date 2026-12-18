<?php
/**
 * Download entry point
 * 
 * GET parameter "blob" is required. Typically a blob hash from the core_blob table.
 * 
 * You can also implement custom download methods in "Module.php" of your module.
 * Methods prefixed with "download" can be accessed. For example method 
 * go\modules\community\addressbook\Module::downloadVcard($contactId) 
 * can be accessed with: "download.php?blob=community/addressbook/vcard/1", or with "-" as divider in the characters
 * of a JMAP ID: "download.php?blob=community-addressbook-vcard-1". See {@see Blob::routeSegments()}.
 * 
 */
require("../vendor/autoload.php");

use go\core\App;
use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\jmap\Response;
use go\core\jmap\State;
use go\core\http\Request;

App::get();
if(Request::get()->getMethod() == 'OPTIONS') {
	Response::get()->output();
	exit();
}

if(!go()->setAuthState(new State())->getAuthState()->isAuthenticated()) {
	Response::get()->setStatus(401);
	Response::get()->output("Unauthorized.");
	exit();
}

if(!isset($_GET['blob'])) {
	Response::get()->setStatus(400);
	Response::get()->output("Bad request. Param 'blob' must be given.");
	exit();
}

try {

	$parts = Blob::routeSegments((string) $_GET['blob']);
	if ($parts === null) {
		// Not found also when the user may not read it, so the response doesn't tell whether the blob exists
		$blob = Blob::findReadable($_GET['blob']);
		if (!$blob) {

			Response::get()->setStatus(404);
			Response::get()->output("Not found");
			exit();
		}

		$inline = !empty($_GET['inline']);

		try {
			$ua_info = \donatj\UserAgent\parse_user_agent();
			if ($ua_info['browser'] == 'Safari' && substr(strtolower($blob->name), -5) == '.webm' && !strstr(Request::get()->getUri(), 'webm')) {
				//workaround webm bug in safari that needs a webm extension :(
				header("Location: " . str_replace('download.php?', 'download.php/' . rawurlencode($blob->name) . '?', Request::get()->getFullUrl()));
				exit();
			}
		}catch(\Exception $e) {
			//ignore
		}

		$blob->output($inline);
		exit();
	}

//Blob used for routing to a download method in the module file if we get here.

	$package = array_shift($parts);
	if ($package == "core") {
		$c = go();
		$method = "download" . array_shift($parts);
		$ctrlCls = App::class;
	} else {
		$module = array_shift($parts);
		$method = "download" . array_shift($parts);

		// package and module end up in a class name: allow identifiers only (no namespace separators)
		if (!preg_match('/^\w+$/', (string) $package) || !preg_match('/^\w+$/', (string) $module)) {
			Response::get()->setStatus(400);
			Response::get()->output("Bad request.");
			exit();
		}
		//left over are params

		// only installed and enabled modules
		$ctrlCls = \go\core\Module::findClassForRequest((string) $package, (string) $module);
		if (!isset($ctrlCls)) {
			Response::get()->setStatus(404);
			Response::get()->output("Not found");
			exit();
		}

		// package and module are checked to be identifiers above, so this can only be a module class
		// nosemgrep: go-class-from-request
		$c = $ctrlCls::get();
	}

	if (!method_exists($c, $method)) {
		Response::get()->setStatus(404);
		Response::get()->output("Controller method '$method' not found in '$ctrlCls'");
		exit();
	} else {
		Response::get()->sendHeaders();
	}

	// nosemgrep: tainted-callable, go-class-from-request
	call_user_func_array([$c, $method], $parts);
} catch(Exception $e) {
	//require(go()->getEnvironment()->getInstallFolder() . '/views/Extjs3/themes/Paper/pageHeader.php');

	ErrorHandler::logException($e);
	Response::get()->setStatus(500);
	Response::get()->output(get_class($e));

	if(go()->getDebugger()->enabled) {
		echo "<pre>";
		go()->getDebugger()->printEntries();
		echo "</pre>";
	}

	//require(go()->getEnvironment()->getInstallFolder() . '/views/Extjs3/themes/Paper/pageFooter.php');
}