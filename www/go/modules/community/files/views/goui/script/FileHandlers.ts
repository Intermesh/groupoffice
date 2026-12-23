import {EntityID, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {FileHandlerItem, fileHandlers, FileHandlerTarget} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf, TYPE_FILE} from "./Index.js";
import {SaveDialog} from "./SaveDialog.js";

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
 * Save a blob as a file in a folder. When a file has the name already, the user is asked to overwrite it. It gets the
 * blob as its new content then, so it keeps its versions, links and history. That's why this doesn't use onExists
 * "replace", which destroys the existing file.
 *
 * @returns The ID of the file, or undefined when the user doesn't want to overwrite the existing one
 */
async function saveBlob(folderId: EntityID, name: string, blobId: string, mediaType: string | null): Promise<EntityID | undefined> {
	try {
		return (await fileNodeDS.create({"@type": TYPE_FILE, parentId: folderId, name, blobId, mediaType})).id;
	} catch (e: any) {
		if (e?.type !== "alreadyExists" || !e.existingId) {
			throw e;
		}
		if (isDirectory(await fileNodeDS.single(e.existingId))) {
			throw t("A file or folder with this name exists already.");
		}
		if (!await Window.confirm(t("Do you wish to overwrite the file '{file}'?").replace("{file}", name))) {
			return undefined;
		}
		await fileNodeDS.update(e.existingId, {blobId, mediaType});
		return e.existingId;
	}
}

/**
 * "Save as" for the "Open with" menus of other modules, like that of an attachment: the user picks a folder and a name,
 * and the blob becomes a file there. The server checks that the user may add files to the folder and may read the blob.
 */
export function registerSaveAs() {
	fileHandlers.saveAs = (item) => new Promise((resolve) => {
		if (!item.blobId) {
			resolve(undefined);
			return;
		}

		const dialog = new SaveDialog(item.name, async (folderId, name) => {
			const fileId = await saveBlob(folderId, name, item.blobId!, item.mediaType ?? null);
			if (!fileId) {
				return false;
			}
			// the user saved the file, so may change it. The server decides in the end.
			resolve({fileId, name, mayWrite: true});
			return true;
		});
		// without a file when the user closes it
		dialog.on("close", () => resolve(undefined));
		dialog.show();
	});
}
