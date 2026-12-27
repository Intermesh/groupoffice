<?php

namespace go\modules\community\documentserver\controller;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use go\core\App;
use go\core\exception\Forbidden;
use go\core\http\Exception;
use go\core\Controller;
use go\core\ErrorHandler;
use go\core\fs\File;
use go\core\http\Request;
use go\core\http\Response;
use go\modules\community\documentserver\Module as DocumentServerModule;
use go\core\util\DateTime;
use go\modules\community\documentserver\model\Audit;
use go\modules\community\documentserver\model\Author;
use go\modules\community\documentserver\model\DocumentInvite;
use go\modules\community\documentserver\model\EditSession;
use go\modules\community\documentserver\model\Settings;
use go\modules\community\documentserver\model\DocumentAgentJob;
use go\modules\community\documentserver\model\VersionAuthor;
use go\modules\community\documentserver\service\DocumentService;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\OnExists;
use go\core\model\Acl;
use go\core\model\User;

class CallbackController extends Controller
{
	const TRACKER_STATUS_NOT_FOUND = 0;
	const TRACKER_STATUS_EDITING = 1;
	const TRACKER_STATUS_MUST_SAVE = 2;
	const TRACKER_STATUS_CORRUPTED = 3;
	const TRACKER_STATUS_CLOSED = 4;
	const TRACKER_STATUS_FORCE_SAVE = 6;
	const TRACKER_STATUS_CORRUPTED_FORCE_SAVE = 7;

	/**
	 * Types of the "actions" of a callback
	 */
	const ACTION_DISCONNECT = 0;
	const ACTION_CONNECT = 1;

	/**
	 * Callback of the document server for a file (upload, convert, track and delete)
	 *
	 * @apiPermission Checked in FilesService::getFile(): read permission on the file, and the file must not be locked by someone else. Saving the edited document ("track") requires write permission on the file and, when a secret is configured, a valid JWT of the document server.
	 */
	public function saveFile($fileId)
	{
		go()->debug('Save file callback ' . serialize(Request::get()->getQueryParams()));

		$fileRecord = self::callbackFile((int) $fileId);

		$type = Request::get()->getQueryParam('type');

		header('Content-Type: application/json; charset=utf-8');
		header('X-Robots-Tag: noindex');
		header('X-Content-Type-Options: nosniff');

		header('Cache-Control: no-cache, must-revalidate, post-check=0, pre-check=0'); //prevent caching
		header('Expires: Mon, 26 Jul 1997 05:00:00 GMT'); //resolves problem with IE GET requests
		header('Pragma: no-cache');
		header_remove('Last-Modified');

		go()->debug('Operation type ' . $type);

		switch ($type) { //Switch case for value of type
			case "upload":
				$response_array = $this->uploadFile($fileRecord);
				$response_array['status'] = isset($response_array['error']) ? 'error' : 'success';
				die (json_encode($response_array));
			case "convert":
				$response_array = $this->convertFile($fileRecord);
				$response_array['status'] = 'success';
				die (json_encode($response_array));
			case "track":
				$response_array = $this->trackFile($fileRecord);
				$response_array['status'] = 'success';
				die (json_encode($response_array));
			case "delete":
				$response_array = $this->deleteFile($fileRecord);
				$response_array['status'] = 'success';
				die (json_encode($response_array));
			default:
				$response_array['status'] = 'error';
				$response_array['error'] = '404 Method not found';
				die(json_encode($response_array));
		}
	}

	/**
	 * The file, which the user must be able to read
	 *
	 * @throws Exception 404 or 403
	 */
	private static function findFile(int $fileId): FileInfo
	{
		try {
			return FilesService::get()->getFile($fileId);
		} catch (\go\core\exception\NotFound) {
			throw self::httpError(404);
		} catch (Forbidden) {
			throw self::httpError(403);
		}
	}

	/**
	 * An error with its status: the page of the module doesn't set the status of an exception
	 */
	private static function httpError(int $code): Exception
	{
		if (!headers_sent()) {
			Response::get()->setStatus($code);
		}
		return new Exception($code);
	}

