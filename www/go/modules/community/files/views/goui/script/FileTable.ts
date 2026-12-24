import {column, comp, datasourcestore, DataSourceStore, datetimecolumn, Filter, Format, MaterialIcon, Table} from "@intermesh/goui";
import {t} from "./Translate.js";
import {customFields, principalDS} from "@intermesh/groupoffice-core";
import {extension, FileNode, fileNodeDS, isDirectory} from "./Index.js";
import {isExpired} from "./PropertiesDialog.js";
import {addThumbnail, hasThumbnail} from "./Thumbnails.js";
import {searchSnippets} from "./SearchSnippets.js";

/**
 * The name of the icon of a folder
 */
export function folderIcon(node: FileNode): MaterialIcon {
	if (node.role === "trash") {
		return "delete";
	}
	return node.isShared ? "folder_shared" : "folder";
}

/**
 * The icon of a node: a folder, or the type of the file by its extension
 */
export function nodeIcon(node: FileNode): string {
	if (isDirectory(node)) {
		return `<i class="icon">${folderIcon(node)}</i>`;
	}
	return `<i class="icon label filetype filetype-${extension(node.name).htmlEncode()}"></i>`;
}

/**
 * The folders and files of a folder: folders first, then by name
 */
export class FileTable extends Table<DataSourceStore<typeof fileNodeDS, FileNode>> {
	constructor() {
		super(
			datasourcestore({
				dataSource: fileNodeDS,
				queryParams: {limit: 100},
				filters: {system: {isSystemFile: false}},
				sort: [{property: "type", isAscending: true}, {property: "name", isAscending: true}],
				relations: {
					parent: {dataSource: fileNodeDS, path: "parentId"},
					modifier: {dataSource: principalDS, path: "modifiedBy"}
				}
			}),
			[
				column({
					id: "icon",
					header: "",
					width: 48,
					sticky: true,
					htmlEncode: false,
					renderer: (_v, record: FileNode) => {
						if (!hasThumbnail(record)) {
							return nodeIcon(record);
						}
						const icon = comp({cls: "files-icon", html: nodeIcon(record)});
						addThumbnail(record, icon.el);
						return icon;
					}
				}),
				column({
					header: t("Name"),
					id: "name",
					sortable: true,
					resizable: true,
					minWidth: 200,
					renderer: (v, record: FileNode, td) => {
						const expired = isExpired(record);
						td.classList.toggle("files-expired", expired);
						td.title = expired ? t("Content expires at") + " " + Format.date(record.expiresAt!) : "";
						const parent = (record as FileNode & {parent?: FileNode}).parent;
						if (!this.isSearching) {
							return v;
						}
						return comp({},
							comp({text: v}),
							// found in a subfolder
							comp({cls: "files-row-info", text: parent?.name ?? "", hidden: !parent || record.parentId === this.folderId}),
							...(isDirectory(record) ? [] : [searchSnippets.create(record.id, this._searchText)])
						);
					}
				}),
				column({
					header: t("Size"),
					id: "size",
					sortable: true,
					resizable: true,
					width: 100,
					align: "right",
					renderer: (v, record: FileNode) => isDirectory(record) ? "" : Format.fileSize(v ?? 0)
				}),
				datetimecolumn({
					header: t("Modified at"),
					id: "modified",
					sortable: true,
					resizable: true
				}),
				column({
					id: "modifier/name",
					header: t("Modified by"),
					width: 160,
					resizable: true,
					hidden: true
				})
			].concat(...customFields.getTableColumns("FileNode"))
		);

		this.scrollLoad = true;
		this.compact = {
			lines: ["name", "modified"]
		};
	}

	private folderId?: string;
	private _searchText = "";
	private isSearching = false;

	/**
	 * What the user searches for in the open folder, empty when it shows the contents of the folder
	 */
	public get searchText() {
		return this._searchText;
	}

	/**
	 * Show the contents of a folder. This ends a search.
	 */
	public async openFolder(folderId: string) {
		this.folderId = folderId;
		await this.search("");
	}

	/**
	 * Search in the open folder and everything in it
	 *
	 * @param text Empty to show the contents of the folder again
	 */
	public async search(text: string) {
		this._searchText = text;
		this.isSearching = !!text;
		this.store.setFilter("folder", text ? {ancestorId: this.folderId} : {parentId: this.folderId});
		this.store.setFilter("search", text ? {text} : undefined);
		await this.store.load();
	}

	/**
	 * Search in all folders with any filter
	 *
	 * @param filter
	 * @param text What the filter searches for in the content of files. The results show the text around it.
	 */
	public async searchAll(filter: Filter, text: string) {
		this.folderId = undefined;
		this._searchText = text;
		this.isSearching = true;
		this.store.setFilter("folder", undefined);
		this.store.setFilter("search", filter);
		await this.store.load();
	}
}
