import {
	browser,
	btn,
	Button,
	comp,
	Component,
	EntityID,
	h4,
	menu,
	mstbar,
	router,
	SearchButton,
	searchbtn,
	selectmodebtn,
	tbar,
	Window
} from "@intermesh/goui";
import {t} from "./Translate.js";
import {client, emptystate, MainThreeColumnPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
import {FileTable} from "./FileTable.js";
import {addFolder, folderPath, FolderTree, FolderTreeRecord} from "./FolderTree.js";
import {mayEditProperties, PropertiesDialog} from "./PropertiesDialog.js";
import {PathBar} from "./PathBar.js";
import {FileDetail} from "./FileDetail.js";
import {openNode} from "./FileHandlers.js";
import {deleteNodes} from "./DeleteNodes.js";
import {restoreNodes} from "./RestoreNodes.js";
import {mayMoveTo, moveNodes, renameNode} from "./MoveNodes.js";
import {Clipboard, mayCopy, mayCut} from "./Clipboard.js";
import {treeOfDrop, treeOfFiles, UploadTree, uploadTree} from "./Upload.js";
import {canShare, shareMenu} from "./ShareMenu.js";
import {actionButtons} from "./FileActionButtons.js";
import {templatesMenu} from "./Templates.js";
import {NewDocumentDialog} from "./NewDocumentDialog.js";

/** Files and folders can be dragged between the table and the tree */
const DRAG_GROUP = "files-nodes";

export interface FilesPanelConfig {
	/** Only show this folder and its subfolders, without the tree. For use in a window. */
	rootFolderId: EntityID,
	/** Called with the folder that is opened */
	onFolder: (folder: FileNode) => void
}

/**
 * The folders in a tree, the content of the open folder in a table, and the selected node in the
 * detail panel
 */
export class FilesPanel extends MainThreeColumnPanel<Component, Component, FileDetail> {
	private folderTree!: FolderTree;
	private fileTable!: FileTable;
	private pathBar!: PathBar;
	private searchButton!: SearchButton;
	private addFolderButton!: Button;
	private newDocumentButton!: Button;
	private uploadButton!: Button;
	private uploadFolderButton!: Button;
	private restoreButton!: Button;
	private pasteButton!: Button;
	private cutButton!: Button;
	private shareButton!: Button;
	private clipboard = new Clipboard();
	private folderId?: EntityID;
	private folder?: FileNode;
	private reloadTimeout?: any;
	/** The ID in the address, as far as this panel knows: another one is still to be opened */
	private routeId?: EntityID;

	/**
	 * @param config For use in a window. The route isn't changed then.
	 */
	constructor(private readonly config?: FilesPanelConfig) {
		super(config ? "files-browse" : "files");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		if (config) {
			// without the tree and its splitter, whatever the saved state says
			this.west.stateId = undefined;
			this.west.hidden = true;
			this.items.get(1)!.hidden = true;
		}

		this.on("render", async () => {
			if (this.config) {
				return;
			}
			await this.folderTree.store.load();
			if (!this.folderId) {
				const home = this.folderTree.store.find(r => r.id === "home") as FolderTreeRecord | undefined;
				if (home?.folderId) {
					void this.openFolder(home.folderId);
				}
			}
		});

		// a new favourite, or a folder that was added, renamed or deleted
		const onChange = () => {
			clearTimeout(this.reloadTimeout);
			this.reloadTimeout = setTimeout(() => {
				if (!this.config) {
					void this.folderTree.store.reload();
				}
				void this.refreshFolder();
			}, 500);
		};
		fileNodeDS.on("change", onChange);
		this.on("remove", () => {
			clearTimeout(this.reloadTimeout);
			fileNodeDS.un("change", onChange);
		});
	}

	protected createWest() {
		this.folderTree = new FolderTree({onOpen: (folderId) => this.goTo(folderId)});
		this.folderTree.sortableGroup = DRAG_GROUP;
		this.folderTree.draggableRows = true;
		this.folderTree.dropOn = true;
		this.folderTree.on("dropallowed", ({toIndex, dragDataSet}) => {
			return this.mayDrop(dragDataSet, (this.folderTree.store.get(toIndex) as FolderTreeRecord | undefined)?.node);
		});
		this.folderTree.on("drop", ({toIndex, dragDataSet}) => {
			this.drop(dragDataSet, (this.folderTree.store.get(toIndex) as FolderTreeRecord | undefined)?.node);
		});
		this.folderTree.on("rowcontextmenu", ({storeIndex, ev}) => {
			const node = (this.folderTree.store.get(storeIndex) as FolderTreeRecord | undefined)?.node;
			if (node) {
				this.showContextMenu([node], ev);
			}
		});

		return comp({
				cls: "scroll",
				width: 300
			},
			tbar({cls: "table-aligned compact"},
				h4(t("Files")),
				"->",
				this.hideWestButton(),
				this.closeWestButton()
			),
			this.folderTree
		);
	}

	protected createCenter() {
		this.fileTable = new FileTable();
		this.fileTable.stateId = "files-fileTable";
		this.fileTable.rowSelectionConfig = {
			multiSelect: true,
			listeners: {
				selectionchange: ({target, selected}) => {
					this.shareButton.disabled = !canShare({nodes: selected.map(row => row.record as FileNode), parent: this.parentOf(selected.map(row => row.record as FileNode))});
					if (target.selectMode || selected.length !== 1) {
						return;
					}
					const node = selected[0].record as FileNode;
					// a file has its own address, that of a folder opens it
					this.setRoute(isDirectory(node) ? this.folderId : node.id);
					this.showDetail(node.id);
				}
			}
		};
		this.fileTable.on("rowdblclick", ({target, storeIndex}) => {
			const node = target.store.get(storeIndex)!;
			if (isDirectory(node)) {
				this.goTo(node.id);
			} else {
				// with the other files of the folder, so the image viewer browses through its images
				openNode(node, target.store.data);
			}
		});
		this.fileTable.sortableGroup = DRAG_GROUP;
		this.fileTable.draggableRows = true;
		this.fileTable.dropOn = true;
		this.fileTable.on("dropallowed", ({toIndex, dragDataSet}) => this.mayDrop(dragDataSet, this.fileTable.store.get(toIndex)));
		this.fileTable.on("drop", ({toIndex, dragDataSet}) => this.drop(dragDataSet, this.fileTable.store.get(toIndex)));
		this.fileTable.on("rowcontextmenu", ({storeIndex, ev}) => {
			const node = this.fileTable.store.get(storeIndex);
			if (node) {
				const selected = this.fileTable.rowSelection!.getSelected().map(row => row.record);
				this.showContextMenu(selected.some(s => s.id === node.id) ? selected : [node], ev);
			}
		});
		this.fileTable.on("render", () => {
			this.fileTable.el.addEventListener("keydown", (ev) => this.onClipboardKey(ev));
		});
		this.fileTable.on("delete", () => {
			void deleteNodes(this.fileTable.rowSelection!.getSelected().map(row => row.record), this.east);
		});

		this.fileTable.emptyState = emptystate({
			store: this.fileTable.store,
			icon: "folder_open",
			heading: t("This folder is empty"),
			description: t("Drop files here to upload them, or use the upload button."),
			addText: t("Upload files"),
			mayAdd: () => !this.uploadButton.disabled,
			onAdd: () => void this.pickFiles()
		});

		this.addFolderButton = btn({
			icon: "create_new_folder",
			title: t("New folder"),
			disabled: true,
			handler: () => void this.addFolder()
		});

		this.newDocumentButton = btn({
			icon: "note_add",
			title: t("New document"),
			disabled: true,
			menu: templatesMenu(template => {
				if (this.folder) {
					new NewDocumentDialog({
						folder: this.folder,
						template,
						onCreated: node => void this.openNode(node.id)
					}).show();
				}
			})
		});

		this.uploadButton = btn({
			cls: "filled primary",
			icon: "upload",
			title: t("Upload files"),
			disabled: true,
			handler: () => void this.pickFiles()
		});

		// a browser lets the user pick either files or a folder, so this can't be in the upload button
		this.uploadFolderButton = btn({
			icon: "drive_folder_upload",
			text: t("Upload folder"),
			disabled: true,
			// phones can't pick a folder
			hidden: browser.isMobile() || !("webkitdirectory" in document.createElement("input")),
			handler: () => void this.pickFiles(true)
		});

		const center = comp({
				cls: "vbox bg-lowest"
			},
			tbar({
					cls: "bg-mid border-bottom table-aligned"
				},
				...(this.config ? [] : [this.showWestButton(), this.openWestButton()]),
				this.pathBar = new PathBar(id => this.goTo(id)),
				this.searchButton = searchbtn({
					listeners: {
						input: ({text}) => {
							// also when openFolder() empties the field
							if (text !== this.fileTable.searchText) {
								void this.fileTable.search(text);
							}
						}
					}
				}),
				this.pasteButton = btn({
					icon: "content_paste",
					title: t("Paste"),
					hidden: true,
					handler: () => void this.clipboard.paste(this.folder!, this.east)
				}),
				this.addFolderButton,
				this.newDocumentButton,
				this.uploadButton,
				btn({
					icon: "more_vert",
					menu: menu({},
						this.uploadFolderButton,
						selectmodebtn({table: this.fileTable, icon: "checklist"}),
						this.fileTable.getVisibleColumnButton()
					)
				}),
				mstbar({
						table: this.fileTable
					},
					"->",
					this.shareButton = btn({
						icon: "share",
						title: t("Share"),
						menu: shareMenu(() => ({nodes: this.selectedNodes(), parent: this.parentOf(this.selectedNodes())}))
					}),
					this.cutButton = btn({
						icon: "content_cut",
						title: t("Cut"),
						handler: (b) => {
							const nodes = this.selectedNodes();
							if (mayCut(nodes, this.parentOf(nodes))) {
								this.clipboard.cut(nodes);
								b.parent!.hide();
							} else {
								void Window.error(t("Permission denied"));
							}
						}
					}),
					btn({
						icon: "content_copy",
						title: t("Copy"),
						handler: (b) => {
							this.clipboard.copy(this.selectedNodes());
							b.parent!.hide();
						}
					}),
					this.restoreButton = btn({
						icon: "restore_from_trash",
						title: t("Restore"),
						hidden: true,
						handler: (b) => {
							void restoreNodes(this.fileTable.rowSelection!.getSelected().map(row => row.record), this.east);
							b.parent!.hide();
						}
					}),
					btn({
						icon: "delete",
						title: t("Delete"),
						handler: (b) => {
							this.fileTable.delete();
							b.parent!.hide();
						}
					})
				)
			),
			comp({
					cls: "scroll bg-lowest",
					flex: 1
				},
				this.fileTable
			)
		);

		this.setupDrop(center);
		this.clipboard.on("change", () => this.updatePasteButton());

		return center;
	}

	protected createEast() {
		const detail = new FileDetail();
		detail.toolbar.items.insert(0, this.backButton(), this.closeEastButton());
		// the file is deleted or moved
		detail.on("reset", () => this.setRoute(this.folderId));
		return detail;
	}

	/**
	 * Back to the table on a phone
	 */
	private backButton() {
		return btn({
			cls: "small for-small-device",
			title: t("Back"),
			icon: "chevron_left",
			handler: () => {
				this.activatePanel(this.center);
				this.setRoute(this.folderId);
			}
		});
	}

	/**
	 * Put the ID of the open folder or the selected file in the address, so the user can reload the page and share the
	 * address. Not in a window, or while another panel is open.
	 */
	private setRoute(id?: EntityID) {
		// The table tells about a selection a moment after the click. After a double click the address is that of the
		// folder that opens by then.
		if (id && !this.config && ["files", "filenode/" + this.routeId].includes(router.getPath())) {
			this.routeId = id;
			router.setPath("filenode/" + id);
		}
	}

	/**
	 * Open the file or folder of the address
	 */
	public async openRoute(id: EntityID) {
		this.routeId = id;
		await this.openNode(id);
	}

	/**
	 * The folder that all nodes are in, as far as it's the open one. A search also finds nodes in its subfolders.
	 */
	private parentOf(nodes: FileNode[]): FileNode | undefined {
		return nodes.every(node => node.parentId === this.folderId) ? this.folder : undefined;
	}

	/**
	 * Show a file or folder that was found in a subfolder between the others in that folder
	 */
	private async showInFolder(node: FileNode) {
		await this.openFolder(node.parentId!);
		this.setRoute(isDirectory(node) ? this.folderId : node.id);
		this.selectNode(node);
	}

	private goTo(folderId: EntityID) {
		// the address doesn't change for the open folder, but it can end a search
		if (this.config || folderId === this.folderId) {
			void this.openNode(folderId);
		} else {
			router.goto("filenode/" + folderId);
		}
	}

	/**
	 * Files that are dropped on the table are uploaded to the open folder
	 */
	private setupDrop(center: Component) {
		center.el.addEventListener("dragover", (e) => {
			if (e.dataTransfer?.types.includes("Files") && this.folder?.myRights?.mayAddChildren) {
				e.preventDefault();
				center.el.classList.add("files-drop");
			}
		});
		center.el.addEventListener("dragleave", (e) => {
			if (!center.el.contains(e.relatedTarget as Node)) {
				center.el.classList.remove("files-drop");
			}
		});
		center.el.addEventListener("drop", (e) => {
			center.el.classList.remove("files-drop");
			if (e.dataTransfer?.files.length && this.folder?.myRights?.mayAddChildren) {
				e.preventDefault();
				void this.upload(treeOfDrop(e.dataTransfer));
			}
		});
	}

	/**
	 * The nodes that are dragged from the table or the tree. Empty when something else is dragged, like a favorite or
	 * the navigation of a module: those are links to a folder.
	 */
	private draggedNodes(dragDataSet: Record<string, any>): FileNode[] {
		const records: (FileNode | FolderTreeRecord)[] = (dragDataSet.selectedRowIndexes ?? []).map((row: {record: any}) => row.record);
		const nodes = records.map(record => {
			if ("@type" in record) {
				return record as FileNode;
			}
			return record.id?.startsWith("favorite:") ? undefined : (record as FolderTreeRecord).node;
		});
		return nodes.every(node => node !== undefined) ? nodes as FileNode[] : [];
	}

	private selectedNodes(): FileNode[] {
		return this.fileTable.rowSelection!.getSelected().map(row => row.record);
	}

	private updateAddButtons(folder: FileNode) {
		this.addFolderButton.disabled = this.newDocumentButton.disabled = this.uploadButton.disabled = this.uploadFolderButton.disabled = !folder.myRights?.mayAddChildren;
	}

	/**
	 * The paste button only shows when there's something to paste, also on a phone, which has no context menu or keys
	 */
	private updatePasteButton() {
		this.pasteButton.hidden = this.clipboard.isEmpty();
		this.pasteButton.disabled = !this.clipboard.mayPasteIn(this.folder);
	}

	/**
	 * Ctrl or Cmd with X, C and V on the table
	 */
	private onClipboardKey(ev: KeyboardEvent) {
		// a selected text is copied as text
		if (!(ev.ctrlKey || ev.metaKey) || ev.shiftKey || ev.altKey || window.getSelection()?.toString()) {
			return;
		}
		const nodes = this.selectedNodes();
		switch (ev.key.toLowerCase()) {
			case "x":
				if (this.folder?.role === "trash" || !mayCut(nodes, this.parentOf(nodes))) {
					return;
				}
				this.clipboard.cut(nodes);
				break;
			case "c":
				if (!mayCopy(nodes)) {
					return;
				}
				this.clipboard.copy(nodes);
				break;
			case "v":
				if (!this.clipboard.mayPasteIn(this.folder)) {
					return;
				}
				void this.clipboard.paste(this.folder!, this.east);
				break;
			default:
				return;
		}
		ev.preventDefault();
	}

	private mayDrop(dragDataSet: Record<string, any>, target?: FileNode): boolean {
		const nodes = this.draggedNodes(dragDataSet);
		return mayMoveTo(nodes, target, this.parentOf(nodes));
	}

	private drop(dragDataSet: Record<string, any>, target?: FileNode) {
		if (this.mayDrop(dragDataSet, target)) {
			void moveNodes(this.draggedNodes(dragDataSet), target!, this.east);
		}
	}

	/**
	 * The actions for the row that was clicked, or for the selection when it's part of that
	 */
	private showContextMenu(nodes: FileNode[], ev: MouseEvent) {
		ev.preventDefault();
		const parent = this.parentOf(nodes);
		const inTrash = parent?.role === "trash";
		const pasteIn = nodes.length === 1 && isDirectory(nodes[0]) ? nodes[0] : parent;
		const contextMenu = menu({isDropdown: true},
			btn({
				icon: "folder_open",
				text: t("Show in folder"),
				hidden: nodes.length !== 1 || !nodes[0].parentId || nodes[0].parentId === this.folderId,
				handler: () => void this.showInFolder(nodes[0])
			}),
			inTrash
				? btn({
					icon: "restore_from_trash",
					text: t("Restore"),
					handler: () => void restoreNodes(nodes, this.east)
				})
				: btn({
					icon: "edit",
					text: t("Rename"),
					disabled: nodes.length !== 1 || !!nodes[0].role || !rightsOf(nodes[0], parent).mayRename,
					handler: () => void renameNode(nodes[0])
				}),
			btn({
				icon: "share",
				text: t("Share"),
				disabled: !canShare({nodes, parent}),
				menu: shareMenu(() => ({nodes, parent}))
			}),
			...actionButtons({nodes, parent}),
			btn({
				icon: "content_cut",
				text: t("Cut"),
				disabled: inTrash || !mayCut(nodes, parent),
				handler: () => this.clipboard.cut(nodes)
			}),
			btn({
				icon: "content_copy",
				text: t("Copy"),
				disabled: !mayCopy(nodes),
				handler: () => this.clipboard.copy(nodes)
			}),
			btn({
				icon: "content_paste",
				text: t("Paste"),
				// in the folder that was clicked, or next to the file
				disabled: !this.clipboard.mayPasteIn(pasteIn),
				handler: () => void this.clipboard.paste(pasteIn!, this.east)
			}),
			btn({
				icon: "info",
				text: t("Properties"),
				disabled: nodes.length !== 1 || !mayEditProperties(nodes[0], parent),
				handler: () => new PropertiesDialog(nodes[0]).show()
			}),
			btn({
				icon: "delete",
				text: t("Delete"),
				disabled: nodes.some(node => !!node.role || !rightsOf(node, parent).mayDelete),
				handler: () => void deleteNodes(nodes, this.east)
			})
		);
		contextMenu.showAt(ev);
	}

	/**
	 * Open a folder, or a file in its folder
	 */
	public async openNode(id: EntityID) {
		const node = await fileNodeDS.single(id).catch(() => undefined);
		if (!node) {
			void Window.error(t("The file or folder wasn't found."));
			return;
		}
		if (isDirectory(node)) {
			await this.openFolder(node.id, node);
			return;
		}
		if (node.parentId && node.parentId !== this.folderId) {
			await this.openFolder(node.parentId);
		}
		this.selectNode(node);
	}

	/**
	 * Select a file or folder of the open folder and show its details
	 */
	private selectNode(node: FileNode) {
		const row = this.fileTable.store.findIndex(record => record.id === node.id);
		if (row !== -1 && !this.fileTable.rowSelection!.selectMode) {
			this.fileTable.rowSelection!.selectIndex(row);
		}
		this.showDetail(node.id);
	}

	/**
	 * Show the details of a file or folder, in the folder that it's in
	 */
	public async showNode(id: EntityID) {
		const node = await fileNodeDS.single(id).catch(() => undefined);
		await this.openNode(node?.parentId ?? id);
		if (node) {
			this.showDetail(id);
		}
	}

	private async openFolder(folderId: EntityID, folder?: FileNode) {
		this.folderId = folderId;
		const wasSearching = !!this.fileTable.searchText;
		this.folder = folder ?? await fileNodeDS.single(folderId);
		this.updateAddButtons(this.folder);
		this.restoreButton.hidden = this.folder.role !== "trash";
		// what's in the trash is restored or dragged out of it
		this.cutButton.hidden = this.folder.role === "trash";
		this.updatePasteButton();
		this.config?.onFolder(this.folder);
		await Promise.all([
			this.fileTable.openFolder(folderId),
			this.updatePath(this.folder),
			...(wasSearching ? [this.searchButton.reset()] : [])
		]);
	}

	/**
	 * Update the path and the rights of the open folder, which can be renamed or moved
	 */
	private async refreshFolder() {
		const folderId = this.folderId;
		if (!folderId) {
			return;
		}
		const folder = await fileNodeDS.single(folderId).catch(() => undefined);
		// another folder can be open by now
		if (folder && this.folderId === folderId) {
			this.folder = folder;
			this.updateAddButtons(folder);
			this.updatePasteButton();
			await this.updatePath(folder);
		}
	}

	private showDetail(id: EntityID) {
		this.activatePanel(this.east);
		void this.east.load(id);
	}

	/**
	 * The path to the open folder, as far as the user may read it
	 */
	private async updatePath(folder: FileNode) {
		let path = await folderPath(folder);
		const root = this.config ? path.findIndex(node => node.id === this.config!.rootFolderId) : -1;
		if (root !== -1) {
			path = path.slice(root);
		}
		this.pathBar.setPath(path);
	}

	private async addFolder() {
		if (this.folderId) {
			await addFolder(this.folderId);
		}
	}

	private async pickFiles(folder = false) {
		await this.upload(treeOfFiles(await browser.pickLocalFiles(true, folder)));
	}

	/**
	 * Upload files and folders to the open folder
	 */
	private async upload(tree: UploadTree | Promise<UploadTree>) {
		const folderId = this.folderId;
		if (folderId) {
			await uploadTree(folderId, await tree);
		}
	}
}

/**
 * The files module
 */
export class Main extends FilesPanel {
	constructor() {
		super();
	}
}
