import {column, comp, datasourcestore, DataSourceStore, datetimecolumn, Format, MaterialIcon, Table} from "@intermesh/goui";
import {t} from "./Translate.js";
import {principalDS} from "@intermesh/groupoffice-core";
import {extension, FileNode, fileNodeDS, isDirectory} from "./Index.js";
import {isExpired} from "./PropertiesDialog.js";
import {addThumbnail, hasThumbnail} from "./Thumbnails.js";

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
						return v;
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
			]
		);

		this.scrollLoad = true;
		this.compact = {
			lines: ["name", "modified"]
		};
	}

	/**
	 * Show the contents of a folder
	 */
	public async openFolder(folderId: string) {
		this.store.setFilter("folder", {parentId: folderId});
		await this.store.load();
	}
}
