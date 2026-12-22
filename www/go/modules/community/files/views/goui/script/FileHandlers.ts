import {FileHandlerItem, fileHandlers, FileHandlerTarget, files} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, TYPE_FILE} from "./Index.js";

/**
 * A file as the file handlers of GroupOffice core open it: its content is a blob
 *
 * @param node The file
 * @param siblings The files that it's shown with, like those of the open folder, for browsing through the images
 */
export function handlerItem(node: FileNode, siblings: FileNode[] = []): FileHandlerItem {
	const item = (n: FileNode): FileHandlerItem => ({
		name: n.name,
		blobId: n.blobId ?? undefined,
		mediaType: n.mediaType ?? undefined,
		size: n.size
	});

	return {...item(node), siblings: siblings.filter(n => !isDirectory(n)).map(item)};
}

/**
 * The file that a handler saves changes to. The server checks the permission and the lock again when it saves.
 */
export function handlerTarget(node: FileNode): FileHandlerTarget {
	return {fileId: node.id, name: node.name, mayWrite: node.myRights.mayModifyContent};
}

/**
 * Open a file with the default program of the user for its type
 *
 * @param node The file
 * @param siblings The files that it's shown with
 */
export function openNode(node: FileNode, siblings: FileNode[] = []) {
	// the handlers show their own errors
	void fileHandlers.openWith(handlerItem(node, siblings), handlerTarget(node));
}

/**
 * "Save as" for the "Open with" menus of other modules, like that of an e-mail attachment: the user picks a folder and
 * a name, and the blob becomes a file there. The server checks that the user may add files to the folder and may read
 * the blob.
 */
export function registerSaveAs() {
	fileHandlers.saveAs = (item) => new Promise((resolve, reject) => {
		if (!item.blobId) {
			resolve(undefined);
			return;
		}

		// When the user closes the dialog nothing is saved, and the promise stays open
		files.saveAs({name: item.name, stateId: "files-save-as-handler"}, async ({folderId, name, dialog}) => {
			dialog.el?.mask?.();
			try {
				// the dialog asked before it replaces a file
				fileNodeDS.setParams = {onExists: "replace"};
				const node = await fileNodeDS.create({
					"@type": TYPE_FILE,
					parentId: String(folderId),
					name,
					blobId: item.blobId,
					mediaType: item.mediaType ?? null
				});
				dialog.hide();
				// the user made the file, so may change it. The server decides in the end.
				resolve({fileId: node.id, name: node.name ?? name, mayWrite: true});
			} catch (e) {
				reject(e);
			} finally {
				dialog.el?.unmask?.();
			}
		});
	});
}
