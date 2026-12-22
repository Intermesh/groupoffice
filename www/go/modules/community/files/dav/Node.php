<?php

namespace go\modules\community\files\dav;

use go\modules\community\files\model\FileNode;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\Locked;
use Sabre\DAV\INode;

/**
 * A file or folder in WebDAV
 *
 * Whoever makes one checked that the current user may read the node: a WebDAV path goes through the listing or
 * {@see Directory::getChild()} of every folder in it.
 */
abstract class Node implements INode
{
	/**
	 * @param string|null $name The name in WebDAV when it differs from that of the node, like for a shared folder with
	 *   the name of another one
	 */
	public function __construct(protected FileNode $node, private readonly ?string $name = null)
	{
	}

	/**
	 * The file or folder of the files module
	 */
	public function getNode(): FileNode
	{
		return $this->node;
	}

	public function getName(): string
	{
		return $this->name ?? $this->node->name;
	}

	public function setName($name): void
	{
		$name = Writes::validName($name);
		if ($this->node->isProtected() || !$this->node->getMyRights()['mayRename']) {
			throw new Forbidden(go()->t("Permission denied"));
		}
		$oldName = $this->node->name;
		if ($oldName === $name) {
			return;
		}
		$this->node->name = $name;
		Writes::save($this->node);
		if (!$this->node->isDirectory()) {
			TemporaryFile::renamed($this->node, $oldName);
		}
	}

	/**
	 * Move it to the trash, as on the web. The temporary files of programs are deleted for good.
	 */
	public function delete(): void
	{
		$node = $this->node;
		if ($node->isProtected() || !$node->getMyRights()['mayDelete']) {
			throw new Forbidden(go()->t("Permission denied"));
		}
		if ($node->isLockedFor()) {
			throw new Locked();
		}
		Writes::run(function () use ($node) {
			if (!$node->isDirectory() && TemporaryFile::isTemporary($node->name)) {
				FileNode::delete(['id' => $node->id]);
			} else {
				$node->moveToTrash();
				LockPlugin::release($node);
			}
		});
	}

	public function getLastModified(): ?int
	{
		return ($this->node->modified ?? $this->node->created)?->getTimestamp();
	}
}