	/**
	 * The file of a callback, after the checks that come before the JWT of the document server
	 *
	 * Nothing is changed here: anyone with the callback URL, which the browser has, can call it. The lock of the
	 * editor is set in trackFile(), after the JWT is checked.
	 *
	 * @throws Exception 404 or 403
	 */
	private static function callbackFile(int $fileId): FileInfo
	{
		$fileRecord = self::findFile($fileId);

		if ($fileRecord->isLockedForCurrentUser() && $fileRecord->lock->id !== DocumentServerModule::LOCK_ID && !self::mayTakeOverLock($fileRecord)) {
			throw self::httpError(403);
		}

		return $fileRecord;
	}

	/**
	 * Whether the user may take over the lock that another user set: an administrator with write permission, as with
	 * "Unlock" in the files module
	 */
	private static function mayTakeOverLock(FileInfo $file): bool
	{
		return User::isAdminById((int) go()->getUserId()) && FilesService::get()->permissionLevel($file->id) >= Acl::LEVEL_WRITE;
	}

	/**
	 * Save a document of the document server as a new file in a folder (the "Save as" of the editor)
	 *
	 * @apiPermission Create permission on the folder. The URL must be on the configured document server.
	 * @param $params
	 * @return array
	 */
	public function saveFileAs($params)
	{
		try {
			$folder = FilesService::get()->getFolder((int) $params['folder_id']);
		} catch (\go\core\exception\NotFound $e) {
			ErrorHandler::log(__CLASS__ . "::saveFileAs(" . $params['folder_id'] . ") folder not found", E_USER_WARNING);
			throw $e;
		}

		// The file is added to this folder. Checked before anything is downloaded.
		if (FilesService::get()->folderPermissionLevel($folder->id) < Acl::LEVEL_CREATE) {
			throw new Forbidden();
		}

		$this->validateDownloadUrl($params['url']);

		// The name comes from the browser: no path separators or "..". An existing file is not overwritten.
		$name = File::stripInvalidChars((string) $params['filename']);

		$tmp = File::tempFile('tmp');
		try {
			$this->download($params['url'], $tmp);
			// Needs create permission on the folder
			$file = FilesService::get()->add($folder->id, $tmp, $name, OnExists::Rename);
		} finally {
			if ($tmp->exists()) {
				$tmp->delete();
			}
		}

		return ['success' => true, 'fileId' => $file->id];
	}

	/**
	 * Only download from the document server that is configured in GroupOffice, see {@see DocumentService::validateUrl()}
	 */
	private function validateDownloadUrl(string $url): void
	{
		DocumentService::validateUrl($url);
	}

	/**
	 * Download a file of the document server, see {@see DocumentService::download()}
	 *
	 * @throws \Exception
	 */
	private function download(string $url, File $file): void
	{
		DocumentService::download($url, $file);
	}

	/**
	 * Download a file for the document server
	 *
	 * @apiPermission Checked in FilesService::output(): read permission on the file. The file must be inside the file storage path.
	 */
	public function downloadFile($fileId)
	{
		$fileRecord = self::findFile((int) $fileId);

		Response::get()->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
		Response::get()->setHeader('Pragma', 'no-cache');
		Response::get()->setHeader('Content-Disposition', 'attachment; filename="' . $fileRecord->name . '"');
		Response::get()->setHeader('Content-Type', $fileRecord->mediaType);
		Response::get()->removeHeader('Last-Modified');

		//Response::get()->setStatus(200);
		Response::get()->sendHeaders();

		// Refuses a link in one of the parent folders before it sends any content, and logs the download
		try {
			FilesService::get()->output($fileRecord->id);
		} catch (Forbidden) {
			throw self::httpError(403);
		}
	}

	/**
	 * Download a blob for the document server, which shows it read-only
	 *
	 * @apiPermission Checked in Blob::findReadable(): read permission on the blob
	 */
	public function downloadBlob($blobId)
	{
		$blob = \go\core\fs\Blob::findReadable($blobId);
		if (!$blob) {
			throw self::httpError(404);
		}

		Response::get()->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
		Response::get()->setHeader('Pragma', 'no-cache');

		$blob->output();
	}

	private function uploadFile(FileInfo $fileRecord)
	{
		return [];
	}

	private function convertFile(FileInfo $fileRecord)
	{
		return [];
	}

	private function getJWtSecret($data)
	{
		return self::findJwt($data, Request::get()->getHeaders(), Settings::get()->authorizationHeader);
	}

