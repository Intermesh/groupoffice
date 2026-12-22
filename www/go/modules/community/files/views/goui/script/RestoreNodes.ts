import {EntityID, t, Window} from "@intermesh/goui";
import {client, DetailPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS} from "./Index.js";
import {showError} from "./Errors.js";

interface RestoreError {
	/** "alreadyExists" when the original folder has a file or folder with the name */
	type: string,
	description?: string
}

async function restore(ids: EntityID[], onExists: "rename" | null): Promise<Record<EntityID, RestoreError>> {
	return (await client.jmap("FileNode/restore", {ids, onExists})).notRestored ?? {};
}

/**
 * Move files and folders from the trash back to the folder they were deleted from. When that folder has one with the
 * same name now, the user can restore it with a number in its name.
 *
 * @param nodes The selected nodes, which are in the trash itself, not in a folder there
 * @param detail The panel that may show one of the nodes. It's emptied, as the node leaves the trash.
 */
export async function restoreNodes(nodes: FileNode[], detail: DetailPanel<FileNode>) {
	if (!nodes.length) {
		return;
	}

	try {
		const failed = await restore(nodes.map(node => node.id), null);
		const taken = nodes.filter(node => failed[node.id]?.type === "alreadyExists").map(node => node.id);
		const errors = Object.values(failed).filter(error => error.type !== "alreadyExists");

		if (taken.length && await Window.confirm(t("The original folder has an item with the same name already. Do you want to restore the item with a number in its name?"))) {
			const failedAgain = await restore(taken, "rename");
			errors.push(...Object.values(failedAgain));
			for (const id of taken) {
				delete failed[id];
			}
			Object.assign(failed, failedAgain);
		}

		if (nodes.some(node => node.id === detail.entity?.id && !failed[node.id])) {
			detail.reset();
		}
		if (errors.length) {
			void showError(errors[0]);
		}
	} catch (e) {
		void showError(e);
	} finally {
		// the method isn't a FileNode/set, so the data source doesn't know what changed
		void fileNodeDS.updateFromServer();
	}
}
