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
		/** The user who locked the file, or null when it isn't locked */
		public readonly ?int $lockedBy = null
	) {
	}
}
