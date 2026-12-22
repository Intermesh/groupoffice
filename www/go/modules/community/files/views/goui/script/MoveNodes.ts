import {t, Window} from "@intermesh/goui";
import {DetailPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
import {showError} from "./Errors.js";
import {deleteNodes} from "./DeleteNodes.js";

/**
 * Whether the user may drop the nodes on a node. The server checks it again, with what the client can't see, like
 * whether a folder would move into itself.
 *
 * @param nodes The nodes that are dragged
 * @param target The node they're dropped on
 * @param parent The folder that the nodes are in, when it's known
 */
export function mayMoveTo(nodes: FileNode[], target: FileNode | undefined, parent?: FileNode): boolean {
	return !!target && isDirectory(target) && nodes.length > 0
		&& (target.role === "trash" || rightsOf(target).mayAddChildren)
		&& nodes.every(node => node.id !== target.id && node.parentId !== target.id && !node.role && rightsOf(node, parent).mayDelete);
}

/**
 * Move files and folders to another folder. What's dropped on the trash is deleted, which asks for a confirmation. When
 * the folder has a file or folder with the same name, the user can move it with a number in its name.
 *
 * @param nodes The nodes to move
 * @param target The folder they go to
 * @param detail The panel that may show one of the nodes. It's emptied, as the node leaves the folder.
 */
export async function moveNodes(nodes: FileNode[], target: FileNode, detail: DetailPanel<FileNode>) {
	if (target.role === "trash") {
		await deleteNodes(nodes, detail);
		return;
	}

	const move = async (moving: FileNode[]) => {
		const results = await Promise.allSettled(moving.map(node => fileNodeDS.update(node.id, {parentId: target.id})));
		return results.flatMap((result, i) => result.status === "rejected" ? [{node: moving[i], error: result.reason}] : []);
	};

	if (nodes.some(node => node.id === detail.entity?.id)) {
		detail.reset();
	}

	const failed = await move(nodes);
	const taken = failed.filter(({error}) => error?.type === "alreadyExists").map(({node}) => node);
	const errors = failed.filter(({error}) => error?.type !== "alreadyExists");

	if (taken.length && await Window.confirm(t("The folder has an item with the same name already. Do you want to move the item with a number in its name?"))) {
		fileNodeDS.setParams = {onExists: "rename"};
		errors.push(...await move(taken));
	}
	if (errors.length) {
		void showError(errors[0].error);
	}
}

/**
 * Ask for a new name of a file or folder
 */
export async function renameNode(node: FileNode) {
	const input = await Window.prompt({title: t("Rename"), inputLabel: t("Name"), defaultValue: node.name});
	// the server only takes composed characters, and macOS can give an "e" and its accent separately
	const name = input?.trim().normalize("NFC");
	if (!name || name === node.name) {
		return;
	}
	try {
		await fileNodeDS.update(node.id, {name});
	} catch (e: any) {
		void showError(e.type === "alreadyExists" ? t("A file or folder with this name exists already.") : e);
	}
}
