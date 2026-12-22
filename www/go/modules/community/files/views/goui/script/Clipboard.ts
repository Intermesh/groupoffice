import {Observable, ObservableEventMap, t, Window} from "@intermesh/goui";
import {client, DetailPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
import {showError} from "./Errors.js";
import {moveNodes} from "./MoveNodes.js";

export interface ClipboardEventMap extends ObservableEventMap {
	/** Fires when files are cut or copied, and when the clipboard is empty again */
	change: {}
}

interface SetError {
	type: string,
	description?: string
}

/**
 * Copy files and folders to a folder, on the server. In the folder that they're in, the copies get a number in their
 * name. In another folder the user can choose that when a name is taken.
 */
async function copyNodes(nodes: FileNode[], target: FileNode) {
	const copy = async (copying: FileNode[], onExists: "rename" | null) => {
		const create = Object.fromEntries(copying.map(node => [node.id, {id: node.id, parentId: target.id}]));
		const {notCreated} = await client.jmap("FileNode/copy", {create, onExists});
		return Object.entries((notCreated ?? {}) as Record<string, SetError>);
	};

	try {
		const [here, elsewhere] = [
			nodes.filter(node => node.parentId === target.id),
			nodes.filter(node => node.parentId !== target.id)
		];
		const failed = [
			...here.length ? await copy(here, "rename") : [],
			...elsewhere.length ? await copy(elsewhere, null) : []
		];
		const taken = failed.filter(([, error]) => error.type === "alreadyExists").map(([id]) => id);
		const errors = failed.filter(([, error]) => error.type !== "alreadyExists");

		if (taken.length && await Window.confirm(t("The folder has an item with the same name already. Do you want to copy the item with a number in its name?"))) {
			errors.push(...await copy(nodes.filter(node => taken.includes(node.id)), "rename"));
		}
		if (errors.length) {
			void showError(errors[0][1]);
		}
	} catch (e) {
		void showError(e);
	} finally {
		// the method isn't a FileNode/set, so the data source doesn't know what changed
		void fileNodeDS.updateFromServer();
	}
}

/**
 * The files and folders that the user cut or copied, to paste in another folder. It's the clipboard of the files module,
 * not that of the computer.
 */
export class Clipboard extends Observable<ClipboardEventMap> {
	private nodes: FileNode[] = [];
	private isCut = false;

	public cut(nodes: FileNode[]) {
		this.set(nodes, true);
	}

	public copy(nodes: FileNode[]) {
		this.set(nodes, false);
	}

	private set(nodes: FileNode[], isCut: boolean) {
		this.nodes = nodes;
		this.isCut = isCut;
		this.fire("change", {});
	}

	public isEmpty() {
		return !this.nodes.length;
	}

	/**
	 * Whether there's something to paste in a folder. The server checks it again.
	 */
	public mayPasteIn(target: FileNode | undefined): boolean {
		if (this.isEmpty() || !target || !isDirectory(target) || target.role === "trash" || !rightsOf(target).mayAddChildren) {
			return false;
		}
		// the rights to take the nodes from their folder were checked when they were cut
		return !this.isCut || this.nodes.every(node => node.id !== target.id && node.parentId !== target.id);
	}

	/**
	 * What was cut moves to the folder and can be pasted once. What was copied can be pasted again.
	 *
	 * @param target The folder
	 * @param detail The panel that may show one of the nodes, see {@link moveNodes}
	 */
	public async paste(target: FileNode, detail: DetailPanel<FileNode>) {
		if (!this.mayPasteIn(target)) {
			return;
		}
		const nodes = this.nodes;
		if (this.isCut) {
			this.set([], false);
			await moveNodes(nodes, target, detail);
		} else {
			await copyNodes(nodes, target);
		}
	}
}

/**
 * Whether the user may take the nodes out of their folder
 *
 * @param nodes
 * @param parent The folder that they're in, when it's known
 */
export function mayCut(nodes: FileNode[], parent?: FileNode): boolean {
	return nodes.length > 0 && nodes.every(node => !node.role && rightsOf(node, parent).mayDelete);
}

/**
 * Whether the nodes can be copied: all but the trash
 */
export function mayCopy(nodes: FileNode[]): boolean {
	return nodes.length > 0 && nodes.every(node => node.role !== "trash");
}
