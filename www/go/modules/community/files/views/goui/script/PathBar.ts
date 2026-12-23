import {btn, Button, comp, Component, EntityID, menu} from "@intermesh/goui";
import {t} from "./Translate.js";
import {FileNode} from "./Index.js";
import {folderName} from "./FolderTree.js";

/**
 * The path to the open folder. When there's little space, the first folders move into a menu, so the open folder stays
 * readable.
 */
export class PathBar extends Component {
	private readonly menuButton: Button;
	private readonly menuItem: Component;
	private path: FileNode[] = [];
	/** The number of folders that are in the menu */
	private inMenu = 0;

	/**
	 * @param onOpen Called with the folder that the user clicks
	 */
	constructor(private readonly onOpen: (folderId: EntityID) => void) {
		super();
		this.cls = "hbox files-path";
		this.flex = 1;

		this.menuButton = btn({
			// it can be in a form
			type: "button",
			cls: "small",
			icon: "more_horiz",
			title: t("Folders"),
			menu: menu({
				listeners: {
					beforeshow: ({target}) => {
						target.items.replace(...this.path.slice(0, this.inMenu).map(folder => btn({
							type: "button",
							icon: "folder",
							text: folderName(folder),
							handler: () => this.onOpen(folder.id)
						})));
					}
				}
			})
		});
		this.menuItem = comp({cls: "hbox files-path-item", hidden: true}, this.menuButton);
		this.items.add(this.menuItem);

		let observer: ResizeObserver | undefined;
		this.on("attach", () => {
			observer = new ResizeObserver(() => this.fit());
			observer.observe(this.el);
		});
		this.on("detach", () => {
			observer?.disconnect();
			observer = undefined;
		});
	}

	/**
	 * @param path The folders from the top down, the open folder is the last
	 */
	public setPath(path: FileNode[]) {
		this.path = path;
		this.items.remove(...this.folderItems());
		this.items.add(...path.map((folder, i) => comp({cls: "hbox files-path-item"},
			btn({
				type: "button",
				text: folderName(folder),
				title: folderName(folder),
				cls: i === path.length - 1 ? "files-path-current" : undefined,
				handler: () => this.onOpen(folder.id)
			})
		)));
		this.fit();
	}

	private folderItems(): Component[] {
		return [...this.items].filter(item => item !== this.menuItem);
	}

	/**
	 * Move as many folders into the menu as needed, but never the open folder
	 */
	private fit() {
		if (!this.el.clientWidth) {
			return;
		}
		const items = this.folderItems();
		items.forEach(item => item.hidden = false);
		this.menuItem.hidden = true;
		this.inMenu = 0;

		// nothing shrinks while it's measured
		this.el.classList.add("files-path-measure");
		while (this.inMenu < items.length - 1 && this.el.scrollWidth > this.el.clientWidth) {
			this.menuItem.hidden = false;
			items[this.inMenu++].hidden = true;
		}
		this.el.classList.remove("files-path-measure");
	}
}
