import {btn, Button, comp, Component, EntityID} from "@intermesh/goui";
import {t} from "./Translate.js";
import {extension, FileNode, isDirectory} from "./Index.js";
import {FolderDialog} from "./FolderDialog.js";
import {folderName} from "./FolderTree.js";

export interface PickDialogConfig {
	rootFolderId?: EntityID,
	folderId?: EntityID,
	/** Pick a folder instead of files */
	pickFolder?: boolean,
	/** Only a folder that the user may add files to */
	writable?: boolean,
	/** Pick more than one file. True when not given. */
	multiSelect?: boolean,
	/** Lower case file extensions. All files when empty. */
	extensions?: string[]
}

/**
 * Lets the user pick files or a folder
 */
export class PickDialog extends FolderDialog {
	private declare label: Component;
	private declare selectButton: Button;
	private picked: FileNode[] = [];

	/**
	 * @param pickConfig
	 * @param onPick Called with the files or the folder, before the dialog closes
	 */
	constructor(private readonly pickConfig: PickDialogConfig, private readonly onPick: (nodes: FileNode[]) => void) {
		super({
			title: pickConfig.pickFolder ? t("Select folder") : pickConfig.multiSelect === false ? t("Select file") : t("Select files"),
			folderId: pickConfig.folderId,
			rootFolderId: pickConfig.rootFolderId,
			multiSelect: !pickConfig.pickFolder && pickConfig.multiSelect !== false,
			foldersOnly: pickConfig.pickFolder
		});
	}

	protected createFooter(): Component[] {
		return [
			this.label = comp({flex: 1, cls: "files-pick-label"}),
			this.selectButton = btn({
				type: "submit",
				cls: "filled primary",
				text: t("Select"),
				disabled: true
			})
		];
	}

	protected onFolder(folder: FileNode) {
		this.setPicked(this.pickConfig.pickFolder ? [folder] : []);
	}

	protected onSelect(nodes: FileNode[]) {
		if (this.pickConfig.pickFolder) {
			// the open folder, unless one in it is selected
			this.setPicked(nodes.length ? nodes : (this.folder ? [this.folder] : []));
		} else {
			this.setPicked(nodes.filter(node => this.isAllowed(node)));
		}
	}

	protected onOpenFile(node: FileNode) {
		if (!this.pickConfig.pickFolder && this.isAllowed(node)) {
			this.setPicked([node]);
			void this.submit();
		}
	}

	private isAllowed(node: FileNode): boolean {
		const extensions = this.pickConfig.extensions ?? [];
		return !isDirectory(node) && !!node.blobId && (!extensions.length || extensions.includes(extension(node.name)));
	}

	private setPicked(nodes: FileNode[]) {
		this.picked = nodes;
		this.label.text = nodes.map(folderName).join(", ");
		this.selectButton.disabled = !nodes.length || (!!this.pickConfig.writable && !nodes[0].myRights?.mayAddChildren);
	}

	protected async submit() {
		if (this.selectButton.disabled || !this.folder) {
			return;
		}
		this.remember(this.pickConfig.pickFolder ? this.picked[0].id : this.folder.id);
		this.onPick(this.picked);
		this.close();
	}
}
