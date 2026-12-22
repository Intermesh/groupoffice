import {btn, checkbox, CheckboxField, comp, Component, EntityID, t, tbar, Window} from "@intermesh/goui";
import {AclLevel, client, sharepanel, SharePanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
import {showError} from "./Errors.js";
import {folderName} from "./FolderTree.js";

/**
 * Whether the user may choose who has access to a node. Only folders have permissions, their files have the same. The
 * folder of an item, like a contact, has the permissions of that item.
 *
 * @param node
 * @param parent The folder that it's in, when it's known
 */
export function mayShare(node: FileNode, parent?: FileNode): boolean {
	return isDirectory(node) && node.role !== "trash" && parent?.role !== "trash" && !node.trashedFrom && rightsOf(node).mayShare;
}

/**
 * Who may read, change or manage a folder. A folder has the permissions of the folder that it's in, until it gets its
 * own.
 */
export class ShareDialog extends Window {
	private readonly ownField: CheckboxField;
	private readonly inheritText: Component;
	private readonly sharePanel: SharePanel;
	private hadOwnAcl = false;

	constructor(private readonly node: FileNode) {
		super();
		this.title = t("Share") + ": " + folderName(node);
		this.width = 600;
		this.height = 640;
		this.modal = true;
		this.resizable = true;
		this.maximizable = true;

		this.items.add(
			// a folder at the top level, and a home folder, always have their own permissions
			comp({cls: "pad", hidden: !node.parentId || node.role === "home"},
				this.ownField = checkbox({
					type: "switch",
					label: t("Own permissions for this folder"),
					listeners: {
						change: () => this.showPermissions()
					}
				})
			),
			this.inheritText = comp({cls: "pad", flex: 1, text: t("This folder has the same permissions as the folder that it's in.")}),
			this.sharePanel = sharepanel({flex: 1, hidden: true}),
			tbar({cls: "border-top"},
				"->",
				btn({
					cls: "filled primary",
					text: t("Save"),
					handler: () => void this.save()
				})
			)
		);

		this.on("render", () => void this.load());
	}

	private async load() {
		this.mask();
		try {
			// not from the cache, as the permissions of a folder above it may have changed
			const {list} = await client.jmap("FileNode/get", {ids: [this.node.id], properties: ["id", "acl", "hasOwnAcl"]});
			const acl: Record<EntityID, number> = {...list[0].acl};
			this.hadOwnAcl = list[0].hasOwnAcl;

			const levels = [
				{value: "", name: ""},
				{value: AclLevel.READ, name: t("Read")},
				{value: AclLevel.WRITE, name: t("Write")},
				{value: AclLevel.DELETE, name: t("Delete")},
				{value: AclLevel.MANAGE, name: t("Manage")}
			];
			if (Object.values(acl).includes(AclLevel.CREATE)) {
				// from the old files module. For files it's the same as read.
				levels.splice(2, 0, {value: AclLevel.CREATE, name: t("Create")});
			}
			this.sharePanel.levels = levels;
			this.sharePanel.setEntity("FileNode", this.node.id);
			this.sharePanel.value = acl;
			this.ownField.value = this.hadOwnAcl;
			this.showPermissions();
			this.sharePanel.load();
		} catch (e) {
			void showError(e);
		} finally {
			this.unmask();
		}
	}

	private showPermissions() {
		this.sharePanel.hidden = !this.ownField.value;
		this.inheritText.hidden = !!this.ownField.value;
	}

	private async save() {
		const own = !!this.ownField.value;
		this.mask();
		try {
			if (own) {
				await fileNodeDS.update(this.node.id, {acl: this.sharePanel.value as FileNode["acl"]});
			} else if (this.hadOwnAcl) {
				await fileNodeDS.update(this.node.id, {hasOwnAcl: false});
			}
			this.close();
		} catch (e) {
			void showError(e);
		} finally {
			this.unmask();
		}
	}
}
