import {EntityID, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {client, DetailPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS} from "./Index.js";

/**
 * Whether one of the nodes is in the trash, also when it's in a folder there
 */
async function anyInTrash(nodes: FileNode[], trashId: EntityID): Promise<boolean> {
	const parentIds = new Set(nodes.map(node => node.parentId).filter(id => id !== null));
	for (const parentId of parentIds) {
		if (parentId === trashId || (await fileNodeDS.query({filter: {descendantId: parentId}})).ids.includes(trashId)) {
			return true;
		}
	}
	return false;
}

/**
 * Delete files and folders after the user confirmed it: they move to the trash, and what's in the trash already is
 * deleted for good
 *
 * @param nodes The selected nodes, which are in the same folder
 * @param detail The panel that may show one of the nodes. It's emptied, as the node leaves the folder.
 */
export async function deleteNodes(nodes: FileNode[], detail?: DetailPanel<FileNode>) {
	if (!nodes.length) {
		return;
	}

	try {
		const trashId: EntityID = (await client.jmap("FileNode/trashFolder", {})).folderId;
		const permanent = await anyInTrash(nodes, trashId);

		const confirmed = await Window.confirm(permanent
			? t("Are you sure you want to permanently delete the selected items? This can't be undone.")
			: t("Are you sure you want to move the selected items to the trash?"));
		if (!confirmed) {
			return;
		}

		const shownId = detail?.entity?.id;
		if (nodes.some(node => node.id === shownId)) {
			// before the change, otherwise the panel loads the node again from the trash
			detail!.reset();
		}

		if (permanent) {
			// with what's in the folders
			fileNodeDS.setParams = {onDestroyRemoveChildren: true};
		}
		const results = await Promise.allSettled<unknown>(nodes.map(node => permanent
			? fileNodeDS.destroy(node.id)
			: fileNodeDS.update(node.id, {parentId: trashId})
		));

		const failed = results.find(result => result.status === "rejected");
		if (failed) {
			void Window.error(failed.reason);
		}
	} catch (e) {
		void Window.error(e);
	}
}
