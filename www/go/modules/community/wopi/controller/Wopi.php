<?php
namespace go\modules\community\wopi\controller;

use go\core\Controller;
use go\modules\community\wopi\model;
use go\core\http\Request;
use go\core\exception\NotFound;
use GO\Files\Model\File;
use go\core\model\Acl;
use go\core\exception\Forbidden;
use go\core\http\Exception;
use go\core\auth\TemporaryState;
use go\core\http\Response;
use go\core\util\StringUtil;
use go\modules\community\history\Module;

/**
 * The controller for the Service entity
 *
 * @copyright (c) 2018, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Wopi extends Controller
{

  /**
   * The WOPI token that was used for authentication
   * 
   * @var model\Token
   */
  private $token;

  protected function authenticate() {
    $accessToken = Request::get()->getQueryParam("access_token");    
    if (!$accessToken) {
      throw new \Exception("No access_token query parameter given");
    }

    // The token is only valid for the file it was issued for. All WOPI routes are /files/{fileId}[/contents]
    if (!preg_match('/files\/([0-9]+)(\/contents)?$/', Request::get()->getPath(), $matches)) {
      throw new Forbidden();
    }

    $token = model\Token::findValid((string) $accessToken, (int) $matches[1]);
    if (!$token) {
      throw new Forbidden();
    }

    $this->token = $token;

    // The token is only for this file. No session, or the holder of the token would get a session of the user.
    \GO\Base\Session::disableForRequest();

    $s = new TemporaryState();
    $s->setUserId($token->userId);
    go()->setAuthState($s);

    // Checks if the user still has access to the wopi module
    parent::authenticate();

    // The user's access to the service may have been revoked after the token was issued
    $service = $this->getService();
    if(!$service || !$service->hasPermissionLevel(Acl::LEVEL_READ)) {
      throw new Forbidden();
    }
  }

  const CAPABILITIES = [
    'SupportsGetLock' => true,
    'SupportsLocks' => true,
    'SupportsUpdate' => true,
    'SupportsDeleteFile' => true,
    // 'HidePrintOption' => false,
    // 'HideExportOption' => false,
    // 'EnableOwnerTermination' => true, // When WOPI UserId == OwnerId, then that user can close all sessions //NOT OFFICIAL WOPI STANDARD (Collabora only)
    // 'DisablePrint' => false,
    // 'DisableExport' => false,
    // 'DisableCopy' => false,
    'FileVersionPostMessage' => false,
    'SupportsExtendedLockLength' => false    
  ];

 
  /**
   * @return File
   */
  private function findFile($fileId)
  {
    if((int) $fileId !== (int) $this->token->fileId) {
      throw new Forbidden();
    }

    $file = File::model()->findByPk($fileId);
    if (!$file) {
      throw new NotFound("File not found");
    }

    Response::get()->setHeader('X-WOPI-ItemVersion', (string) $file->version);

    return $file;
  }

  /**
   * Output the contents of the file (WOPI GetFile)
   *
   * @apiPermission A WOPI access token for this file (authenticate() and findFile()) and read permission on the file.
   */
  public function getFile($fileId)
  {
    $file = $this->findFile($fileId);

		// also refuses a link in one of the parent folders
		try {
			$file->fsFile->checkFileStoragePath();
		} catch (\GO\Base\Exception\AccessDenied $e) {
			throw new Forbidden("Symlinks are forbidden");
		}

    if(!$file->checkPermissionLevel(Acl::LEVEL_READ)) {
      throw new Forbidden();
    }

    Response::get()->setHeader('Content-Disposition', 'attachment');
    Response::get()->setHeader('Content-Type', 'application/octet-stream;');
    Response::get()->setHeader('X-WOPI-ItemVersion', (string) $file->version);
    Response::get()->output();

	  if(\go\core\model\Module::isInstalled('community', 'history')) {
		  Module::logActiveRecord($file, 'download');
	  }

		$file->fsFile->output();
  }

  private function checkLock(File $file, $requireLock = true) {

		go()->debug("checkLock(" . $file->id . ", " . var_export($requireLock, true).")");

    $lockID = Request::get()->getHeader("X-WOPI-Lock");
		go()->debug("X-WOPI-Lock: " . $lockID);

		go()->debug("File lock: " . $file->locked_user_id ." / ". $file->lock_id . " / " . date("c", $file->lock_expires_at) . '/ '. date("c",time()));

//    if(!$file->locked_user_id || $file->lock_expires_at < time()) {
//      Response::get()->setHeader("X-WOPI-Lock", "");
//      if(!$requireLock) {
//        return;
//      }
//      throw new Exception(409);
//    }
//
    if($file->isLocked(true)) {
      if($file->lock_id != $lockID) {
        Response::get()->setHeader("X-WOPI-Lock", $file->lock_id);
        throw new Exception(409);
      }

			// for co-editing set to current user. Only when the file is locked, otherwise this would create a lock without
			// an expiry time, which doesn't expire. A lock that the user set stays theirs.
			if(!$file->hasUserLock()) {
				$file->locked_user_id = go()->getUserId();
				$file->ignoreLockChange = true;
			}
		}

		go()->debug("File lock: " . $file->locked_user_id ." / ". $file->lock_id);

  }

  private $service;

  /**
   * 
   * @return model\Service
   */
  private function getService() {
    if(!isset($this->service)) {
      $this->service = model\Service::findById($this->token->serviceId);
    }

    return $this->service;
  }

  /**
   * Check if the file may be changed through this WOPI service. Both the user's file permissions and the service
   * permissions must allow it.
   *
   * @param File $file
   * @return bool
   */
  private function canWrite(File $file): bool
  {
    return $file->checkPermissionLevel(Acl::LEVEL_WRITE) && !$file->isTempFile() && $this->getService()->hasPermissionLevel(Acl::LEVEL_WRITE);
  }

  /**
   * @throws Forbidden
   */
  private function requireWrite(File $file): void
  {
    if(!$this->canWrite($file)) {
      throw new Forbidden();
    }
  }

  /**
   * Replace the contents of the file (WOPI PutFile)
   *
   * @apiPermission A WOPI access token for this file, and write permission on the file and on the WOPI service.
   */
  public function putFile($fileId)
  {
    $file = $this->findFile($fileId);

    $this->requireWrite($file);

    $this->checkLock($file);

    $content = fopen('php://input', 'rb');

		// If versioning is enabled then replace the old file with the new one.
		$newFile = \GO\Base\Fs\File::tempFile();
		$newFile->putContents($content);

			//don't set isUploaded file because it fails on windows somehow.
		if(!$file->replace($newFile, false)){
			throw new \Exception("Unable to create version of file: ".$file->name);
    }
    
    Response::get()->setHeader("X-WOPI-ItemVersion", (string) $file->version);
    
		return $this->checkFileInfo($fileId);
  }

  /**
   * Get the properties of the file (WOPI CheckFileInfo)
   *
   * @apiPermission A WOPI access token for this file and read permission on the file.
   */
  public function checkFileInfo($fileId)
  {

		go()->debug("checkFileInfo($fileId)");

    $file = $this->findFile($fileId);

    if(!$file->checkPermissionLevel(Acl::LEVEL_READ)) {
      throw new Forbidden();
    }

    $canWrite = $this->canWrite($file);
    $user = go()->getAuthState()->getUser(['displayName', 'username']);


		$parts = parse_url(Request::get()->getBaseUrl());

		$origin = $parts['scheme'] . '://' . $parts['host'];

		if (isset($parts['port'])) {
			$origin .= ':' . $parts['port'];
		}

    $response = [
      'BaseFileName' => $file->name, // Required
      'OwnerId' => $user->username, // Required
      'Size' => $file->size, // Required
      'UserId' => $user->username, // Required
      'Version' => (string) $file->version, // Required
      'UserCanWrite' => $canWrite, // Required
			'IsAdminUser' => $user->isAdmin(),
      'ReadOnly' => !$canWrite, 
      'UserCanRename' => $canWrite,
      'UserCanNotWriteRelative' => !$canWrite,
      'PostMessageOrigin' => $origin,
      'LastModifiedTime' => gmdate('Y-m-d\TH:i:s.0000000\Z', $file->mtime), // WOPI round-trip format in UTC, Collabora rejects an offset like +00:00
      'UserFriendlyName' => $user->displayName,
      'HostEditUrl' => Request::get()->getBaseUrl() . "/wopi/edit/" . $this->token->serviceId . "/". $file->id,
      'HostViewUrl' => Request::get()->getBaseUrl() . "/wopi/edit/" . $this->token->serviceId . "/". $file->id,
//      //See https://wopi.readthedocs.io/en/latest/scenarios/business.html#business-editing
      'LicenseCheckForEditIsEnabled' => true,
      'DownloadUrl' => go()->getSettings()->URL . "index.php?r=files/file/download&id=" . $file->id,

			"CloseUrl" => $origin, // must be provided: https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/online/scenarios/customization#closepostmessage
			"ClosePostMessage" => true
    ];

    $response = array_merge($response, self::CAPABILITIES);

		go()->debug(json_encode($response, JSON_PRETTY_PRINT));

		return $response;
  }

  // TODO lock in GO and webdav too!
  /**
   * Lock the file (WOPI Lock)
   *
   * @apiPermission A WOPI access token for this file (authenticate() and findFile()), and write permission on the file and on the WOPI service (requireWrite()). A lock keeps others from changing the file, so a reader may not set or remove one.
   */
  public function lock($fileId)
  {
		$file = $this->findFile($fileId);
    $this->requireWrite($file);

    $oldLockId = Request::get()->getHeader("X-WOPI-OldLock");

    // A lock that expired (for example because the editor crashed and never unlocked) doesn't count
    $isLocked = $file->isLocked(true);

    if($oldLockId) {
      if(!$isLocked) {
        Response::get()->setHeader("X-WOPI-Lock", "");
        throw new Exception(409);
      }
      if($file->lock_id != $oldLockId) {
        Response::get()->setHeader("X-WOPI-Lock", $file->lock_id);
        throw new Exception(409);
      }

    } else if($isLocked && $file->lock_id != Request::get()->getHeader("X-WOPI-Lock") && !$this->hasOwnUserLock($file)) {
      Response::get()->setHeader("X-WOPI-Lock",$file->lock_id);
      throw new Exception(409, "Already locked");
    }

    // Locking again with the current lock ID refreshes the lock
		$this->setLock($file, Request::get()->getHeader("X-WOPI-Lock"));

		go()->debug("WOPI: lock($fileId) = " . $file->lock_id);
  }

  /**
   * Check if the current user locked the file with "Lock" in the menu. That user may still edit it.
   */
  private function hasOwnUserLock(File $file): bool
  {
    return $file->hasUserLock() && $file->locked_user_id == go()->getUserId();
  }

  /**
   * Set or refresh the WOPI lock of the file
   *
   * A lock that the user set with "Lock" in the menu is kept: it gets the WOPI lock ID, but no expiry time, so it stays
   * after editing.
   */
  private function setLock(File $file, string $id): void
  {
    // The callers checked the lock ID. When users edit together, the editor sends the requests of the one session with
    // the token of any of them, so another user may hold the lock.
    $file->ignoreLockChange = true;

    if($file->hasUserLock()) {
      $file->lock_id = $id;
    } else {
      $file->lock($id);
    }

		if(!$file->save()) {
			throw new Exception(500, "Failed to save file");
		}

		Response::get()->setHeader("X-WOPI-Lock", $file->lock_id);
  }

  /**
   * Get the lock of the file (WOPI GetLock)
   *
   * @apiPermission A WOPI access token for this file (authenticate() and findFile()) and read permission on the file (File::findByPk()).
   */
  public function getLock($fileId)
  { 
    $file = $this->findFile($fileId);


		go()->debug("WOPI: getLock($fileId) = " . $file->lock_id);

    // Also the own lock of the user: the editor needs its lock ID
    if(!$file->isLocked(true)) {
      Response::get()->setHeader("X-WOPI-Lock", "");
    } else{
      Response::get()->setHeader("X-WOPI-Lock", $file->lock_id);
      // A WOPI lock of another user can be of the same editing session when users edit together. Only a lock that
      // another user set with "Lock" in the menu is a lock of another interface.
      if($file->hasUserLock() && $file->locked_user_id != go()->getUserId()) {
        throw new Exception(409, "Locked by another user");
      }
    }
  }

  /**
   * Refresh the lock of the file (WOPI RefreshLock)
   *
   * @apiPermission A WOPI access token for this file (authenticate() and findFile()), and write permission on the file and on the WOPI service (requireWrite()). A lock keeps others from changing the file, so a reader may not set or remove one.
   */
  public function refreshLock($fileId)
  {
		go()->debug("WOPI: refreshLock($fileId)");
    $file = $this->findFile($fileId);
    $this->requireWrite($file);
    $id = Request::get()->getHeader("X-WOPI-Lock");
    go()->debug($id);

		// Also the own lock of the user: the lock ID must match
		if($file->isLocked(true) && $file->lock_id != $id) {
			Response::get()->setHeader("X-WOPI-Lock", $file->lock_id);
			throw new Exception(409, "Locked by another");
		}

		$this->setLock($file, $id);
  }

  /**
   * Unlock the file (WOPI Unlock)
   *
   * @apiPermission A WOPI access token for this file (authenticate() and findFile()), and write permission on the file and on the WOPI service (requireWrite()). A lock keeps others from changing the file, so a reader may not set or remove one.
   */
  public function unlock($fileId)
  { 
    $file = $this->findFile($fileId);
    $this->requireWrite($file);
    $id = Request::get()->getHeader("X-WOPI-Lock");


		go()->debug("WOPI: unlock($fileId) " . $file->lock_id. " = ". $id);


    if($file->lock_id != $id) {
			if($file->lock_id) {
        Response::get()->setHeader("X-WOPI-Lock", $file->lock_id);
      } else {
        Response::get()->setHeader("X-WOPI-Lock", ""); 
      }
      throw new Exception(409, "Locked by another user");
    }

		// The lock ID matches, also when another user of the same editing session locked the file
		$file->ignoreLockChange = true;

		if($file->hasUserLock()) {
			// Keep the lock that the user set with "Lock" in the menu, but not with the lock ID of the editor
			$file->lock_id = uniqid($file->locked_user_id . "-");
		} else {
			$file->lock_id = "";
			$file->locked_user_id = 0;
		}
		if(!$file->save()) {
			throw new Exception(500, "Failed to save file");
		}

  }

  /**
   * Save the contents as a new file in the folder of the file (WOPI PutRelativeFile)
   *
   * @apiPermission A WOPI access token for the base file, and write permission on it and on the WOPI service. Overwriting an existing file also requires write permission on that file.
   */
  public function putRelative($fileId)
  {

		go()->debug("putRelative($fileId)");
    $baseFile = $this->findFile($fileId);

    // The new file is created in the folder of the base file
    $this->requireWrite($baseFile);

    $filename = Request::get()->getHeader("X-WOPI-SuggestedTarget");
    
    if($filename) {

      if(Request::get()->getHeader("X-WOPI-RelativeTarget")) {
        throw new Exception(400, "Can't specify both SuggestedTarget and RelativeTarget");
      }
      $filename = mb_convert_encoding($filename, "UTF-8", "UTF-7");
      if(substr($filename, 0, 1) == ".") {
        //name is just an extension
        $filename = $baseFile->fsFile->nameWithoutExtension() . $filename;
      }

      if(StringUtil::length($filename) > 190) {
        throw new Exception(400, "Filename too long. Max is 190.");
      }

      $file = new File();
      $file->folder_id = $baseFile->folder_id;
      $file->name = $filename;
      $file->appendNumberToNameIfExists();
    } else{

      $filename = Request::get()->getHeader("X-WOPI-RelativeTarget");
      go()->debug("X-WOPI-RelativeTarget:" . $filename);
      
      if(!$filename) {
        throw new Exception(400, "No filename given");
      }
      $filename = mb_convert_encoding($filename, "UTF-8", "UTF-7");

      if(StringUtil::length($filename) > 190) {
        throw new Exception(400, "Filename too long. Max is 190.");
      }
      
      $overWrite = strtolower(Request::get()->getHeader("X-WOPI-OverwriteRelativeTarget")) == "true";

      $file = File::model()->findSingleByAttributes(['folder_id'=> $baseFile->folder_id, 'name' => $filename]);

      if($file) {
        $this->checkLock($file, false);

        if(!$overWrite) {        
          throw new Exception(409, "File already exists");
        }

        $this->requireWrite($file);
      } else {
        $file = new File();
        $file->folder_id = $baseFile->folder_id;
        $file->name = $filename;
      }
    }


    Response::get()->setHeader("X-WOPI-ValidRelativeTarget", mb_convert_encoding($file->name, "UTF-7", "UTF-8"));
    $content = fopen('php://input', 'rb');		
		    
    if($file->isNew) {
       $file->putContents($content);
    } else
    {
      // If versioning is enabled then replace the old file with the new one.
      $newFile = \GO\Base\Fs\File::tempFile();
      $newFile->putContents($content);
      if(!$file->replace($newFile, false)){
        throw new \Exception("Unable to create version of file: ".$file->name);
      }
    }

    $response = [
      'Name' => $file->name,
      // The token is bound to a file, so the client gets a new one for the new file
      'Url' => $this->getService()->autoWopiClientUri() . "files/" . $file->id .'?access_token=' . model\Token::get((int) $this->token->serviceId, (int) $this->token->userId, (int) $file->id)->getToken(),
      'HostEditUrl' => Request::get()->getBaseUrl() . "/wopi/edit/" . $this->token->serviceId . "/". $file->id,
      'HostViewUrl' => Request::get()->getBaseUrl() . "/wopi/edit/" . $this->token->serviceId . "/". $file->id
    ];
    
    return $response;
  }

  /**
   * Rename the file (WOPI RenameFile)
   *
   * @apiPermission A WOPI access token for this file, and write permission on the file and on the WOPI service.
   */
  public function renameFile($fileId)
  { 
    $file = $this->findFile($fileId);

    $this->requireWrite($file);

    $this->checkLock($file);

    $name = Request::get()->getHeader("X-WOPI-RequestedName");
    $name = mb_convert_encoding($name, "UTF-8", "UTF-7");

    $file->name = $name;
    if(!$file->save()) {
      throw new \Exception("Could not save file");
    }    
  }

  /**
   * Delete the file (WOPI DeleteFile)
   *
   * @apiPermission A WOPI access token for this file, write and delete permission on the file, and write permission on the WOPI service.
   */
  public function delete($fileId)
  {
    $file = $this->findFile($fileId);

    $this->requireWrite($file);

    if(!$file->checkPermissionLevel(Acl::LEVEL_DELETE)) {
      throw new Forbidden();
    }

    $this->checkLock($file, false);

    $success = $file->delete();
    if(!$success) {
      throw new Exception(500, "Could not delete file");
    }
   }

  /**
   * Store user information (WOPI PutUserInfo). Not implemented.
   *
   * @apiPermission Module access: not implemented, it always returns HTTP status 501. Wopi::authenticate() requires a WOPI access token.
   */
  public function putUserInfo($fileId)
  { 
    throw new Exception(501);
  }
}