	/**
	 * Find the JWT that the document server sent in the body or in the configured header
	 *
	 * @param array $data The decoded body
	 * @param array $headers The request headers with lower case names
	 * @param string $headerName The header the document server uses, "Authorization" by default
	 * @return string|null
	 */
	public static function findJwt(array $data, array $headers, string $headerName): ?string
	{
		if (!empty($data["token"]) && is_string($data["token"])) {
			return $data['token'];
		}

		$header = $headers[strtolower($headerName)] ?? '';
		if (!is_string($header)) {
			return null;
		}

		if (stripos($header, "Bearer ") === 0) {
			$header = substr($header, strlen("Bearer "));
		}

		$header = trim($header);
		return $header === '' ? null : $header;
	}

	private function trackFile(FileInfo $fileRecord)
	{
		go()->debug("ONLYOFFICE: trackFile()" . $fileRecord->id);
		$authState = App::get()->getAuthState();
		$userEntity = $authState->getUser();

		$result = [];
		$result["error"] = 1;

		if (($body_stream = file_get_contents('php://input')) === FALSE) {
			$result["error"] = "Bad Request";
			return $result;
		}

		$data = json_decode($body_stream, TRUE);
		if ($data === NULL) {
			$result["error"] = "Bad Response";
			return $result;
		}

		if (!empty(Settings::get()->documentServerSecret)) {
			$inHeader = empty($data["token"]);

			$jwt = $this->getJWtSecret($data);

			if (!empty($jwt)) {
				try {
					$token = JWT::decode($jwt, new Key(Settings::get()->jwtSecret(), "HS256"));
				} catch (\Exception $e) {
					go()->debug("Invalid JWT token");
					ErrorHandler::logException($e);
					Response::get()->setStatus(403, 'Access denied');
					throw new \go\core\http\Exception(403);
				}
			} else {
				// A JWT secret is configured, so only the document server may change the file
				go()->debug("jwt token wasn't found in body or headers");
				Response::get()->setStatus(403, 'Access denied');
				throw new \go\core\http\Exception(403);
			}

			//convert back to json because it is decoded to object
			$token = json_encode($token);

			$data = json_decode($token, true);
			if ($inHeader) {
				$data = $data["payload"];
			}
		}

		$status = $data["status"];

		$session = $this->findSession($fileRecord, $data);
		if ($session) {
			self::auditGuestActions((int) $fileRecord->id, $data);
		}

		switch ($status) {
			case self::TRACKER_STATUS_MUST_SAVE:
			case self::TRACKER_STATUS_CORRUPTED:
			case self::TRACKER_STATUS_FORCE_SAVE:
			case self::TRACKER_STATUS_CORRUPTED_FORCE_SAVE:

				// The editor is only opened for editing with write permission
				if (FilesService::get()->permissionLevel($fileRecord->id) < Acl::LEVEL_WRITE) {
					Response::get()->setStatus(403, 'Forbidden');
					throw new \go\core\http\Exception(403);
				}

				// People still edit after a forcesave, so it stays locked
				$fileRecord = $this->lockForEditor($fileRecord);

				$fileName = $fileRecord->name;
				$downloadUri = $data["url"];

				$curExt = strtolower('.' . pathinfo($fileName, PATHINFO_EXTENSION));
				$downloadExt = strtolower('.' . pathinfo($downloadUri, PATHINFO_EXTENSION));

				$documentService = new DocumentService();
				if ($downloadExt !== $curExt) {


					$key = DocumentService::GenerateRevisionId($fileRecord->id . $downloadUri);

					try {
						go()->debug("Converted from $downloadExt to $curExt");
						while ($documentService->GetConvertedUri($downloadUri, $downloadExt, $curExt, $key, FALSE, $convertedUri) != 100) {

						}
						$downloadUri = $convertedUri;
					} catch (\Throwable $e) {
						go()->debug("Converted on save error");
						ErrorHandler::logException($e);

						Response::get()->setStatus(500, 'Internal Server Error');
						Response::get()->output(['message' => $e->getMessage()]);
						die();
					}
				}

				go()->debug("ONLYOFFICE: Download from: " . $downloadUri);

				$newFile = File::tempFile('tmp');

				try {
					$this->validateDownloadUrl($downloadUri);

					$this->download($downloadUri, $newFile);
				} catch (Exception $e) {
					ErrorHandler::logException($e);
					if ($newFile->exists()) {
						$newFile->delete();
					}

					Response::get()->setStatus(500, $e->getMessage());
					$result["status"] = 0;
					$result["error"] = 1;
					return $result;
				}


				$isForceSave = self::isForceSave($status);
				if ($isForceSave && $fileRecord->isLockedForCurrentUser() && $fileRecord->lock->id !== DocumentServerModule::LOCK_ID) {
					$newFile->delete();
					break;
				}

				go()->debug("Track put content " . $fileRecord->id);

				try {
					// The old content is kept as a version. Everyone in the editing session holds its lock.
					$fileRecord = FilesService::get()->replace($fileRecord->id, $newFile, DocumentServerModule::LOCK_ID);
				} catch (FileLocked $e) {
					ErrorHandler::logException($e);
					$result["status"] = 0;
					$result["error"] = 1;

					return $result;
				} finally {
					$newFile->delete();
				}

				$result["error"] = 0;
				$result["status"] = 1;

				$this->afterSave($fileRecord, $data, $session, $isForceSave);

				// After a forcesave people are still editing, so the file stays locked until the document is closed
				if (!$isForceSave) {
					$this->unlockForEditor($fileRecord);
				}

				break;
			case self::TRACKER_STATUS_EDITING:
				$result["error"] = 0;

				if ($session && isset($data['users']) && is_array($data['users'])) {
					$session->setConnectedUsers($data['users']);
					// An invite that expires doesn't end the connection that the guest already has
					DocumentInvite::disconnectUnusableGuests($session);
				}

				// Only for somebody who may change the file. A user who only reads it must not keep others from
				// changing it: the lock would stay for as long as they have the document open.
				if (self::mayLock($fileRecord)) {
					$this->lockForEditor($fileRecord);
				}
				break;

			case self::TRACKER_STATUS_CLOSED:
				$result["error"] = 0;

				// Closed without changes
				$session?->close();

				$this->unlockForEditor($fileRecord);

				break;
		}

		go()->debug("ONLYOFFICE: Track: $fileRecord->id status $status result " . $result['error']);

		return $result;
	}

