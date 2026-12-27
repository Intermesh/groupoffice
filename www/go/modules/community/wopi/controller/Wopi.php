<?php
namespace go\modules\community\wopi\controller;

use go\core\Controller;
use go\modules\community\wopi\model;
use go\core\http\Request;
use go\core\model\Acl;
use go\core\exception\Forbidden;
use go\core\http\Exception;
use go\core\auth\TemporaryState;
use go\core\http\Response;
use go\core\util\StringUtil;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\OnExists;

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
   * The file of the token. The user must be able to read it.
   */
  private function findFile($fileId): FileInfo
  {
    if((int) $fileId !== (int) $this->token->fileId) {
      throw new Forbidden();
    }

    $file = FilesService::get()->getFile((int) $fileId);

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

    Response::get()->setHeader('Content-Disposition', 'attachment');
    Response::get()->setHeader('Content-Type', 'application/octet-stream;');
    Response::get()->setHeader('X-WOPI-ItemVersion', (string) $file->version);
    Response::get()->output();

		// Checks read permission and refuses a link in one of the parent folders. Logs the download.
		FilesService::get()->output($file->id);
  }

  /**
   * Check the lock ID that the editor sent against the lock of the file
   *
   * Everyone who edits the document together shares the lock, so its ID is enough, also when another user locked the
   * file.
   *
   * @return string|null The lock ID to change the file with
   * @throws Exception 409 when the file has a lock with another ID
   */
  private function checkLock(FileInfo $file): ?string {
    $lockId = (string) Request::get()->getHeader("X-WOPI-Lock");
		go()->debug("checkLock(" . $file->id . ") X-WOPI-Lock: " . $lockId . ", file lock: " . ($file->lock?->id ?? ''));

    if($file->lock && $file->lock->id !== $lockId) {
      Response::get()->setHeader("X-WOPI-Lock", $file->lock->id);
      throw new Exception(409);
    }

    return $lockId === '' ? null : $lockId;
  }

  /**
   * Respond with 409 and the current lock ID, when the lock changed after it was checked
   */
  private function conflict(int $fileId): Exception
  {
    Response::get()->setHeader("X-WOPI-Lock", FilesService::get()->getFile($fileId)->lock?->id ?? "");
    return new Exception(409);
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
   * @param FileInfo $file
   * @return bool
   */
  private function canWrite(FileInfo $file): bool
  {
    return FilesService::get()->permissionLevel($file->id) >= Acl::LEVEL_WRITE && !$file->isTemporary && $this->getService()->hasPermissionLevel(Acl::LEVEL_WRITE);
  }

  /**
   * @throws Forbidden
   */
  private function requireWrite(FileInfo $file): void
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

    $lockId = $this->checkLock($file);

    $content = self::requestBody();
    try {
      // The old content is kept as a version
      $file = FilesService::get()->replace($file->id, $content, $lockId);
    } catch(FileLocked) {
      throw $this->conflict($file->id);
    } finally {
      $content->delete();
    }

    Response::get()->setHeader("X-WOPI-ItemVersion", (string) $file->version);
    
		return $this->checkFileInfo($fileId);
  }

  /**
   * The body of the request in a temporary file
   */
  private static function requestBody(): \go\core\fs\File
  {
    $file = \go\core\fs\File::tempFile('tmp');
    $in = fopen('php://input', 'rb');
    $out = fopen($file->getPath(), 'wb');
    try {
      if($in === false || $out === false || stream_copy_to_stream($in, $out) === false) {
        throw new \Exception("Could not read the request body");
      }
    } finally {
      if($in) {
        fclose($in);
      }
      if($out) {
        fclose($out);
      }
    }

    return $file;
  }

  /**
   * Get the properties of the file (WOPI CheckFileInfo)
   *
   * @apiPermission A WOPI access token for this file and read permission on the file.
   */
  public function checkFileInfo($fileId)
  {

		go()->debug("checkFileInfo($fileId)");

    // Checks read permission
    $file = $this->findFile($fileId);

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
      'LastModifiedTime' => gmdate('Y-m-d\TH:i:s.0000000\Z', $file->modifiedAt->getTimestamp()), // WOPI round-trip format in UTC, Collabora rejects an offset like +00:00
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
   * @apiPermission A WOPI access token for this file (authenticate()), and write permission on the file and on the WOPI service (requireWrite()). A lock keeps others from changing the file, so a reader may not set or remove one.
   */
  public function lock($fileId)
  {
		$file = $this->findFile($fileId);
    $this->requireWrite($file);

    $lockId = (string) Request::get()->getHeader("X-WOPI-Lock");
    $oldLockId = Request::get()->getHeader("X-WOPI-OldLock");

    // A lock that expired (for example because the editor crashed and never unlocked) isn't returned
    $lock = $file->lock;

    if($oldLockId) {
      if(!$lock) {
        Response::get()->setHeader("X-WOPI-Lock", "");
        throw new Exception(409);
      }
      if($lock->id !== $oldLockId) {
        Response::get()->setHeader("X-WOPI-Lock", $lock->id);
        throw new Exception(409);
      }

    } else if($lock && $lock->id !== $lockId && !$this->hasOwnUserLock($file)) {
      Response::get()->setHeader("X-WOPI-Lock", $lock->id);
      throw new Exception(409, "Already locked");
    }

    // Locking again with the current lock ID refreshes the lock
		$this->setLock($file, $lockId, $oldLockId ?: null);
  }

  /**
   * Check if the current user locked the file with "Lock" in the menu. That user may still edit it.
   */
  private function hasOwnUserLock(FileInfo $file): bool
  {
    return $file->lock && $file->lock->isUserLock() && !$file->isLockedForCurrentUser();
  }

  /**
   * Set or refresh the WOPI lock of the file
   *
   * A lock that the user set with "Lock" in the menu is kept: it gets the WOPI lock ID, but no expiry time, so it stays
   * after editing. When users edit together, the editor sends the requests of the one session with the token of any of
   * them, so another user may hold the lock.
   */
  private function setLock(FileInfo $file, string $id, ?string $oldId = null): void
  {
    if($id === '') {
      throw new Exception(400, "No lock ID given");
    }

    try {
      $file = FilesService::get()->lock($file->id, $id, $oldId);
    } catch(FileLocked) {
      throw $this->conflict($file->id);
    }

		go()->debug("WOPI: lock(" . $file->id . ") = " . $file->lock->id);
		Response::get()->setHeader("X-WOPI-Lock", $file->lock->id);
  }

  /**
   * Get the lock of the file (WOPI GetLock)
   *
   * @apiPermission A WOPI access token for this file (authenticate()) and read permission on the file (findFile()).
   */
  public function getLock($fileId)
  { 
    $file = $this->findFile($fileId);

		go()->debug("WOPI: getLock($fileId) = " . ($file->lock?->id ?? ''));

    // Also the own lock of the user: the editor needs its lock ID
    if(!$file->lock) {
      Response::get()->setHeader("X-WOPI-Lock", "");
    } else{
      Response::get()->setHeader("X-WOPI-Lock", $file->lock->id);
      // A WOPI lock of another user can be of the same editing session when users edit together. Only a lock that
      // another user set with "Lock" in the menu is a lock of another interface.
      if($file->lock->isUserLock() && $file->isLockedForCurrentUser()) {
        throw new Exception(409, "Locked by another user");
      }
    }
  }

  /**
   * Refresh the lock of the file (WOPI RefreshLock)
   *
   * @apiPermission A WOPI access token for this file (authenticate()), and write permission on the file and on the WOPI service (requireWrite()). A lock keeps others from changing the file, so a reader may not set or remove one.
   */
  public function refreshLock($fileId)
  {
		go()->debug("WOPI: refreshLock($fileId)");
    $file = $this->findFile($fileId);
    $this->requireWrite($file);
    $id = (string) Request::get()->getHeader("X-WOPI-Lock");

		// Also the own lock of the user: the lock ID must match
		if($file->lock && $file->lock->id !== $id) {
			Response::get()->setHeader("X-WOPI-Lock", $file->lock->id);
			throw new Exception(409, "Locked by another");
		}

		$this->setLock($file, $id);
  }

  /**
   * Unlock the file (WOPI Unlock)
   *
   * @apiPermission A WOPI access token for this file (authenticate()), and write permission on the file and on the WOPI service (requireWrite()). A lock keeps others from changing the file, so a reader may not set or remove one.
   */
  public function unlock($fileId)
  { 
    $file = $this->findFile($fileId);
    $this->requireWrite($file);
    $id = (string) Request::get()->getHeader("X-WOPI-Lock");

		go()->debug("WOPI: unlock($fileId) " . ($file->lock?->id ?? '') . " = " . $id);

    // A file without lock, or with an expired one, is unlocked already
    if(!$file->lock || $file->lock->id !== $id) {
      Response::get()->setHeader("X-WOPI-Lock", $file->lock?->id ?? "");
      throw new Exception(409, "Locked by another user");
    }

		// The lock ID matches, also when another user of the same editing session locked the file. A lock that the user
		// set with "Lock" in the menu stays.
		try {
			FilesService::get()->unlock($file->id, $id);
		} catch(FileLocked) {
			throw $this->conflict($file->id);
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
    
    $existing = null;
    $lockId = null;
    if($filename) {

      if(Request::get()->getHeader("X-WOPI-RelativeTarget")) {
        throw new Exception(400, "Can't specify both SuggestedTarget and RelativeTarget");
      }
      $filename = mb_convert_encoding($filename, "UTF-8", "UTF-7");
      if(substr($filename, 0, 1) == ".") {
        //name is just an extension
        $filename = pathinfo($baseFile->name, PATHINFO_FILENAME) . $filename;
      }

      if(StringUtil::length($filename) > 190) {
        throw new Exception(400, "Filename too long. Max is 190.");
      }

      // A number is added to the name when it exists
      $onExists = OnExists::Rename;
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
      
      $overWrite = strtolower((string) Request::get()->getHeader("X-WOPI-OverwriteRelativeTarget")) == "true";

      $existing = FilesService::get()->findFileInFolder($baseFile->folderId, $filename);

      if($existing) {
        $lockId = $this->checkLock($existing);

        if(!$overWrite) {        
          throw new Exception(409, "File already exists");
        }

        $this->requireWrite($existing);
      }
      $onExists = OnExists::Fail;
    }

    $content = self::requestBody();
    try {
      if($existing) {
        // The old content is kept as a version
        $file = FilesService::get()->replace($existing->id, $content, $lockId);
      } else {
        $file = FilesService::get()->add($baseFile->folderId, $content, $filename, $onExists);
      }
    } catch(FileLocked) {
      throw $this->conflict($existing->id);
    } catch(\go\modules\community\files\service\FileExists) {
      // Added by someone else after the check
      throw new Exception(409, "File already exists");
    } catch(\InvalidArgumentException) {
      throw new Exception(400, "Invalid file name");
    } finally {
      $content->delete();
    }

    Response::get()->setHeader("X-WOPI-ValidRelativeTarget", mb_convert_encoding($file->name, "UTF-7", "UTF-8"));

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

    $lockId = $this->checkLock($file);

    $name = Request::get()->getHeader("X-WOPI-RequestedName");
    $name = mb_convert_encoding($name, "UTF-8", "UTF-7");

    try {
      FilesService::get()->rename($file->id, $name, $lockId);
    } catch(FileLocked) {
      throw $this->conflict($file->id);
    } catch(\go\modules\community\files\service\FileExists|\InvalidArgumentException) {
      // The editor shows the reason
      Response::get()->setHeader("X-WOPI-InvalidFileNameError", "The name is invalid or exists already");
      throw new Exception(400);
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

    $lockId = $this->checkLock($file);

    // Checks the delete permission and moves the file to the trash
    try {
      FilesService::get()->delete($file->id, $lockId);
    } catch(FileLocked) {
      throw $this->conflict($file->id);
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
