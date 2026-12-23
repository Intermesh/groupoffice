import {btn, Button, Component, EntityID, TextField, textfield, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {FileNode, isDirectory} from "./Index.js";
import {FolderDialog} from "./FolderDialog.js";

/**
 * Lets the user pick a folder and a name to save a file. It closes when the file is saved.
 */
export class SaveDialog extends FolderDialog {
	private declare nameField: TextField;
	private declare saveButton: Button;

	/**
	 * @param name The proposed file name
	 * @param save Saves the file, and returns false when it isn't saved and the dialog stays open
	 * @param folderId The folder that is opened
	 */
	constructor(name: string, private readonly save: (folderId: EntityID, name: string) => Promise<boolean>, folderId?: EntityID) {
		super({title: t("Save as"), folderId});
		this.nameField.value = name;
	}

	/**
	 * Close the dialog, when the file is saved later than by the function given to the constructor
	 */
	public saved(folderId: EntityID) {
		this.remember(folderId);
		this.close();
	}

	protected createFooter(): Component[] {
		return [
			this.nameField = textfield({
				name: "name",
				label: t("Name"),
				required: true,
				flex: 1
			}),
			this.saveButton = btn({
				type: "submit",
				cls: "filled primary",
				text: t("Save"),
				disabled: true
			})
		];
	}

	protected onFolder(folder: FileNode) {
		this.saveButton.disabled = !folder.myRights?.mayAddChildren;
	}

	protected onSelect(nodes: FileNode[]) {
		if (nodes[0] && !isDirectory(nodes[0])) {
			this.nameField.value = nodes[0].name;
		}
	}

	protected async submit() {
		const name = this.nameField.value?.toString().trim();
		if (!name || !this.folder || this.saveButton.disabled) {
			return;
		}
		const folderId = this.folder.id;
		this.mask();
		try {
			if (await this.save(folderId, name)) {
				this.saved(folderId);
			}
		} catch (e) {
			void Window.error(e);
		} finally {
			this.unmask();
		}
	}
}
