<?php

namespace go\modules\community\files\dav;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use Normalizer;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICollection;
use Sabre\DAV\INode;
use Sabre\DAV\IQuota;

/**
 * A folder of the files module in WebDAV
 *
 * What the current user can't read isn't there: it's not in the listing, and asking for it by name gives "not found".
 */
class Directory extends Node implements ICollection, IQuota
{
	/**
	 * The name as the files module stores it. macOS sends names with separate characters for accents.
	 */
	public static function normalizeName(string $name): string
	{
		return Normalizer::normalize($name, Normalizer::FORM_C) ?: $name;
	}

	/**
	 * The node of the files module as a file or folder in WebDAV
	 */
	public static function wrap(FileNode $node): Node
	{
		return $node->isDirectory() ? new Directory($node) : new File($node);
	}

	/**
	 * A folder at the top level that the current user may read, like "addressbook"
	 */
	public static function findTopLevel(string $name): ?Directory
	{
		$node = self::findReadableChild(null, $name);
		return $node?->isDirectory() ? new Directory($node) : null;
	}

	private static function findReadableChild(?string $parentId, string $name): ?FileNode
	{
		$node = FileNode::find()->where('node.name', '=', self::normalizeName($name))
			->andWhere('node.parentId', $parentId === null ? 'IS' : '=', $parentId)->single();

		// a folder can have permissions of its own
		return $node && $node->hasPermissionLevel(Acl::LEVEL_READ) ? $node : null;
	}

	public function getChild($name): INode
	{
		$node = self::findReadableChild($this->node->id, $name);
		if (!$node) {
			throw new NotFound("Not found: " . $name);
		}
		return self::wrap($node);
	}

	public function childExists($name): bool
	{
		return self::findReadableChild($this->node->id, $name) !== null;
	}

	/**
	 * @return Node[]
	 */
	public function getChildren(): array
	{
		return array_map(self::wrap(...), self::readableChildren($this->node));
	}

	/**
	 * What the current user may read in a folder
	 *
	 * @return FileNode[]
	 */
	public static function readableChildren(FileNode $folder): array
	{
		$query = FileNode::find()->where('node.parentId', '=', $folder->id)
			->orderBy(['node.type' => 'ASC', 'node.name' => 'ASC']);

		return FileNode::applyAclToQuery($query)->all();
	}

	public function createFile($name, $data = null): ?string
	{
		throw new Forbidden("Adding files isn't possible");
	}

	public function createDirectory($name): void
	{
		throw new Forbidden("Adding folders isn't possible");
	}

	public function getQuotaInfo(): array
	{
		return self::quotaOfUser();
	}

	/**
	 * The disk space of the current user
	 *
	 * @return int[] The used and the available bytes
	 */
	public static function quotaOfUser(): array
	{
		$user = go()->getAuthState()->getUser();
		$free = (int) max(0, $user->getStorageFreeSpace());

		return [(int) max(0, $user->getStorageQuota() - $free), $free];
	}
}
