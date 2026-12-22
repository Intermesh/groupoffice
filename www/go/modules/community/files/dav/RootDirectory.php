<?php

namespace go\modules\community\files\dav;

use go\core\event\EventEmitterTrait;
use go\core\model\Module;
use go\core\util\ArrayObject;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\navigation\Navigation;
use go\modules\community\files\service\FilesService;
use Sabre\DAV\INode;
use Sabre\DAV\IQuota;

/**
 * The root of the files in WebDAV: the home folder of the user, the shared folders and the folders of modules
 *
 * The names are those of the old files module, because users have them in their connections and shortcuts.
 */
class RootDirectory extends VirtualDirectory implements IQuota
{
	use EventEmitterTrait;

	/**
	 * Listeners add folders ({@see INode}) to the ArrayObject they get, for the current user. A module with a folder of
	 * its own at the top level of the files module uses {@see addModuleFolder()}.
	 *
	 * The navigation of modules, like the projects, is in the root without this event, see {@see Navigation}.
	 */
	const EVENT_FOLDERS = 'folders';

	/** @var INode[]|null */
	private ?array $children = null;

	public function getName(): string
	{
		return 'root';
	}

	public function getChildren(): array
	{
		return $this->children ??= $this->loadChildren();
	}

	/**
	 * @return INode[]
	 */
	private function loadChildren(): array
	{
		$folders = new ArrayObject([$this->home(), new SharedDirectory()]);
		static::fireEvent(self::EVENT_FOLDERS, $folders);
		foreach (Navigation::providers() as $id => $provider) {
			$folderName = $provider->folderName();
			$folders[] = new NavigationDirectory($id, $provider->webDavName(),
				$folderName === null ? null : Directory::findTopLevel($folderName)?->getNode());
		}

		// a path must lead to one folder: the first with the name
		$children = [];
		foreach ($folders as $folder) {
			$children[$folder->getName()] ??= $folder;
		}
		return array_values($children);
	}

	private function home(): Directory
	{
		$user = go()->getAuthState()->getUser(['id', 'username']);
		// made when it's missing
		$folder = FilesService::get()->homeFolder((int) $user->id);

		return new Directory(FileNode::findById((string) $folder->id), $user->username);
	}

	/**
	 * For listeners of {@see EVENT_FOLDERS}: add the folder at the top level with the name of the module, when the
	 * current user may use the module and read the folder
	 *
	 * @param string $package "legacy" for a module without a package
	 */
	public static function addModuleFolder(ArrayObject $folders, string $package, string $module): void
	{
		$folder = Module::isAvailableFor($package, $module) ? Directory::findTopLevel($module) : null;
		if ($folder) {
			$folders[] = $folder;
		}
	}

	public function getQuotaInfo(): array
	{
		return Directory::quotaOfUser();
	}
}
