<?php
require('../../../../vendor/autoload.php');
use go\core\App;
use go\core\jmap\State;
use go\core\http\Router;
use go\modules\community\wopi\controller\Wopi;
use go\modules\community\wopi\controller\WopiBlob;
use go\modules\community\wopi\controller\Edit;

// MS https://ffc-onenote.officeapps.live.com/hosting/discovery

// For Office online use alternative WOPI client url and make a symlink in /etc/groupoffice
// For example demo.group-office.eu and demo.wopi.group-office.eu

App::get();
App::get()->setAuthState(new State());

$router = (new Router())
  ->addRoute('/edit\/([0-9]+)\/([0-9]+)$/', 'GET', Edit::class, 'launch')

  ->addRoute('/files\/([0-9]+)$/', "GET", Wopi::class, 'checkFileInfo')
  ->addRoute('/files\/([0-9]+)$/', "LOCK", Wopi::class, 'lock')
  ->addRoute('/files\/([0-9]+)$/', "GET_LOCK", Wopi::class, 'getLock')
  ->addRoute('/files\/([0-9]+)$/', "REFRESH_LOCK", Wopi::class, 'refreshLock')
  ->addRoute('/files\/([0-9]+)$/', "UNLOCK", Wopi::class, 'unlock')
  ->addRoute('/files\/([0-9]+)$/', "PUT_RELATIVE", Wopi::class, 'putRelative')
  ->addRoute('/files\/([0-9]+)$/', "RENAME_FILE", Wopi::class, 'renameFile')
  ->addRoute('/files\/([0-9]+)$/', "DELETE", Wopi::class, 'delete')
  ->addRoute('/files\/([0-9]+)$/', "PUT_USER_INFO", Wopi::class, 'putUserInfo')

  ->addRoute('/files\/([0-9]+)\/contents$/', "GET", Wopi::class, 'GetFile')
  ->addRoute('/files\/([0-9]+)\/contents$/', "POST", Wopi::class, 'PutFile')
  ->addRoute('/files\/([0-9]+)\/contents$/', "PUT", Wopi::class, 'PutFile')

  ;

// A blob, like an e-mail attachment, can only be read
$router
  // The blob ID may be one that a module turns into a blob, like "community-email-part-12-2": Blob::findReadable()
  // resolves it. The WOPI service only gets the ID of the stored blob.
  ->addRoute('/edit\/([0-9]+)\/blob\/([A-Za-z0-9_-]{1,190})$/', 'GET', Edit::class, 'launchBlob')
  ->addRoute('/files\/blob-([0-9a-f]{40})$/', "GET", WopiBlob::class, 'checkFileInfo')
  ->addRoute('/files\/blob-([0-9a-f]{40})\/contents$/', "GET", WopiBlob::class, 'getFile');

foreach (["LOCK", "GET_LOCK", "REFRESH_LOCK", "UNLOCK", "PUT_RELATIVE", "RENAME_FILE", "DELETE", "PUT_USER_INFO"] as $method) {
  $router->addRoute('/files\/blob-([0-9a-f]{40})$/', $method, WopiBlob::class, 'refuse');
}
foreach (["POST", "PUT"] as $method) {
  $router->addRoute('/files\/blob-([0-9a-f]{40})\/contents$/', $method, WopiBlob::class, 'refuse');
}

$router->run();