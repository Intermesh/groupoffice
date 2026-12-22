<?php
namespace go\modules\community\wopi\controller;

use go\core\Controller;
use go\core\exception\Forbidden;
use go\core\fs\Blob;
use go\core\http\Exception;
use go\core\http\Request;
use go\core\util\StringUtil;
use go\core\model\Acl;
use go\modules\community\wopi\model;
use go\modules\community\files\service\FilesService;

/**
 * The controller for the Service entity
 *
 * @copyright (c) 2018, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Edit extends Controller
{
  /**
   * Open a file in the editor of a WOPI service
   *
   * @apiPermission Read permission on the WOPI service and on the file (FilesService::getFile()).
   */
  public function launch($serviceId, $fileId)
  {
	  $service = model\Service::findById($serviceId);

	  if(!$service) {
	  	throw new \Exception("Invalid service ID " . $serviceId);
	  }

	  if(!$service->hasPermissionLevel(Acl::LEVEL_READ)) {
	  	throw new Forbidden();
	  }

	  $file = FilesService::get()->getFile((int) $fileId);

    $token = model\Token::get((int) $serviceId, go()->getUserId(), (int) $file->id);

    $actions = $this->findActions($service, (string) $file->id, $file->extension());

    $defaultAction = FilesService::get()->permissionLevel($file->id) >= Acl::LEVEL_WRITE && $service->hasPermissionLevel(Acl::LEVEL_WRITE) ? 'edit' : 'view';

    // Default to 'edit' action. If it's not there use the first action
    $action = isset($actions[$defaultAction]) ? $actions[$defaultAction] : array_shift($actions);

    $this->render($service, $token, $action, $file->name);
  }

  /**
   * Open a blob, like an e-mail attachment, read-only in the editor of a WOPI service
   *
   * The file name comes from the "name" query parameter, the name of the blob when not given.
   *
   * @apiPermission Read permission on the WOPI service and on the blob (Blob::findReadable()).
   * @apiReadOnly
   */
  public function launchBlob($serviceId, $blobId)
  {
    $service = model\Service::findById($serviceId);
    if(!$service || !$service->hasPermissionLevel(Acl::LEVEL_READ)) {
      throw new Forbidden();
    }

    $blob = Blob::findReadable($blobId);
    if(!$blob) {
      throw new Exception(404);
    }

    $name = Request::get()->getQueryParam('name');
    $name = basename(str_replace('\\', '/', trim(is_string($name) ? $name : '')));
    if($name === '') {
      $name = (string) $blob->name;
    }
    $extension = pathinfo($name, PATHINFO_EXTENSION);
    // The token keeps the name. Keep the extension when it's cut.
    if(StringUtil::length($name) > 190) {
      $name = StringUtil::cutString(pathinfo($name, PATHINFO_FILENAME), 189 - StringUtil::length($extension), false, '') . '.' . $extension;
    }

    $action = self::blobAction($this->findActions($service, 'blob-' . $blob->id, strtolower($extension)));
    if(!isset($action)) {
      throw new Exception(404);
    }

    $token = model\Token::getForBlob((int) $serviceId, go()->getUserId(), $blob->id, $name);

    $this->render($service, $token, $action, $name);
  }

  /**
   * The action that shows a blob. Collabora only has "edit" for most files: it opens read-only, because CheckFileInfo
   * says so.
   *
   * @param array $actions The actions of the service for the file, like ['view' => 'https://..', 'edit' => 'https://..']
   */
  public static function blobAction(array $actions): ?string
  {
    return $actions['view'] ?? $actions['edit'] ?? null;
  }

  /**
   * Send the page with the editor in a frame
   */
  private function render(model\Service $service, model\Token $token, string $action, string $fileName): void
  {
		// define origin for iframe
		$parts = parse_url($action);

		$origin = $parts['scheme'] . '://' . $parts['host'];

		if (isset($parts['port'])) {
			$origin .= ':' . $parts['port'];
		}

    require(dirname(__DIR__) . '/view/edit.php');
  }

  private function getLanguage() {
  	if(strpos(go()->getAuthState()->getUser(['language'])->language, '_') !== false) {
  		return str_replace('_', '-', go()->getAuthState()->getUser(['language'])->language);
	  } else{
  		switch(go()->getAuthState()->getUser(['language'])->language) {
			  case 'en':
			  	return 'en-us';

			  default:
			  	return go()->getAuthState()->getUser(['language'])->language . '-' . go()->getAuthState()->getUser(['language'])->language;

		  }
	  }
  }

  /**
   * The action URLs of a service for a file
   *
   * @param string $wopiFileId The ID in the WOPI URLs: the file ID, or "blob-" and the blob ID
   * @param string $extension In lower case, without the dot
   */
  private function findActions(model\Service $service, string $wopiFileId, string $extension)
  {
    return array_map(function ($a) use ($wopiFileId, $service) {
      $wopiSrc = urlencode($service->autoWopiClientUri()  . "files/" . $wopiFileId);
      $a = preg_replace_callback('/<([a-z_-]+)=([a-z_-]+)(&)?>/i', function(array $matches) use ($wopiSrc) {
        switch($matches[2]) {
          case "WOPI_SOURCE":
            $replacement = $wopiSrc;
          break;

          case "UI_LLCC":
            $replacement = $this->getLanguage();
          break;

          case "DC_LLCC":
	          $replacement = $this->getLanguage();
          break;

          case "BUSINESS_USER":
            //See https://wopi.readthedocs.io/en/latest/scenarios/business.html#business-editing
            $replacement = "1";
          break;
        }

        if(!isset($replacement)) {
          return "";
        }

        if(!empty($matches[3])) {
          $replacement .= '&';
        }

        return $matches[1] . '=' . $replacement;
      }, $a);

      if(strpos($a, $wopiSrc) === false) {
        //for collabora
        $a .= 'WOPISrc=' . $wopiSrc . '&lang=' . $this->getLanguage();
      }

      return $a;
    }, $service->findActions($extension));
  }
}
