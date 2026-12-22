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
	searchbtn,
	selectmodebtn,
	t,
	tbar
} from "@intermesh/goui";
import {client, emptystate, MainThreeColumnPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, isDirectory, rightsOf, TYPE_FILE} from "./Index.js";
import {showError} from "./Errors.js";
import {FileTable} from "./FileTable.js";
import {addFolder, folderName, folderPath, FolderTree, FolderTreeRecord} from "./FolderTree.js";
import {FileDetail} from "./FileDetail.js";
import {openNode} from "./FileHandlers.js";
import {deleteNodes} from "./DeleteNodes.js";
import {restoreNodes} from "./RestoreNodes.js";
import {mayMoveTo, moveNodes, renameNode} from "./MoveNodes.js";
import {Clipboard, mayCopy, mayCut} from "./Clipboard.js";
import {mayShare, ShareDialog} from "./ShareDialog.js";
import {mayMakeLinks, ShareLinksDialog} from "./ShareLinksDialog.js";

/** Files and folders can be dragged between the table and the tree */
const DRAG_GROUP = "files-nodes";

/**
 * The files module: the folders in a tree, the content of the open folder in a table, and the selected node in the
 * detail panel
 */
export class Main extends MainThreeColumnPanel<Component, Component, FileDetail> {
	private folderTree!: FolderTree;
	private fileTable!: FileTable;
	private breadcrumb!: Component;
	private addMenuButton!: Button;
	private restoreButton!: Button;
	private pasteButton!: Button;
	private cutButton!: Button;
	private clipboard = new Clipboard();
	private folderId?: EntityID;
	private folder?: FileNode;
	private reloadTimeout?: any;

	constructor() {
		super("files");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		this.on("render", async () => {
			await this.folderTree.store.load();
			if (!this.folderId) {
				const home = this.folderTree.store.find(r => r.id === "home") as FolderTreeRecord | undefined;
				if (home?.folderId) {
					void this.openFolder(home.folderId);
				}
			}
		});

		// a new favourite, or a folder that was added, renamed or deleted
		fileNodeDS.on("change", () => {
			clearTimeout(this.reloadTimeout);
			this.reloadTimeout = setTimeout(() => {
				void this.folderTree.store.reload();
				void this.refreshFolder();
			}, 500);
		});
	}

