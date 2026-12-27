<?php
namespace go\modules\community\wopi\controller;

use go\core\auth\TemporaryState;
use go\core\Controller;
use go\core\exception\Forbidden;
use go\core\fs\Blob;
use go\core\http\Exception;
use go\core\http\Request;
use go\core\http\Response;
use go\core\model\Acl;
use go\modules\community\wopi\model;

/**
 * The WOPI host for a blob, like an e-mail attachment
 *
 * A blob opens read-only: there's no file to save the changes to. The routes are /files/blob-{blobId}[/contents].
 * Only CheckFileInfo and GetFile work; everything that changes or locks is refused.
 */
class WopiBlob extends Controller
{
	/**
	 * The WOPI token that was used for authentication
	 */
	private model\Token $token;

	protected function authenticate()
	{
		$accessToken = Request::get()->getQueryParam("access_token");
		if (!$accessToken) {
			throw new \Exception("No access_token query parameter given");
		}

		// The token is only valid for the blob it was issued for
		if (!preg_match('/files\/blob-([0-9a-f]{40})(\/contents)?$/', Request::get()->getPath(), $matches)) {
			throw new Forbidden();
		}

		$token = model\Token::findValidForBlob((string) $accessToken, $matches[1]);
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
		$service = model\Service::findById($token->serviceId);
		if (!$service || !$service->hasPermissionLevel(Acl::LEVEL_READ)) {
			throw new Forbidden();
		}
	}

	/**
	 * The blob of the token. The user must still be able to read it.
	 *
	 * @throws Forbidden when it's not the blob of the token
	 * @throws Exception 404 when the blob is gone or the user may not read it anymore
	 */
	private function findBlob($blobId): Blob
	{
		if (!is_string($blobId) || !isset($this->token->blobId) || !hash_equals($this->token->blobId, $blobId)) {
			throw new Forbidden();
		}

		$blob = Blob::findReadable($blobId);
		if (!$blob) {
			throw new Exception(404);
		}

		return $blob;
	}

	/**
	 * Get the properties of the blob (WOPI CheckFileInfo). It's read-only.
	 *
	 * @apiPermission Checked in WopiBlob::findBlob(): a WOPI access token for this blob (authenticate()) and read permission on the blob
	 * @apiReadOnly
	 */
	public function checkFileInfo($blobId)
	{
		$blob = $this->findBlob($blobId);
		$user = go()->getAuthState()->getUser(['displayName', 'username']);

		$parts = parse_url(Request::get()->getBaseUrl());
		$origin = $parts['scheme'] . '://' . $parts['host'];
		if (isset($parts['port'])) {
			$origin .= ':' . $parts['port'];
		}

		return [
			'BaseFileName' => $this->token->blobName ?: $blob->name, // Required
			'OwnerId' => $user->username, // Required
			'Size' => (int) $blob->size, // Required
			'UserId' => $user->username, // Required
			// The content of a blob never changes
			'Version' => $blob->id, // Required
			'UserCanWrite' => false, // Required
			'ReadOnly' => true,
			'UserCanRename' => false,
			'UserCanNotWriteRelative' => true,
			'PostMessageOrigin' => $origin,
			'LastModifiedTime' => gmdate('Y-m-d\TH:i:s.0000000\Z', $blob->createdAt->getTimestamp()),
			'UserFriendlyName' => $user->displayName,
			"CloseUrl" => $origin,
			"ClosePostMessage" => true,

			'SupportsGetLock' => false,
			'SupportsLocks' => false,
			'SupportsUpdate' => false,
			'SupportsDeleteFile' => false,
			'SupportsRename' => false,
			'FileVersionPostMessage' => false,
			'SupportsExtendedLockLength' => false
		];
	}

	/**
	 * Output the contents of the blob (WOPI GetFile)
	 *
	 * @apiPermission Checked in WopiBlob::findBlob(): a WOPI access token for this blob (authenticate()) and read permission on the blob
	 * @apiReadOnly
	 */
	public function getFile($blobId)
	{
		$blob = $this->findBlob($blobId);

		Response::get()->setHeader('X-WOPI-ItemVersion', $blob->id);

		$blob->getFile()->output(true, false, [
			'Content-Disposition' => 'attachment',
			'Content-Type' => 'application/octet-stream'
		]);
	}

	/**
	 * Every WOPI operation that changes or locks: PutFile, PutRelativeFile, Lock, Unlock, RenameFile, DeleteFile, …
	 *
	 * @apiPermission Module access: it always refuses with HTTP status 501, a blob can't be changed. WopiBlob::authenticate() requires a WOPI access token.
	 */
	public function refuse($blobId)
	{
		throw new Exception(501, "A blob is read-only");
	}
}
