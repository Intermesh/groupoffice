<?php

namespace go\modules\community\files\service;

use go\core\util\DateTime;

/**
 * The lock of a file
 *
 * Editors (WOPI, the document server) lock a file while it's open, for 30 minutes at a time. Everyone who edits the
 * document together shares that lock: whoever presents its ID holds it. A lock that a user set with "Lock" in the menu
 * has no expiry time and stays until it's unlocked.
 */
final class FileLock
{
	/**
	 * Seconds that a lock of an editor lasts. WOPI requires 30 minutes:
	 * https://learn.microsoft.com/en-us/microsoft-365/cloud-storage-partner-program/rest/concepts#lock-length
	 */
	const LENGTH = 1800;

	public function __construct(
		public readonly string $id,
		/** The user who locked the file, or who used the lock of an editor last */
		public readonly int $userId,
		/** Null for a lock that a user set with "Lock" in the menu */
		public readonly ?DateTime $expiresAt
	) {
	}

	/**
	 * Whether a user set the lock with "Lock" in the menu. It stays until it's unlocked.
	 */
	public function isUserLock(): bool
	{
		return $this->expiresAt === null;
	}

	/**
	 * The ID of a lock that a user sets with "Lock" in the menu, before an editor uses it
	 */
	public static function newUserLockId(int $userId): string
	{
		return uniqid($userId . '-');
	}

	/**
	 * Whether an editor has the file open, also when it uses the lock that a user set
	 */
	public function isUsedByEditor(): bool
	{
		return !$this->isUserLock() || !preg_match('/^' . $this->userId . '-[0-9a-f]{13}$/', $this->id);
	}
}
