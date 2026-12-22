import {EntityID, Window} from "@intermesh/goui";
import {folderName} from "./FolderTree.js";
import {FilesPanel} from "./Main.js";

/**
 * A window with a folder and its subfolders, like the folder of a contact. It also works for users without the Files tab.
 */
export class BrowseWindow extends Window {
	/**
	 * @param rootFolderId The user can't leave this folder
	 * @param nodeId The subfolder that is opened, or the file that is shown
	 * @param details Show the details of the folder too, instead of what's in it
	 */
	constructor(rootFolderId: EntityID, nodeId: EntityID, details = false) {
		super();
		this.cls = "files-browse-window";
		this.stateId = "files-browse-window";
		this.width = 1100;
		this.height = 700;
		this.resizable = true;
		this.maximizable = true;

		const panel = new FilesPanel({rootFolderId, onFolder: folder => this.title = folderName(folder)});
		panel.flex = 1;
		this.items.add(panel);
		this.on("render", () => void (details ? panel.showNode(nodeId) : panel.openNode(nodeId)));
	}
}
