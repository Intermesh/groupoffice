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
use go\modules\community\documentserver\model\EditSession;
use go\modules\community\documentserver\model\Settings;
use go\modules\community\documentserver\model\DocumentAgentJob;
use go\modules\community\documentserver\model\VersionAuthor;
use go\modules\community\documentserver\service\DocumentService;
use go\modules\community\history\Module;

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
	 * @apiPermission Read permission on the file, and the file must not be locked by someone else. Saving the edited document ("track") requires write permission on the file and, when a secret is configured, a valid JWT of the document server.
	 */
	public function saveFile($fileId)
	{
		go()->debug('Save file callback ' . serialize(Request::get()->getQueryParams()));

		$fileRecord = \GO\Files\Model\File::model()->findByPk($fileId);
		if (!$fileRecord) {
			Response::get()->setStatus(404, 'Not Found');
			throw new \go\core\http\Exception(404);
		}

		$filePermissionLevel = $fileRecord->getPermissionLevel();
		if ($filePermissionLevel < \GO\Base\Model\Acl::READ_PERMISSION) {
			Response::get()->setStatus(403, 'Forbidden');
			throw new \go\core\http\Exception(403);
		}

		if ($fileRecord->isLocked() && $fileRecord->lock_id != DocumentServerModule::LOCK_ID && !$fileRecord->unlockAllowed()) {
			Response::get()->setStatus(403, 'Forbidden');
			throw new \go\core\http\Exception(403);
		}

		$this->lockForEditor($fileRecord);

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
	 * Save a document of the document server as a new file in a folder (the "Save as" of the editor)
	 *
	 * @apiPermission Create permission on the folder. The URL must be on the configured document server.
	 * @param $params
	 * @return array
	 */
	public function saveFileAs($params)
	{
		$folder = \GO\Files\Model\Folder::model()->findByPk($params['folder_id']);
		if (!$folder) {
			ErrorHandler::log(__CLASS__ . "::saveFileAs(" . $params['folder_id'] . ") folder not found", E_USER_WARNING);
			throw new \GO\Base\Exception\NotFound("Specified folder not found");
		}

		// The file is added to this folder
		if (!$folder->checkPermissionLevel(\GO\Base\Model\Acl::CREATE_PERMISSION)) {
			throw new \GO\Base\Exception\AccessDenied();
		}

		$this->validateDownloadUrl($params['url']);

		// The name comes from the browser: no path separators or "..". An existing file is not overwritten.
		$fsFile = new \GO\Base\Fs\File($folder->fsFolder->path() . '/' . \GO\Base\Fs\File::stripInvalidChars((string) $params['filename']));
		$fsFile->checkFileStoragePath();
		$fsFile->appendNumberToNameIfExists();

		$this->download($params['url'], new File($fsFile->path()));

		$folder->addFile($fsFile->name());

		return ['success' => true];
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
	 * @apiPermission Read permission on the file. The file must be inside the file storage path.
	 */
	public function downloadFile($fileId)
	{
		$fileRecord = \GO\Files\Model\File::model()->findByPk($fileId);
		if (!$fileRecord) {
			Response::get()->setStatus(404, 'Not Found');
			throw new \go\core\http\Exception(404);
		}

		// also refuses a link in one of the parent folders
		try {
			$fileRecord->fsFile->checkFileStoragePath();
		} catch (\GO\Base\Exception\AccessDenied $e) {
			throw new \go\core\http\Exception(403);
		}

		$filePermissionLevel = $fileRecord->getPermissionLevel();
		if ($filePermissionLevel < \GO\Base\Model\Acl::READ_PERMISSION) {
			Response::get()->setStatus(403, 'Forbidden');
			throw new \go\core\http\Exception(403);
		}

		Response::get()->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
		Response::get()->setHeader('Pragma', 'no-cache');
		Response::get()->setHeader('Content-Disposition', 'attachment; filename="' . $fileRecord->fsFile->name() . '"');
		Response::get()->setHeader('Content-Type', $fileRecord->fsFile->mimeType());
		Response::get()->removeHeader('Last-Modified');

		//Response::get()->setStatus(200);
		Response::get()->sendHeaders();

		if (\go\core\model\Module::isInstalled('community', 'history')) {
			Module::logActiveRecord($fileRecord, 'download');
		}

		$fileRecord->fsFile->output();
	}

	private function uploadFile(\GO\Files\Model\File $fileRecord)
	{
		return [];
	}

	private function convertFile(\GO\Files\Model\File $fileRecord)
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

	private function trackFile(\GO\Files\Model\File $fileRecord)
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
				if ($fileRecord->getPermissionLevel() < \GO\Base\Model\Acl::WRITE_PERMISSION) {
					Response::get()->setStatus(403, 'Forbidden');
					throw new \go\core\http\Exception(403);
				}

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

				$newFile = \GO\Base\Fs\File::tempFile();

				try {
					$this->validateDownloadUrl($downloadUri);

					$this->download($downloadUri, new File($newFile->path()));
				} catch (Exception $e) {
					ErrorHandler::logException($e);

					Response::get()->setStatus(500, $e->getMessage());
					$result["status"] = 0;
					$result["error"] = 1;
					return $result;
				}


				$isForceSave = self::isForceSave($status);
				if ($isForceSave && $fileRecord->isLocked() && $fileRecord->lock_id !== DocumentServerModule::LOCK_ID) {
					break;
				}

				go()->debug("Track put content " . $fileRecord->fsFile->path());

				if (!$fileRecord->replace($newFile, false)) {
					$result["status"] = 0;
					$result["error"] = 1;


					return $result;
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
				}

				$this->lockForEditor($fileRecord);
				$fileRecord->save();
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
	private function lockForEditor(\GO\Files\Model\File $fileRecord): void
	{
		if ($fileRecord->hasUserLock() && $fileRecord->locked_user_id == go()->getUserId()) {
			return;
		}

		go()->debug("ONLYOFFICE: lock file");
		$fileRecord->ignoreLockChange = $fileRecord->lock_id == DocumentServerModule::LOCK_ID;
		$fileRecord->lock(DocumentServerModule::LOCK_ID);
	}

	/**
	 * Remove the lock of the editor when the document is closed, but not a lock that a user set with "Lock" in the menu
	 */
	private function unlockForEditor(\GO\Files\Model\File $fileRecord): void
	{
		if ($fileRecord->hasUserLock()) {
			return;
		}

		go()->debug("ONLYOFFICE: unlock file");
		$fileRecord->locked_user_id = 0;
		$fileRecord->lock_id = "";
		$fileRecord->save();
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
	private function findSession(\GO\Files\Model\File $fileRecord, array $data): ?EditSession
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
	private function afterSave(\GO\Files\Model\File $fileRecord, array $data, ?EditSession $session, bool $isForceSave): void
	{
		clearstatcache(true, $fileRecord->fsFile->path());
		$mtime = (int) $fileRecord->fsFile->mtime();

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

	private function deleteFile(\GO\Files\Model\File $fileRecord)
	{
		return [];
	}
}