	/**
	 * Log the guests who connected to or disconnected from the document, from the "actions" of a callback
	 *
	 * Connections are also saved as the last access of the invite.
	 *
	 * @return int The number of actions of guests
	 */
	/**
	 * Lock the file while it's open in the editor
	 *
	 * A lock that the user set with "Lock" in the menu stays as it is: it has no expiry time, keeps blocking other users
	 * and stays after editing. The lock of the editor is shared by everyone in the session, so it may pass from one
	 * user to another.
	 */
	private function lockForEditor(FileInfo $fileRecord): FileInfo
	{
		$lock = $fileRecord->lock;
		if ($lock && $lock->isUserLock() && !$fileRecord->isLockedForCurrentUser()) {
			return $fileRecord;
		}

		go()->debug("ONLYOFFICE: lock file");
		// The lock of the editor passes from one user to another. Another lock is replaced when it's of the user, or when
		// an administrator takes it over.
		$mayReplace = $lock && $lock->id !== DocumentServerModule::LOCK_ID
			&& (!$fileRecord->isLockedForCurrentUser() || self::mayTakeOverLock($fileRecord));
		try {
			return FilesService::get()->lock($fileRecord->id, DocumentServerModule::LOCK_ID, $mayReplace ? $lock->id : null);
		} catch (FileLocked) {
			throw self::httpError(403);
		}
	}

	/**
	 * Whether the user of the callback may lock the file: only with write permission
	 */
	private static function mayLock(FileInfo $fileRecord): bool
	{
		return FilesService::get()->permissionLevel($fileRecord->id) >= Acl::LEVEL_WRITE;
	}

	/**
	 * Remove the lock of the editor when the document is closed, but not a lock that a user set with "Lock" in the menu
	 */
	private function unlockForEditor(FileInfo $fileRecord): void
	{
		$lock = FilesService::get()->getFile($fileRecord->id)->lock;
		// A lock that a user set stays. When an administrator took it over, it only loses the lock ID of the editor.
		if (!$lock || ($lock->isUserLock() && $lock->id !== DocumentServerModule::LOCK_ID)) {
			return;
		}

		go()->debug("ONLYOFFICE: unlock file");
		try {
			// The lock of the editor, or the lock of another editor that took over
			FilesService::get()->unlock($fileRecord->id, $lock->id);
		} catch (FileLocked $e) {
			// Locked again in the meantime
			ErrorHandler::logException($e);
		}
	}