	protected createWest() {
		this.folderTree = new FolderTree({onOpen: (folderId) => router.goto("filenode/" + folderId)});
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
					if (target.selectMode || selected.length !== 1) {
						return;
					}
					this.showDetail(selected[0].record.id);
				}
			}
		};
		this.fileTable.on("rowdblclick", ({target, storeIndex}) => {
			const node = target.store.get(storeIndex)!;
			if (isDirectory(node)) {
				router.goto("filenode/" + node.id);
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
			description: t("Drop files here to upload them, or use the add button."),
			addText: t("Upload files"),
			mayAdd: () => !this.addMenuButton.disabled,
			onAdd: () => void this.pickFiles()
		});

		this.addMenuButton = btn({
			cls: "filled primary",
			icon: "add",
			title: t("Add"),
			disabled: true,
			menu: menu({},
				btn({
					icon: "upload_file",
					text: t("Upload files"),
					handler: () => void this.pickFiles()
				}),
				btn({
					icon: "create_new_folder",
					text: t("New folder"),
					handler: () => void this.addFolder()
				})
			)
		});

		const center = comp({
				cls: "vbox bg-lowest"
			},
			tbar({
					cls: "bg-mid border-bottom table-aligned"
				},
				this.showWestButton(),
				this.openWestButton(),
				this.breadcrumb = comp({cls: "hbox files-breadcrumb", flex: 1}),
				searchbtn({
					listeners: {
						input: ({text}) => {
							this.fileTable.store.setFilter("search", text ? {text} : undefined);
							void this.fileTable.store.load();
						}
					}
				}),
				this.pasteButton = btn({
					icon: "content_paste",
					title: t("Paste"),
					hidden: true,
					handler: () => void this.clipboard.paste(this.folder!, this.east)
				}),
				this.addMenuButton,
				btn({
					icon: "more_vert",
					menu: menu({},
						selectmodebtn({table: this.fileTable, icon: "checklist"}),
						this.fileTable.getVisibleColumnButton()
					)
				}),
				mstbar({
						table: this.fileTable
					},
					"->",
					this.cutButton = btn({
						icon: "content_cut",
						title: t("Cut"),
						handler: (b) => {
							const nodes = this.selectedNodes();
							if (mayCut(nodes, this.folder)) {
								this.clipboard.cut(nodes);
								b.parent!.hide();
							} else {
								void showError(t("Permission denied"));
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
		detail.toolbar.items.insert(0, this.hideEastButton(), this.closeEastButton());
		return detail;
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
				void this.upload(Array.from(e.dataTransfer.files));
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
				if (this.folder?.role === "trash" || !mayCut(nodes, this.folder)) {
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
		return mayMoveTo(nodes, target, nodes.every(node => node.parentId === this.folderId) ? this.folder : undefined);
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
		const parent = nodes[0].parentId === this.folderId ? this.folder : undefined;
		const inTrash = parent?.role === "trash";
		const pasteIn = nodes.length === 1 && isDirectory(nodes[0]) ? nodes[0] : parent;
		const contextMenu = menu({isDropdown: true},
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
				icon: "person_add",
				text: t("Share"),
				hidden: nodes.length !== 1 || !isDirectory(nodes[0]),
				disabled: !mayShare(nodes[0], parent),
				handler: () => new ShareDialog(nodes[0]).show()
			}),
			btn({
				icon: "link",
				text: t("Share links"),
				disabled: nodes.length !== 1 || !mayMakeLinks(nodes[0], parent),
				handler: () => new ShareLinksDialog(nodes[0], parent).show()
			}),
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
			void showError(t("The file or folder wasn't found."));
			return;
		}
		if (isDirectory(node)) {
			await this.openFolder(node.id, node);
			return;
		}
		if (node.parentId && node.parentId !== this.folderId) {
			await this.openFolder(node.parentId);
		}
		this.showDetail(node.id);
	}

	private async openFolder(folderId: EntityID, folder?: FileNode) {
		this.folderId = folderId;
		this.folder = folder ?? await fileNodeDS.single(folderId);
		this.addMenuButton.disabled = !this.folder.myRights?.mayAddChildren;
		this.restoreButton.hidden = this.folder.role !== "trash";
		// what's in the trash is restored or dragged out of it
		this.cutButton.hidden = this.folder.role === "trash";
		this.updatePasteButton();
		await Promise.all([
			this.fileTable.openFolder(folderId),
			this.updateBreadcrumb(this.folder)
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
			this.addMenuButton.disabled = !folder.myRights?.mayAddChildren;
			this.updatePasteButton();
			await this.updateBreadcrumb(folder);
		}
	}

	private showDetail(id: EntityID) {
		this.activatePanel(this.east);
		void this.east.load(id);
	}

	/**
	 * The path to the open folder, as far as the user may read it
	 */
	private async updateBreadcrumb(folder: FileNode) {
		const path = await folderPath(folder);
		this.breadcrumb.items.replace(...path.map((node, i) => btn({
			text: folderName(node),
			cls: i === path.length - 1 ? "files-breadcrumb-current" : undefined,
			handler: () => router.goto("filenode/" + node.id)
		})));
	}

	private async addFolder() {
		if (this.folderId) {
			await addFolder(this.folderId);
		}
	}

	private async pickFiles() {
		const files = await browser.pickLocalFiles(true);
		await this.upload(files);
	}

	/**
	 * Upload files to the open folder. A file whose name is taken gets a new name, like "report (2).pdf".
	 */
	private async upload(files: File[]) {
		const folderId = this.folderId;
		if (!folderId) {
			return;
		}
		for (const file of files) {
			try {
				const blob = await client.upload(file);
				fileNodeDS.setParams = {onExists: "rename"};
				await fileNodeDS.create({
					"@type": TYPE_FILE,
					parentId: folderId,
					name: file.name,
					blobId: blob.id,
					mediaType: file.type || null
				});
			} catch (e: any) {
				if (e?.name === "AbortError") {
					return;
				}
				void showError(e.type === "overQuota" ? t("There is not enough disk space for this file") : (e.description ?? e));
			}
		}
	}
}
