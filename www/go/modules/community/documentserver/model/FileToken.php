<?php

namespace go\modules\community\documentserver\model;

use go\core\util\Crypt;

/**
 * Token in the download and callback URLs that the document server calls
 *
 * The document server has no session of the user. Before, the URLs contained the access token of the user's session,
 * which gave the document server a full session, and broke saving when the user logged out. This token only works for
 * one purpose and one file, and runs the request as the user it was made for. A token for a blob
 * ({@see createForBlob()}) only works for the download of that blob.
 *
 * It's signed with a key derived from the private server key ({@see Crypt::hmac()}), not with the JWT secret that the
 * document server shares, so only GroupOffice can make one.
 */
final class FileToken
{
	public const PURPOSE_DOWNLOAD = 'download';
	public const PURPOSE_CALLBACK = 'callback';

	/**
	 * The script that the Document Builder runs for an AI assistant, see
	 * {@see \go\modules\community\documentserver\agent\BuilderJob}
	 */
	public const PURPOSE_BUILDER = 'builder';

	/**
	 * Download of a blob that the editor shows read-only, see {@see createForBlob()}. There's no callback for a blob,
	 * so it can't be saved.
	 */
	public const PURPOSE_BLOB = 'blob';

	/**
	 * Seconds that a download token works. The document server downloads the file when the first person opens it.
	 */
	public const DOWNLOAD_LIFETIME = 86400;

	/**
	 * Seconds that a callback token works. The document server keeps the callback URL for as long as the document is
	 * open, and saves through it when the last person leaves.
	 */
	public const CALLBACK_LIFETIME = 30 * 86400;

	/**
	 * Seconds that a builder token, and the download token in its script, work. The Document Builder runs the script at
	 * once.
	 */
	public const BUILDER_LIFETIME = 300;

	private function __construct(
		public readonly string $purpose,
		public readonly int $fileId,
		public readonly int $userId,
		public readonly ?int $sessionId,
		public readonly int $expiresAt,
		public readonly ?int $inviteId = null,
		public readonly ?string $inviteGeneration = null,
		public readonly ?int $jobId = null,
		public readonly ?string $blobId = null
	) {
	}

	/**
	 * Make a token
	 *
	 * @param string $purpose One of the PURPOSE_* constants
	 * @param int $fileId The file it works for
	 * @param int $userId The user the request runs as. The file permissions of this user are checked.
	 * @param int|null $sessionId The editing session, see {@see EditSession}
	 * @param DocumentInvite|null $invite The invite of a guest who got the token. It stops working when the invite
	 *   can't be used anymore or its link was sent again, see {@see isValidForInvite()}.
	 * @param int|null $lifetime Seconds that it works, when shorter than the default of the purpose
	 * @param int|null $jobId The job of an AI assistant that a builder token runs, see {@see DocumentAgentJob}
	 */
	public static function create(string $purpose, int $fileId, int $userId, ?int $sessionId = null, ?DocumentInvite $invite = null, ?int $lifetime = null, ?int $jobId = null): string
	{
		self::checkPurpose($purpose);
		$default = match ($purpose) {
			self::PURPOSE_DOWNLOAD => self::DOWNLOAD_LIFETIME,
			self::PURPOSE_BUILDER => self::BUILDER_LIFETIME,
			default => self::CALLBACK_LIFETIME
		};
		$lifetime = isset($lifetime) ? max(1, min($lifetime, $default)) : $default;

		$data = [
			'p' => $purpose,
			'f' => $fileId,
			'u' => $userId,
			's' => $sessionId,
			'e' => time() + $lifetime
		];
		if ($invite) {
			$data['i'] = (int) $invite->id;
			$data['g'] = $invite->getTokenGeneration();
		}
		if (isset($jobId)) {
			$data['j'] = $jobId;
		}

		$body = self::base64UrlEncode(json_encode($data, JSON_THROW_ON_ERROR));

		return $body . '.' . self::sign($body);
	}

	/**
	 * Check a token
	 *
	 * @param string $token The token from the URL
	 * @param string $purpose The purpose of the page that is called
	 * @param int $fileId The file of the page that is called
	 * @return self|null Null when the token is invalid, expired, or for another purpose or file
	 */
	public static function verify(string $token, string $purpose, int $fileId): ?self
	{
		self::checkPurpose($purpose);

		$parts = explode('.', $token);
		if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
			return null;
		}

