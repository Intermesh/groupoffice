import {btn, Button, comp, Component, EntityID, form, t, tbar, Window} from "@intermesh/goui";
import {FileNode, fileNodeDS, isDirectory} from "./Index.js";
import {FileTable} from "./FileTable.js";
import {addFolder, folderName, folderPath, FolderTree} from "./FolderTree.js";

export interface FolderDialogConfig {
	title: string,
	/** The folder that is opened. The last used folder, or else the home folder, when not given. */
	folderId?: EntityID,
	/** The user can't leave this folder and its subfolders */
	rootFolderId?: EntityID,
	multiSelect?: boolean,
	/** Only show folders */
	foldersOnly?: boolean
}

/**
 * A dialog to browse through the folders, with the fields and buttons of a subclass at the bottom
 */
export abstract class FolderDialog extends Window {
	/** The folder that was used last, which the next dialog starts in */
	private static lastFolderId?: EntityID;

	protected readonly fileTable: FileTable;
	protected folder?: FileNode;
	private readonly folderTree: FolderTree;
	private opening = 0;
	private readonly breadcrumb: Component;
	private readonly addFolderButton: Button;

	protected constructor(private readonly config: FolderDialogConfig) {
		super();
		this.title = config.title;
		this.cls = "files-save-dialog";
		this.width = 900;
		this.height = 640;
		this.modal = true;
		this.resizable = true;
		this.maximizable = true;

		this.folderTree = new FolderTree({onOpen: (id) => void this.openFolder(id), withTrash: false});

		this.fileTable = new FileTable();
		if (config.foldersOnly) {
			this.fileTable.store.setFilter("type", {nodeType: "Directory"});
		}
		this.fileTable.rowSelectionConfig = {
			multiSelect: config.multiSelect ?? false,
			listeners: {
				selectionchange: ({selected}) => this.onSelect(selected.map(row => row.record as FileNode))
			}
		};
		this.fileTable.on("rowdblclick", ({target, storeIndex}) => {
			const node = target.store.get(storeIndex)!;
			if (isDirectory(node)) {
				void this.openFolder(node.id);
			} else {
				this.onOpenFile(node);
			}
		});

		this.items.add(form({
				cls: "vbox",
				flex: 1,
				handler: () => void this.submit()
			},
			comp({cls: "files-save-panels", flex: 1},
				comp({cls: "files-save-tree scroll", hidden: !!config.rootFolderId}, this.folderTree),
				comp({cls: "vbox bg-lowest files-save-folder"},
					tbar({cls: "border-bottom"},
						this.breadcrumb = comp({cls: "hbox files-breadcrumb", flex: 1}),
						this.addFolderButton = btn({
							type: "button",
							icon: "create_new_folder",
							title: t("New folder"),
							disabled: true,
							handler: () => void this.addFolder()
						})
					),
					comp({cls: "scroll", flex: 1}, this.fileTable)
				)
			),
			tbar({cls: "border-top"}, ...this.createFooter())
		));

		this.on("render", () => void this.start());
	}

	/** The components at the bottom. It's called by the constructor, before the properties of the subclass are set. */
	protected abstract createFooter(): Component[];

	/** The open folder has changed, and nothing is selected in it */
	protected abstract onFolder(folder: FileNode): void;

	protected abstract onSelect(nodes: FileNode[]): void;

	protected abstract submit(): Promise<void>;

	/** The user double-clicks a file */
	protected onOpenFile(_node: FileNode) {
	}

	/** The user is done, so the next dialog starts in this folder */
	protected remember(folderId: EntityID) {
		if (!this.config.rootFolderId) {
			FolderDialog.lastFolderId = folderId;
		}
	}

	private async start() {
		const {rootFolderId, folderId} = this.config;
		if (rootFolderId) {
			if (!(folderId && folderId !== rootFolderId && await this.openFolder(folderId)) && !await this.openFolder(rootFolderId)) {
				void Window.error(t("Not found"));
			}
			return;
		}

		await this.folderTree.store.load();
		for (const id of [folderId, FolderDialog.lastFolderId, this.folderTree.store.find(r => r.id === "home")?.folderId]) {
			if (id && await this.openFolder(id)) {
				return;
			}
		}
	}

	/**
	 * @returns False when the folder can't be opened, because it was deleted for example
	 */
	private async openFolder(id: EntityID): Promise<boolean> {
		const opening = ++this.opening;
		const folder = await fileNodeDS.single(id).catch(() => undefined);
		if (!folder || !isDirectory(folder)) {
			return false;
		}
		let path = await folderPath(folder);
		const root = this.config.rootFolderId;
		if (root) {
			const index = path.findIndex(node => node.id === root);
			if (index === -1) {
				return false;
			}
			path = path.slice(index);
		}

		// the user has opened another folder in the meantime
		if (opening !== this.opening) {
			return true;
		}

		this.folder = folder;
		this.addFolderButton.disabled = !folder.myRights?.mayAddChildren;
		this.onFolder(folder);
		this.breadcrumb.items.replace(...path.map((node, i) => btn({
			type: "button",
			text: folderName(node),
			cls: i === path.length - 1 ? "files-breadcrumb-current" : undefined,
			handler: () => void this.openFolder(node.id)
		})));

		await this.fileTable.openFolder(id);
		return true;
	}

	private async addFolder() {
		const id = await addFolder(this.folder!.id);
		if (id) {
			void this.folderTree.store.reload();
			await this.openFolder(id);
		}
	}
}
