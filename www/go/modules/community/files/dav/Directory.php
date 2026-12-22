<?php

namespace go\modules\community\files\dav;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\OnExists;
use Normalizer;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICopyTarget;
use Sabre\DAV\IMoveTarget;
use Sabre\DAV\INode;
use Sabre\DAV\IQuota;

/**
 * A folder of the files module in WebDAV
 *
 * What the current user can't read isn't there: it's not in the listing, and asking for it by name gives "not found".
 */
class Directory extends Node implements IMoveTarget, ICopyTarget, IQuota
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
		$name = $this->newName($name);
		$blob = Writes::upload($data, $name);
		$file = Writes::run(fn() => FilesService::get()->add((int) $this->node->id, $blob, $name, OnExists::Fail));

		// without one when it got another name because someone else was first
		return $file->name === $name ? '"' . $blob->id . '"' : null;
	}

	public function createDirectory($name): void
	{
		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $this->newName($name), 'parentId' => $this->node->id]);
		Writes::save($folder);
	}

	/**
	 * A valid name for something new in this folder
	 *
	 * @throws Forbidden When the user may not add to the folder
	 */
	private function newName(string $name): string
	{
		if (!$this->node->getMyRights()['mayAddChildren']) {
			throw new Forbidden(go()->t("Permission denied"));
		}
		return Writes::validName($name);
	}

	/**
	 * Move a file or folder here, with its versions, links and share links
	 */
	public function moveInto($targetName, $sourcePath, INode $sourceNode): bool
	{
		$name = $this->newName($targetName);
		// a level of a navigation can't be moved
		if (!$sourceNode instanceof Node || $sourceNode->node->isProtected() || !$sourceNode->node->getMyRights()['mayDelete']) {
			throw new Forbidden(go()->t("Permission denied"));
		}
		$sourceNode->node->parentId = $this->node->id;
		$sourceNode->node->name = $name;
		Writes::save($sourceNode->node);
		return true;
	}

	/**
	 * Copy a file or folder here, with what's in it that the user may read
	 */
	public function copyInto($targetName, $sourcePath, INode $sourceNode, int $depth): bool
	{
		$name = $this->newName($targetName);
		// a level of a navigation can have thousands of folders
		if (!$sourceNode instanceof Node) {
			throw new Forbidden("This folder can't be copied");
		}
		if ($depth === 0 && $sourceNode instanceof Directory) {
			$this->createDirectory($name);
		} else {
			Writes::run(fn() => $sourceNode->node->copyTo($this->node->id, $name));
		}
		return true;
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
