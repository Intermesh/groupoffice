<?php

namespace go\modules\community\files\service;

/**
 * A folder, as the files service returns it
 */
final class FolderInfo
{
	public function __construct(
		public readonly int $id,
		/** Null for a root folder */
		public readonly ?int $parentId,
		public readonly string $name,
		/** The ACL that applies to the folder: its own or the one it inherits */
		public readonly int $aclId
	) {
	}
}
