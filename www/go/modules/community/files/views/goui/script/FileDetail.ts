import {btn, Button, comp, Component, DescriptionList, dl, Form, form, Format, h3, Menu, menu, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {
	addbutton,
	CustomFieldDetailFieldset,
	customFields,
	DetailPanel,
	fileHandlers,
	FilePreviewPanel,
	filePreviews,
	linkbrowsebutton,
	matchesFieldSetFilter,
	modules,
	principalDS
} from "@intermesh/groupoffice-core";
import {CommentsPanel} from "@intermesh/community-comments";
import {FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
import {nodeIcon} from "./FileTable.js";
import {handlerItem, handlerTarget, openNode} from "./FileHandlers.js";
import {deleteNodes} from "./DeleteNodes.js";
import {restoreNodes} from "./RestoreNodes.js";
import {renameNode} from "./MoveNodes.js";
import {isExpired, mayEditProperties, PropertiesDialog} from "./PropertiesDialog.js";
import {FileVersions} from "./FileVersions.js";
import {canShare, shareMenu} from "./ShareMenu.js";
import {actionButtons} from "./FileActionButtons.js";

/**
 * The properties of the selected file or folder, with its actions
 */
export class FileDetail extends DetailPanel<FileNode> {
	private header: Component;
	private preview: FilePreviewPanel;
	private list: DescriptionList;
	/** The custom fields */
	private form: Form;
	private fieldSets: {fieldSet: CustomFieldDetailFieldset, cmp: Component}[];
	private versions: FileVersions;
	private openButton: Button;
	private openWithButton: Button;
	private favoriteButton: Button;
	private restoreButton: Button;
	private shareButton: Button;
	private parentFolder?: FileNode;
	/** The buttons of the actions of other modules, for the entity that's shown */
	private actions: Button[] = [];
	private moreMenu: Menu;
	private renameButton: Button;
	private propertiesButton: Button;
	private deleteButton: Button;

	constructor() {
		super("FileNode");

		// a field set hides itself when it's empty, so the component around it is hidden when it isn't for this node
		this.fieldSets = customFields.getFieldSets(this.entityName).map(fs => {
			const fieldSet = new CustomFieldDetailFieldset(fs);
			return {fieldSet, cmp: comp({}, fieldSet)};
		});

		this.scroller.items.add(
			comp({cls: "card"},
				this.header = comp({cls: "pad hbox gap files-detail-header"}),
				this.preview = new FilePreviewPanel(filePreviews),
				this.list = dl({cls: "pad files-detail-list"})
			),
			this.form = form({}, ...this.fieldSets.map(fs => fs.cmp)),
			this.versions = new FileVersions()
		);
		if (modules.isAvailable("community", "comments")) {
			this.scroller.items.add(new CommentsPanel(this.entityName));
		}
		this.addLinks();

		this.toolbar.items.add(
			this.restoreButton = btn({
				icon: "restore_from_trash",
				text: t("Restore"),
				hidden: true,
				handler: () => {
					void restoreNodes([this.entity!], this);
				}
			}),
			this.shareButton = btn({
				icon: "share",
				title: t("Share"),
				hidden: true,
				menu: shareMenu(() => ({nodes: this.entity ? [this.entity] : [], parent: this.parentFolder}))
			}),
			this.openButton = btn({
				icon: "open_in_new",
				title: t("Open"),
				// the default program of the user. "Open with" has the others, and the download.
				handler: () => openNode(this.entity!)
			}),
			addbutton(),
			linkbrowsebutton(),
			btn({
				icon: "more_vert",
				menu: this.moreMenu = menu({},
					this.openWithButton = btn({
						icon: "open_in_new",
						text: t("Open with"),
						// the programs that open the file, see the file handlers of GroupOffice core
						menu: fileHandlers.openWithMenu(
							() => this.entity && !isDirectory(this.entity) ? handlerItem(this.entity) : undefined,
							() => this.entity && !isDirectory(this.entity) ? handlerTarget(this.entity) : undefined
						)
					}),
					this.favoriteButton = btn({
						icon: "star",
						text: t("Add to favorites"),
						handler: () => void this.toggleFavorite()
					}),
					"-",
					this.renameButton = btn({
						icon: "edit",
						text: t("Rename"),
						handler: () => void renameNode(this.entity!)
					}),
					this.propertiesButton = btn({
						icon: "info",
						text: t("Properties"),
						handler: () => new PropertiesDialog(this.entity!).show()
					}),
					this.deleteButton = btn({
						icon: "delete",
						text: t("Delete"),
						handler: () => {
							void deleteNodes([this.entity!], this);
						}
					})
				)
			})
		);

		this.on("load", ({entity}) => void this.showNode(entity));
		// a video that plays stops
		this.on("reset", () => void this.preview.showFile());
	}

	private async showNode(node: FileNode) {
		this.title = node.name;
		const directory = isDirectory(node);

		this.header.items.replace(
			comp({cls: "files-detail-icon", html: nodeIcon(node)}),
			h3({flex: 1, text: node.name})
		);

		this.fieldSets.forEach(({fieldSet, cmp}) => cmp.hidden = !matchesFieldSetFilter(fieldSet.fieldSet, node));
		this.form.value = {customFields: node.customFields ?? {}};

		void this.preview.showFile(directory ? undefined : handlerItem(node), directory ? undefined : handlerTarget(node));

		const records: [string, string][] = [];
		if (node.trashedFrom) {
			const {path, deletedBy, deletedAt} = node.trashedFrom;
			if (path.length) {
				records.push([t("Original location"), path.map(folder => folder.role === "home" ? t("My files") : folder.name).join(" / ")]);
			}
			records.push([t("Deleted at"), Format.dateTime(deletedAt)]);
			const deleter = deletedBy ? await principalDS.single(deletedBy).catch(() => undefined) : undefined;
			if (deleter) {
				records.push([t("Deleted by"), deleter.name]);
			}
		}
		if (!directory) {
			records.push([t("Size"), Format.fileSize(node.size ?? 0)]);
			if (node.mediaType) {
				records.push([t("Type"), node.mediaType]);
			}
		}
		if (node.modified) {
			records.push([t("Modified at"), Format.dateTime(node.modified)]);
		}
		if (node.modifiedBy) {
			const modifier = await principalDS.single(node.modifiedBy).catch(() => undefined);
			if (modifier) {
				records.push([t("Modified by"), modifier.name]);
			}
		}
		if (node.created) {
			records.push([t("Created at"), Format.dateTime(node.created)]);
		}
		if (node.expiresAt) {
			records.push([t("Content expires at"), Format.date(node.expiresAt) + (isExpired(node) ? " (" + t("Expired").toLowerCase() + ")" : "")]);
		}
		if (node.comment) {
			records.push([t("Description"), node.comment]);
		}
		this.list.records = records;

		this.openButton.hidden = directory;
		this.openWithButton.hidden = directory;
		// favourites are folders, outside the trash
		this.favoriteButton.hidden = !directory || node.role === "trash";
		this.favoriteButton.text = node.isFavorite ? t("Remove from favorites") : t("Add to favorites");
		this.favoriteButton.icon = node.isFavorite ? "star_border" : "star";
		// both depend on the folder it's in. What's in a folder in the trash comes back with that folder.
		this.restoreButton.hidden = this.shareButton.hidden = true;
		this.setActions([]);
		this.renameButton.disabled = this.propertiesButton.disabled = this.deleteButton.disabled = true;
		const parent = node.parentId ? await fileNodeDS.single(node.parentId).catch(() => undefined) : undefined;
		if (this.entity?.id === node.id) {
			this.restoreButton.hidden = parent?.role !== "trash";
			this.parentFolder = parent;
			this.shareButton.hidden = !canShare({nodes: [node], parent});
			this.setActions(actionButtons({nodes: [node], parent}));
			const rights = rightsOf(node, parent);
			// what's in the trash gets its old name back when it's restored
			this.renameButton.disabled = !rights.mayRename || !!node.role || parent?.role === "trash";
			this.propertiesButton.disabled = !mayEditProperties(node, parent);
			this.deleteButton.disabled = !rights.mayDelete || !!node.role;
			void this.versions.load(directory ? undefined : node, rights.mayModifyContent && !node.trashedFrom);
		}
	}

	/**
	 * Show the actions of other modules after "Open with"
	 */
	private setActions(buttons: Button[]) {
		this.moreMenu.items.remove(...this.actions);
		this.actions = buttons;
		this.moreMenu.items.insert(1, ...buttons);
	}

	/**
	 * Add the folder to the favourites of the user, or remove it. Read permission is enough.
	 */
	private async toggleFavorite() {
		const node = this.entity!;
		try {
			// a removed favourite forgets its name, like in the email module
			await fileNodeDS.update(node.id, node.isFavorite ? {isFavorite: false, favoriteName: null} : {isFavorite: true});
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}
}
