import {Button} from "@intermesh/goui";
import {fileActions} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, rightsOf} from "./Index.js";
import {isInTrash, shareItem, ShareSelection} from "./ShareMenu.js";

/**
 * The buttons of the actions that modules add for the selection, like "Save as PDF", see fileActions of GroupOffice
 * core. There are none for what's in the trash.
 */
export function actionButtons(selection: ShareSelection): Button[] {
	if (isInTrash(selection)) {
		return [];
	}
	const {nodes, parent} = selection;
	return fileActions.buttons(nodes.map(node => ({
		...shareItem(node, parent),
		mayAddToFolder: !!parent && rightsOf(parent).mayAddChildren
	})));
}

/**
 * Show what an action changed on the server
 */
export function registerActions() {
	fileActions.afterRun = () => void fileNodeDS.updateFromServer();
}
