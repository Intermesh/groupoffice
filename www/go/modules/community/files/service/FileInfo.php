<?php

namespace go\modules\community\files\service;

use go\core\util\DateTime;

/**
 * A file, as the files service returns it
 */
final class FileInfo
{
	public function __construct(
		public readonly int $id,
		public readonly int $folderId,
		public readonly string $name,
		public readonly int $size,
		public readonly string $mediaType,
		public readonly DateTime $modifiedAt,
		/** The lock, or null when the file isn't locked. An expired lock isn't returned. */
		public readonly ?FileLock $lock = null,
		/** Goes up every time the content is replaced */
		public readonly int $version = 0,
		/** The user who created the file */
		public readonly ?int $ownerId = null,
		/** Whether the file is a temporary file, like an attachment that was opened. Editors don't save into it. */
		public readonly bool $isTemporary = false
	) {
	}

	/**
	 * The extension of the name in lower case, without the dot. An empty string when it has none.
	 */
	public function extension(): string
	{
		return strtolower(pathinfo($this->name, PATHINFO_EXTENSION));
	}

	/**
	 * Whether another user locked the file, so the current user may not change it without the ID of the lock
	 */
	public function isLockedForCurrentUser(): bool
	{
		return $this->lock !== null && $this->lock->userId !== (int) go()->getUserId();
	}
}