		$data = json_decode(self::base64UrlDecode($parts[0]), true);
		if (!is_array($data) || !isset($data['p'], $data['f'], $data['u'], $data['e'])
			|| !is_int($data['f']) || !is_int($data['u']) || !is_int($data['e'])
			|| (isset($data['s']) && !is_int($data['s']))
			|| (isset($data['i']) && (!is_int($data['i']) || !is_string($data['g'] ?? null)))
			|| (isset($data['j']) && !is_int($data['j']))) {
			return null;
		}

		if ($data['p'] !== $purpose || $data['f'] !== $fileId || $data['e'] < time()) {
			return null;
		}

		return new self($data['p'], $data['f'], $data['u'], $data['s'] ?? null, $data['e'], $data['i'] ?? null, $data['g'] ?? null, $data['j'] ?? null);
	}

	/**
	 * Make a token for the download of a blob by the document server
	 *
	 * It only works for {@see verifyBlob()} with this blob: not for a file, and not for the callback that saves.
	 *
	 * @param string $blobId The blob it works for
	 * @param int $userId The user the request runs as. This user must be able to read the blob.
	 */
	public static function createForBlob(string $blobId, int $userId): string
	{
		$body = self::base64UrlEncode(json_encode([
			'p' => self::PURPOSE_BLOB,
			'b' => $blobId,
			'u' => $userId,
			'e' => time() + self::DOWNLOAD_LIFETIME
		], JSON_THROW_ON_ERROR));

		return $body . '.' . self::sign($body);
	}

	/**
	 * Check a token for the download of a blob
	 *
	 * @param string $token The token from the URL
	 * @param string $blobId The blob of the page that is called
	 * @return self|null Null when the token is invalid, expired, or for a file or another blob
	 */
	public static function verifyBlob(string $token, string $blobId): ?self
	{
		$parts = explode('.', $token);
		if (count($parts) !== 2 || !hash_equals(self::sign($parts[0]), $parts[1])) {
			return null;
		}

		$data = json_decode(self::base64UrlDecode($parts[0]), true);
		if (!is_array($data) || !is_string($data['b'] ?? null) || !is_int($data['u'] ?? null) || !is_int($data['e'] ?? null)) {
			return null;
		}

		if (($data['p'] ?? null) !== self::PURPOSE_BLOB || !hash_equals($data['b'], $blobId) || $data['e'] < time()) {
			return null;
		}

		return new self(self::PURPOSE_BLOB, 0, $data['u'], null, $data['e'], null, null, null, $data['b']);
	}

	/**
	 * Whether the token still works for the invite it was made for
	 *
	 * The page of a guest contains the download URL, so the guest can call it too. It stops working when the invite is
	 * revoked or expires, its link is sent again, or the user who invited can't open the file anymore. Tokens without an
	 * invite are valid.
	 */
	public function isValidForInvite(): bool
	{
		if (!isset($this->inviteId)) {
			return true;
		}

		$invite = DocumentInvite::findById($this->inviteId);
		return $invite
			&& (int) $invite->fileId === $this->fileId
			&& (int) $invite->createdBy === $this->userId
			&& hash_equals($invite->getTokenGeneration(), (string) $this->inviteGeneration)
			&& $invite->getEffectivePermission() !== null;
	}

	/**
	 * Whether a string looks like a file token, and not like the access token that older URLs contain
	 */
	public static function isFileToken(string $token): bool
	{
		return str_contains($token, '.');
	}

	private static function sign(string $body): string
	{
		return Crypt::hmac('documentserver-file-token|' . $body);
	}

	private static function checkPurpose(string $purpose): void
	{
		if (!in_array($purpose, [self::PURPOSE_DOWNLOAD, self::PURPOSE_CALLBACK, self::PURPOSE_BUILDER], true)) {
			throw new \InvalidArgumentException('Invalid purpose: ' . $purpose);
		}
	}

	private static function base64UrlEncode(string $data): string
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	private static function base64UrlDecode(string $data): string
	{
		return (string) base64_decode(strtr($data, '-_', '+/'), true);
	}
}
