<?php

namespace go\modules\community\files\dav;

use go\core\model\Module;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
use Sabre\DAV\IQuota;

/**
 * The root of the files in WebDAV: the home folder of the user, the shared folders and the folders of modules
 *
 * The names are those of the old files module, because users have them in their connections and shortcuts.
 */
class RootDirectory extends VirtualDirectory implements IQuota
{
	/**
	 * The folders of modules at the top level: name => [package, module]
	 */
	private const MODULE_FOLDERS = [
		'addressbook' => ['community', 'addressbook'],
		'projects2' => ['legacy', 'projects2'],
		'billing' => ['legacy', 'billing'],
		'tickets' => ['legacy', 'tickets']
	];

	/** @var \Sabre\DAV\INode[]|null */
	private ?array $children = null;

	public function getName(): string
	{
		return 'root';
	}

	public function getChildren(): array
	{
		return $this->children ??= [$this->home(), new SharedDirectory(), ...self::moduleFolders()];
	}

	private function home(): Directory
	{
		$user = go()->getAuthState()->getUser(['id', 'username']);
		// made when it's missing
		$folder = FilesService::get()->homeFolder((int) $user->id);

		return new Directory(FileNode::findById((string) $folder->id), $user->username);
	}

	/**
	 * @return Directory[]
	 */
	private static function moduleFolders(): array
	{
		$folders = [];
		foreach (self::MODULE_FOLDERS as $name => [$package, $module]) {
			$folder = Module::isAvailableFor($package, $module) ? Directory::findTopLevel($name) : null;
			if ($folder) {
				$folders[] = $folder;
			}
		}
		return $folders;
	}

	public function getQuotaInfo(): array
	{
		return Directory::quotaOfUser();
	}
}
