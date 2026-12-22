import {EntityID, Notifier, t, Window} from "@intermesh/goui";
import type {INotification} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {fileNodeDS, TYPE_DIRECTORY, TYPE_FILE} from "./Index.js";
import {showError} from "./Errors.js";

/**
 * Files to upload, with the folders that they're in
 */
export interface UploadTree {
	/** The path of a file has the names of its folders, so it's empty for a file that isn't in one */
	files: {file: File, path: string[]}[],
	/** The paths of all folders, also the empty ones */
	folders: string[][],
	/** The names of the files that the browser couldn't read */
	unreadable: string[]
}

/** This many files are uploaded at the same time */
const PARALLEL = 3;

/** This many names of failed files are shown */
const MAX_NAMES = 5;

/** Files that operating systems put in folders themselves */
const SYSTEM_FILES = [".ds_store", "thumbs.db", "desktop.ini"];

/** Names from a Mac have accents as separate characters, which the server doesn't accept */
const normalize = (name: string) => name.normalize("NFC");

/**
 * The files of a folder picker
 */
export function treeOfFiles(files: File[]): UploadTree {
	const folders: Record<string, string[]> = {};
	return {
		files: files.map(file => {
			const path = file.webkitRelativePath.split("/").slice(0, -1).map(normalize);
			for (let depth = 1; depth <= path.length; depth++) {
				folders[path.slice(0, depth).join("/")] = path.slice(0, depth);
			}
			return {file, path};
		}),
		folders: Object.values(folders),
		unreadable: []
	};
}

/**
 * The files and folders that were dropped. Call it in the event handler, as the browser empties the event after it.
 */
export async function treeOfDrop(data: DataTransfer): Promise<UploadTree> {
	const entries = Array.from(data.items)
		.filter(item => item.kind === "file")
		.map(item => item.webkitGetAsEntry())
		.filter(entry => entry !== null);
	if (!entries.length) {
		return treeOfFiles(Array.from(data.files));
	}

	const tree: UploadTree = {files: [], folders: [], unreadable: []};
	const read = async (entry: FileSystemEntry, path: string[]): Promise<void> => {
		try {
			if (entry.isFile) {
				const file = await new Promise<File>((resolve, reject) => (entry as FileSystemFileEntry).file(resolve, reject));
				tree.files.push({file, path});
				return;
			}
			const folder = [...path, normalize(entry.name)];
			tree.folders.push(folder);
			const reader = (entry as FileSystemDirectoryEntry).createReader();
			// it gives the entries in parts, and an empty one at the end
			for (;;) {
				const part = await new Promise<FileSystemEntry[]>((resolve, reject) => reader.readEntries(resolve, reject));
				if (!part.length) {
					break;
				}
				for (const child of part) {
					await read(child, folder);
				}
			}
		} catch (e) {
			console.error(e);
			tree.unreadable.push(entry.name);
		}
	};
	for (const entry of entries) {
		await read(entry, []);
	}
	return tree;
}

/**
 * Upload files and folders to a folder
 *
 * Names that are taken get a number, like "report (1).pdf". That goes for a folder too: its files are never mixed with
 * those of a folder that's there already. One notification shows the progress, and closing it stops the upload.
 */
export async function uploadTree(folderId: EntityID, tree: UploadTree) {
	const files = tree.files.filter(({file, path}) => !path.length || !SYSTEM_FILES.includes(file.name.toLowerCase()));
	const failed = [...tree.unreadable];
	let reason: any;

	const abort = new AbortController();
	const total = Math.max(1, files.reduce((sum, {file}) => sum + file.size, 0));
	const loaded = new Map<File, number>();
	const notification: INotification = {
		category: "progress",
		icon: {name: "upload"},
		title: t("Uploading..."),
		text: files.length === 1 ? files[0].file.name : t("{count} files").replace("{count}", String(files.length)),
		onClose: () => abort.abort()
	};
	const showProgress = () => {
		// the notification goes when it's complete, which is after the last file is saved
		const sum = Array.from(loaded.values()).reduce((a, b) => a + b, 0);
		notification.onProcessed?.(Math.min(sum, total * 0.99), total);
	};
	if (files.length) {
		Notifier.notify(notification);
	}

	try {
		// the folders, from the top down
		const folderIds: Record<string, EntityID> = {"": folderId};
		for (const path of [...tree.folders].sort((a, b) => a.length - b.length)) {
			if (abort.signal.aborted) {
				return;
			}
			const parentId = folderIds[path.slice(0, -1).join("/")];
			if (!parentId) {
				// the folder that it's in failed
				continue;
			}
			try {
				fileNodeDS.setParams = {onExists: "rename"};
				const folder = await fileNodeDS.create({"@type": TYPE_DIRECTORY, parentId, name: path[path.length - 1]});
				folderIds[path.join("/")] = folder.id;
			} catch (e) {
				reason ??= e;
				failed.push(path.join("/"));
			}
		}

		const queue = [...files];
		const work = async () => {
			for (let next = queue.shift(); next && !abort.signal.aborted; next = queue.shift()) {
				const {file, path} = next;
				const parentId = folderIds[path.join("/")];
				if (!parentId) {
					failed.push(file.name);
					continue;
				}
				try {
					const blob = await client.upload(file, {
						silent: true,
						signal: abort.signal,
						onProgress: (bytes) => {
							loaded.set(file, bytes);
							showProgress();
						}
					});
					fileNodeDS.setParams = {onExists: "rename"};
					await fileNodeDS.create({
						"@type": TYPE_FILE,
						parentId,
						name: normalize(file.name),
						blobId: blob.id,
						mediaType: file.type || null
					});
				} catch (e: any) {
					if (e?.name === "AbortError") {
						return;
					}
					reason ??= e;
					failed.push(file.name);
					if (e?.type === "overQuota") {
						// the others don't fit either
						failed.push(...queue.splice(0).map(({file}) => file.name));
					}
				}
				loaded.set(file, file.size);
				showProgress();
			}
		};
		await Promise.all(Array.from({length: PARALLEL}, work));
	} finally {
		// complete, so it's removed without stopping anything
		notification.onClose = undefined;
		notification.onProcessed?.(total, total);
	}

	if (failed.length) {
		showFailed(failed, reason);
	}
}

function showFailed(names: string[], reason: any) {
	const lines = [
		t("These files or folders weren't uploaded:"),
		...names.slice(0, MAX_NAMES)
	];
	if (names.length > MAX_NAMES) {
		lines.push(t("and {count} more").replace("{count}", String(names.length - MAX_NAMES)));
	}
	if (reason) {
		lines.push("", reason.type === "overQuota"
			? t("There is not enough disk space for this file")
			: Window.prepareErrorMessage(reason));
	}
	void showError(lines.join("\n"));
}
