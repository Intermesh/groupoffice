import {EntityID, Format, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {client, FilesProvider, PickedFolder, PickFilesConfig, principalDS} from "@intermesh/groupoffice-core";
import {downloadUrl, extension, FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
import {PickDialog, PickDialogConfig} from "./PickDialog.js";
import {BrowseWindow} from "./BrowseWindow.js";
import {deleteNodes} from "./DeleteNodes.js";
import {handlerItem, handlerTarget, openNode} from "./FileHandlers.js";
import {treeOfDrop, treeOfFiles, uploadTree} from "./Upload.js";
import {SaveDialog} from "./SaveDialog.js";
import {NewDocumentDialog} from "./NewDocumentDialog.js";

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
		multiSelect: config.multiSelect,
		extensions: (config.extensions ?? "").split(",").map(ext => ext.trim().replace(/^\./, "").toLowerCase()).filter(ext => ext)
	});
}

/**
 * The full path, also with the names of the folders above it that the user may not read. The server finds files and
 * folders by it.
 */
async function pathOf(node: FileNode): Promise<string> {
	return (await client.jmap("FileNode/path", {id: node.id})).path;
}

async function pickedFolder(folder: FileNode): Promise<PickedFolder> {
	return {id: parseInt(folder.id), path: await pathOf(folder)};
}

function notFound() {
	void Window.error(t("The file or folder wasn't found."));
}

/**
 * Find a file by its path, like "users/john/report.pdf"
 */
async function findByPath(path: string): Promise<FileNode> {
	const find = async (filter: Record<string, any>) => (await fileNodeDS.query({filter})).ids;

	const parts = path.split("/").filter(part => part);
	// a folder is at the top level for a user who can't read the folders above it, like "john" of "users/john"
	for (let start = 0; start < parts.length; start++) {
		let ids = await find({isTopLevel: true, name: parts[start]});
		for (let i = start + 1; i < parts.length && ids.length === 1; i++) {
			ids = await find({parentId: ids[0], name: parts[i]});
		}
		// two shared folders can have the same name, and then this doesn't guess
		if (ids.length === 1) {
			return fileNodeDS.single(ids[0]);
		}
	}
	throw new Error("Not found");
}

/**
 * Open a window with a folder
 *
 * @param rootFolderId The user can't leave this folder
 * @param nodeId The subfolder that is opened, or the file that is shown
 * @param details Show the details of the folder too, instead of what's in it
 * @returns Resolves when the user closes it
 */
function browse(rootFolderId: EntityID, nodeId: EntityID, details = false): Promise<void> {
	return new Promise(resolve => {
		const w = new BrowseWindow(rootFolderId, nodeId, details);
		w.on("close", () => resolve());
		w.show();
	});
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
 * What this module does for the other modules, which use it through `files` of GroupOffice core
 */
export const filesProvider: FilesProvider = {

	openFile(fileId) {
		fileNodeDS.single(fileId + "").then(node => openNode(node)).catch(notFound);
	},

	openFileByPath(path) {
		findByPath(path).then(node => openNode(node)).catch(notFound);
	},

	openFolder(folderId, openFolderId) {
		return browse(folderId + "", (openFolderId || folderId) + "");
	},

	inlineUrl(fileId) {
		return downloadUrl({id: fileId + ""}, true);
	},

	downloadUrl(fileId) {
		return downloadUrl({id: fileId + ""});
	},

	async showProperties(nodeId) {
		const node = await fileNodeDS.single(nodeId + "").catch(() => undefined);
		if (!node) {
			notFound();
			return;
		}
		await browse(node.parentId ?? node.id, node.id, true);
	},

	async list(folderId, limit) {
		// a query in a folder that's gone has no error
		const folder = await fileNodeDS.single(folderId + "").catch(() => {
			throw new Error(t("The file or folder wasn't found."));
		});
		const {ids, total} = await fileNodeDS.query({
			filter: {parentId: folder.id, isSystemFile: false},
			sort: [{property: "modified", isAscending: false}],
			limit,
			calculateTotal: true
		});
		const nodes = ids.length ? (await fileNodeDS.get(ids)).list : [];
		nodes.sort((a, b) => ids.indexOf(a.id) - ids.indexOf(b.id));

		return {
			total: total ?? nodes.length,
			records: await Promise.all(nodes.map(async node => ({
				id: node.id,
				name: node.name,
				mtime: node.modified ? Format.dateTime(node.modified) : "",
				extension: isDirectory(node) ? "folder" : extension(node.name),
				musername: node.modifiedBy ? (await principalDS.single(node.modifiedBy).catch(() => undefined))?.name ?? "" : "",
				mayDelete: rightsOf(node, folder).mayDelete,
				...(isDirectory(node) ? {} : {item: handlerItem(node, nodes), target: handlerTarget(node)})
			})))
		};
	},

	async remove(nodeId) {
		const node = await fileNodeDS.single(nodeId + "").catch(() => undefined);
		if (node) {
			await deleteNodes([node]);
		}
	},

	async upload(source, getFolderId) {
		// what's dropped can only be read during the event, so before the folder is made
		const tree = source instanceof DataTransfer ? treeOfDrop(source) : Promise.resolve(treeOfFiles(source));
		await uploadTree(await getFolderId() + "", await tree);
	},

	async pickFiles(config) {
		const nodes = await pickFiles(config);
		if (!nodes.length) {
			return [];
		}
		// they're all in the open folder
		const folder = (await pathOf(nodes[0])).slice(0, -nodes[0].name.length);
		return nodes.map(node => ({
			id: parseInt(node.id),
			name: node.name,
			path: folder + node.name,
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
	},

	async newDocument(source) {
		try {
			const {folderId} = await client.jmap("FileNode/entityFolder", source);
			const dialog = new NewDocumentDialog({folder: await fileNodeDS.single(folderId), source});
			await new Promise<void>(resolve => {
				dialog.on("close", () => resolve());
				dialog.show();
			});
		} catch (e) {
			void Window.error(e);
		}
	}
};
