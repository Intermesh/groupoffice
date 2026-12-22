import {EntityID, t, Window} from "@intermesh/goui";
import {client, FilesDialogs, PickedFolder, PickFilesConfig} from "@intermesh/groupoffice-core";
import {extension, FileNode, fileNodeDS, isDirectory} from "./Index.js";
import {folderPath} from "./FolderTree.js";
import {PickDialog, PickDialogConfig} from "./PickDialog.js";
import {SaveDialog} from "./SaveDialog.js";

/** The other modules use 0 for no folder */
const id = (folderId?: number | string): EntityID | undefined => folderId ? folderId + "" : undefined;

function pick(config: PickDialogConfig): Promise<FileNode[]> {
	return new Promise(resolve => {
		const dialog = new PickDialog(config, resolve);
		// without files when the user closes it
		dialog.on("close", () => resolve([]));
		dialog.show();
	});
}

function pickFiles(config: PickFilesConfig): Promise<FileNode[]> {
	return pick({
		rootFolderId: id(config.rootFolderId),
		folderId: id(config.folderId),
		extensions: (config.extensions ?? "").split(",").map(ext => ext.trim().replace(/^\./, "").toLowerCase()).filter(ext => ext)
	});
}

/**
 * The path as the server has it, so without the translated name of the home folder. It starts at the first folder that
 * the user may read.
 */
async function pathOf(folder: FileNode): Promise<string> {
	return (await folderPath(folder)).map(node => node.name).join("/");
}

async function pickedFolder(folder: FileNode): Promise<PickedFolder> {
	return {id: parseInt(folder.id), path: await pathOf(folder)};
}

/**
 * Ask before a file is replaced
 *
 * @returns False when the file must not be saved
 */
async function confirmReplace(folderId: EntityID, name: string): Promise<boolean> {
	const {ids} = await fileNodeDS.query({filter: {parentId: folderId, name}});
	if (!ids.length) {
		return true;
	}
	if (isDirectory(await fileNodeDS.single(ids[0]))) {
		throw t("A file or folder with this name exists already.");
	}
	return Window.confirm(t("Do you wish to overwrite the file '{file}'?").replace("{file}", name));
}

/**
 * The dialogs that other modules open through `files` of GroupOffice core
 */
export const filesDialogs: FilesDialogs = {

	async pickFiles(config) {
		const nodes = await pickFiles(config);
		if (!nodes.length) {
			return [];
		}
		// they're all in the open folder
		const folder = await pathOf(await fileNodeDS.single(nodes[0].parentId!));
		return nodes.map(node => ({
			id: parseInt(node.id),
			name: node.name,
			path: folder + "/" + node.name,
			size: node.size ?? 0,
			extension: extension(node.name),
			type: node.mediaType ?? ""
		}));
	},

	async pickBlobs(config) {
		return (await pickFiles(config)).map(node => ({
			blobId: node.blobId!,
			name: node.name,
			size: node.size,
			type: node.mediaType ?? undefined
		}));
	},

	async pickFolder(config) {
		const [folder] = await pick({
			pickFolder: true,
			writable: config.writable,
			rootFolderId: id(config.rootFolderId),
			folderId: id(config.folderId)
		});
		return folder ? pickedFolder(folder) : undefined;
	},

	saveAs(config, save) {
		const dialog = new SaveDialog(config.name, async (folderId, name) => {
			if (await confirmReplace(folderId, name)) {
				// after the dialog has removed its own mask, because the caller masks it while saving
				setTimeout(() => save({
					folderId: parseInt(folderId),
					name,
					// the caller closes it when the file is saved
					dialog: {
						el: {
							mask: () => dialog.mask(),
							unmask: () => dialog.unmask()
						},
						hide: () => dialog.saved(folderId)
					}
				}));
			}
			return false;
		}, id(config.folderId));
		dialog.show();
	},

	async getFolder(folderId) {
		return pickedFolder(await fileNodeDS.single(folderId + ""));
	},

	async entityFolder(entity, entityId) {
		const {folderId} = await client.jmap("FileNode/entityFolder", {entity, entityId: entityId + ""});
		return pickedFolder(await fileNodeDS.single(folderId));
	}
};
