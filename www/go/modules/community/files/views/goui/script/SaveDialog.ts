import {btn, Button, comp, Component, EntityID, form, t, tbar, TextField, textfield, Window} from "@intermesh/goui";
import {FileNode, fileNodeDS, isDirectory} from "./Index.js";
import {showError} from "./Errors.js";
import {FileTable} from "./FileTable.js";
import {addFolder, folderName, folderPath, FolderTree} from "./FolderTree.js";

/**
 * Lets the user pick a folder and a name to save a file. It closes when the file is saved.
 */
export class SaveDialog extends Window {
	/** The folder of the last saved file, which the next dialog starts in */
	private static lastFolderId?: EntityID;

	private readonly folderTree: FolderTree;
	private readonly fileTable: FileTable;
	private readonly breadcrumb: Component;
	private readonly nameField: TextField;
	private readonly addFolderButton: Button;
	private readonly saveButton: Button;
	private folder?: FileNode;

	/**
	 * @param name The proposed file name
	 * @param save Saves the file, and returns false when it isn't saved and the dialog stays open
	 */
	constructor(name: string, private readonly save: (folderId: EntityID, name: string) => Promise<boolean>) {
		super();
		this.title = t("Save as");
		this.cls = "files-save-dialog";
		this.width = 900;
		this.height = 640;
		this.modal = true;
		this.resizable = true;
		this.maximizable = true;

		this.folderTree = new FolderTree({onOpen: (id) => void this.openFolder(id), withTrash: false});

		this.fileTable = new FileTable();
		this.fileTable.rowSelectionConfig = {
			multiSelect: false,
			listeners: {
				selectionchange: ({selected}) => {
					const node = selected[0]?.record as FileNode | undefined;
					if (node && !isDirectory(node)) {
						this.nameField.value = node.name;
					}
				}
			}
		};
		this.fileTable.on("rowdblclick", ({target, storeIndex}) => {
			const node = target.store.get(storeIndex)!;
			if (isDirectory(node)) {
				void this.openFolder(node.id);
			}
		});

		this.items.add(form({
				cls: "vbox",
				flex: 1,
				handler: () => void this.submit()
			},
			comp({cls: "files-save-panels", flex: 1},
				comp({cls: "files-save-tree scroll"}, this.folderTree),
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
			tbar({cls: "border-top"},
				this.nameField = textfield({
					name: "name",
					label: t("Name"),
					required: true,
					flex: 1,
					value: name
				}),
				this.saveButton = btn({
					type: "submit",
					cls: "filled primary",
					text: t("Save"),
					disabled: true
				})
			)
		));

		this.on("render", () => void this.start());
	}

	private async start() {
		await this.folderTree.store.load();
		const last = SaveDialog.lastFolderId;
		const home = this.folderTree.store.find(r => r.id === "home")?.folderId;
		if (!(last && await this.openFolder(last)) && home) {
			await this.openFolder(home);
		}
	}

	/**
	 * @returns False when the folder can't be opened, because it was deleted for example
	 */
	private async openFolder(id: EntityID): Promise<boolean> {
		const folder = await fileNodeDS.single(id).catch(() => undefined);
		if (!folder) {
			return false;
		}
		this.folder = folder;
		this.addFolderButton.disabled = this.saveButton.disabled = !folder.myRights?.mayAddChildren;

		const [path] = await Promise.all([folderPath(folder), this.fileTable.openFolder(id)]);
		// another folder can be open by now
		if (this.folder === folder) {
			this.breadcrumb.items.replace(...path.map((node, i) => btn({
				type: "button",
				text: folderName(node),
				cls: i === path.length - 1 ? "files-breadcrumb-current" : undefined,
				handler: () => void this.openFolder(node.id)
			})));
		}
		return true;
	}

	private async addFolder() {
		const id = await addFolder(this.folder!.id);
		if (id) {
			void this.folderTree.store.reload();
			await this.openFolder(id);
		}
	}

	private async submit() {
		const name = this.nameField.value?.toString().trim();
		if (!name || !this.folder || this.saveButton.disabled) {
			return;
		}
		const folderId = this.folder.id;
		this.mask();
		try {
			if (await this.save(folderId, name)) {
				SaveDialog.lastFolderId = folderId;
				this.close();
			}
		} catch (e) {
			void showError(e);
		} finally {
			this.unmask();
		}
	}
}
