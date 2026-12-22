import {btn, Button, hr, Menu, menu, t} from "@intermesh/goui";
import {fileShare} from "@intermesh/groupoffice-core";
import {FileNode, isDirectory, rightsOf} from "./Index.js";
import {mayShare, ShareDialog} from "./ShareDialog.js";
import {mayMakeLinks, ShareLinksDialog} from "./ShareLinksDialog.js";

/** The selected files and folders, with the folder that they're in when it's known */
export interface ShareSelection {
	nodes: FileNode[],
	parent?: FileNode
}

function ownButtons({nodes, parent}: ShareSelection): Button[] {
	const buttons: Button[] = [];
	if (nodes.length === 1) {
		const node = nodes[0];
		if (mayShare(node, parent)) {
			buttons.push(btn({
				itemId: "permissions",
				icon: "person_add",
				text: t("Permissions"),
				handler: () => new ShareDialog(node).show()
			}));
		}
		if (mayMakeLinks(node, parent)) {
			buttons.push(btn({
				itemId: "links",
				icon: "link",
				text: t("Share links"),
				handler: () => new ShareLinksDialog(node, parent).show()
			}));
		}
	}
	return buttons;
}

/**
 * The options that modules add, see fileShare of GroupOffice core. There are none for what's in the trash.
 */
function moduleButtons({nodes, parent}: ShareSelection): Button[] {
	if (parent?.role === "trash" || nodes.some(node => node.role === "trash" || node.trashedFrom)) {
		return [];
	}
	return fileShare.buttons(nodes.map(node => ({
		id: node.id,
		name: node.name,
		isFolder: isDirectory(node),
		blobId: node.blobId ?? undefined,
		mediaType: node.mediaType ?? undefined,
		size: node.size,
		mayWrite: rightsOf(node, parent).mayModifyContent
	})));
}

/**
 * Whether there's anything in the "Share" menu for the selection
 */
export function canShare(selection: ShareSelection): boolean {
	return ownButtons(selection).length > 0 || moduleButtons(selection).length > 0;
}

/**
 * The "Share" menu: who has access to a folder, share links, and the options of other modules like "Email files"
 *
 * @param selection Returns the selection when the menu shows
 */
export function shareMenu(selection: () => ShareSelection): Menu {
	const m = menu({
		listeners: {
			beforeshow: () => {
				m.items.clear();
				const s = selection(), own = ownButtons(s), others = moduleButtons(s);
				m.items.add(...own);
				if (own.length && others.length) {
					m.items.add(hr());
				}
				m.items.add(...others);
			}
		}
	});
	return m;
}
