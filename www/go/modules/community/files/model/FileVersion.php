<?php

namespace go\modules\community\files\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\util\DateTime;

/**
 * An earlier content of a file
 *
 * Replacing the content of a file ({@see FileNode::$blobId}) keeps the old content as a version. Whoever may read the
 * file may read its versions. GroupOffice extension: the draft has no versions.
 */
class FileVersion extends AclItemEntity
{
	public ?string $id;

	public ?string $nodeId;

	/**
	 * 1 for the first content of the file, counting up
	 */
	public int $version = 1;

	public ?string $blobId;

	public int $size = 0;

	public ?string $mediaType = null;

	/**
	 * When this content was saved
	 */
	public ?DateTime $createdAt;

	/**
	 * Who saved this content
	 */
	public ?string $createdBy = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('files_version', 'version');
	}

	protected static function aclEntityClass(): string
	{
		return FileNode::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['nodeId' => 'id'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('nodeId', function (Criteria $criteria, $value) {
				$criteria->where('version.nodeId', '=', $value);
			});
	}

	protected static function defaultSort(): array
	{
		return ['version' => 'DESC'];
	}
}