	public static function auditGuestActions(int $fileId, array $data): int
	{
		if (!isset($data['actions']) || !is_array($data['actions'])) {
			return 0;
		}

		$count = 0;
		foreach ($data['actions'] as $action) {
			if (!is_array($action) || !is_string($action['userid'] ?? null) || !isset($action['type'])) {
				continue;
			}

			$inviteId = Author::inviteId($action['userid']);
			if ($inviteId === null) {
				continue;
			}

			$type = (int) $action['type'];
			if ($type === self::ACTION_CONNECT) {
				go()->getDbConnection()->update('documentserver_invite', ['lastAccessAt' => new DateTime()], ['id' => $inviteId, 'fileId' => $fileId])->execute();
				Audit::log(Audit::GUEST_CONNECT, $fileId, $inviteId, $action['userid']);
			} elseif ($type === self::ACTION_DISCONNECT) {
				Audit::log(Audit::GUEST_DISCONNECT, $fileId, $inviteId, $action['userid']);
			} else {
				continue;
			}
			$count++;
		}

		return $count;
	}

	/**
	 * Whether a callback status is a forcesave, after which the document is still open in the editor
	 *
	 * The other save statuses (2 and 3) come after everyone closed the document.
	 */
	public static function isForceSave(mixed $status): bool
	{
		// The switch on the status compares loosely too
		return is_numeric($status) && in_array((int) $status, [self::TRACKER_STATUS_FORCE_SAVE, self::TRACKER_STATUS_CORRUPTED_FORCE_SAVE], true);
	}

	/**
	 * The editing session of a callback
	 *
	 * The callback URL has the session the user opened the editor with. The document server must send the key of
	 * that session. URLs of documents that were open before GroupOffice stored sessions have none.
	 *
	 * @param array $data The callback body
	 * @return EditSession|null Null for a callback without a session
	 * @throws Exception 403 when the key isn't the key of the session of the URL
	 */
	private function findSession(FileInfo $fileRecord, array $data): ?EditSession
	{
		$fileToken = DocumentServerModule::fileToken();
		if (!$fileToken || $fileToken->sessionId === null) {
			return null;
		}

		$session = EditSession::findById($fileToken->sessionId);
		if (!self::isKeyOfSession($session, (int) $fileRecord->id, $data['key'] ?? null)) {
			ErrorHandler::log("Document server: the callback for file " . $fileRecord->id . " has a key of another session");
			Response::get()->setStatus(403, 'Forbidden');
			throw new Exception(403);
		}

		return $session;
	}

	/**
	 * Whether the key of a callback is the key of the session in its URL, and the session is of the file
	 */
	public static function isKeyOfSession(?EditSession $session, int $fileId, mixed $key): bool
	{
		return $session !== null
			&& $session->fileId === $fileId
			&& is_string($key)
			&& hash_equals($session->docKey, $key);
	}

	/**
	 * Store who made the changes in the saved version, and close the session unless it was a forcesave
	 *
	 * After a forcesave the session stays open. Its new modification time is stored, so people who open the file
	 * still join it.
	 */
	private function afterSave(FileInfo $fileRecord, array $data, ?EditSession $session, bool $isForceSave): void
	{
		// The modification time of the new content, which its version gets when it's replaced
		$mtime = $fileRecord->modifiedAt->getTimestamp();

		$authors = VersionAuthor::fromCallback($data, $session?->getSavedAt());
		if ($session) {
			// The document server names the user for the changes of their assistant. The jobs name the assistant.
			$authors += DocumentAgentJob::authorsSince((int) $session->id, $session->getSavedAt());
		}
		VersionAuthor::record((int) $fileRecord->id, $mtime, $authors);

		if (!$session) {
			return;
		}

		if ($isForceSave) {
			$session->saved($mtime);
		} else {
			$session->close();
		}
	}

	private function deleteFile(FileInfo $fileRecord)
	{
		return [];
	}
}