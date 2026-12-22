import {EntityID} from "@intermesh/goui";
import {FileHandlerItem, fileHandlers, FileHandlerTarget, files} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf, TYPE_FILE} from "./Index.js";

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
	return {fileId: node.id, name: node.name, mayWrite: rightsOf(node).mayModifyContent};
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
 * Save a blob as a file in a folder. A file with the name gets the blob as its new content, so it keeps its versions,
 * links and history. That's why this doesn't use onExists "replace", which destroys the existing file.
 *
 * @returns The ID of the file
 */
async function saveBlob(folderId: EntityID, name: string, blobId: string, mediaType: string | null): Promise<EntityID> {
	try {
		const node = await fileNodeDS.create({"@type": TYPE_FILE, parentId: folderId, name, blobId, mediaType});
		return node.id;
	} catch (e: any) {
		if (e?.type !== "alreadyExists" || !e.existingId) {
			throw e;
		}
		// the dialog asked before it overwrites a file, but not for a folder with the name
		if (isDirectory(await fileNodeDS.single(e.existingId))) {
			throw e;
		}
		await fileNodeDS.update(e.existingId, {blobId, mediaType});
		return e.existingId;
	}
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
				const fileId = await saveBlob(String(folderId), name, item.blobId!, item.mediaType ?? null);
				dialog.hide();
				// the user saved the file, so may change it. The server decides in the end.
				resolve({fileId, name, mayWrite: true});
			} catch (e) {
				reject(e);
			} finally {
				dialog.el?.unmask?.();
			}
		});
	});
}
