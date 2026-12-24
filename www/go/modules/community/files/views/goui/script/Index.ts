import {AclLevel, client, customFields, files, JmapDataSource, modules} from "@intermesh/groupoffice-core";
import {EntityID} from "@intermesh/goui";
import {t} from "./Translate.js";
import {Main} from "./Main.js";
import {FileDetail} from "./FileDetail.js";
import {registerSaveAs} from "./FileHandlers.js";
import {registerActions} from "./FileActionButtons.js";
import {registerExpiredFiles} from "./ExpiredFiles.js";
import {filesProvider} from "./FilesProvider.js";
import {FileFieldSetDialog} from "./FileFieldSetDialog.js";
import {FileCustomField} from "./FileCustomField.js";

// For other modules that show files
export {FileTable} from "./FileTable.js";
export {FileDetail} from "./FileDetail.js";
export {PickDialog} from "./PickDialog.js";
export {openNode} from "./FileHandlers.js";
export {searchSnippets} from "./SearchSnippets.js";

export const TYPE_DIRECTORY = "Directory";
export const TYPE_FILE = "File";

modules.register({
	package: "community",
	name: "files",
	panels: {
		files: {
			cmp: Main,
			title: t("Files"),
			routes: {
				// a folder opens, a file opens in its folder
				"^filenode/(\\d+)$"(id) {
					this.show();
					void this.openRoute(id);
				}
			}
		}
	},
	entities: [{
		name: "FileNode",
		title: t("File"),
		links: [{
			// as the filter of the search, see FileNode::getSearchFilter()
			filter: TYPE_FILE,
			title: t("File"),
			iconCls: "entity ic-description pink",
			linkDetail: () => new FileDetail()
		}, {
			filter: TYPE_DIRECTORY,
			title: t("Folder"),
			iconCls: "entity ic-folder pink",
			linkDetail: () => new FileDetail()
		}],
		// for the filters that users save
		filters: {
			text: {title: t("Query"), type: "string", multiple: false, wildcards: false},
			nameMatch: {title: t("Name"), type: "string", multiple: true, wildcards: false},
			modified: {title: t("Modified at"), type: "date", multiple: false},
			created: {title: t("Created at"), type: "date", multiple: false}
		}
	}, {
		name: "FileTemplate",
		title: t("Template")
	}],
	/** For the modules that still use ExtJS forms, see views/extjs3 */
	customFieldTypes: ["go.modules.community.files.customfield.File"],
	async init() {
		client.on("authenticated", ({session}) => {
			if (session.capabilities["go:community:files"]) {
				registerSaveAs();
				registerActions();
				files.setProvider(filesProvider);
				registerExpiredFiles();
			}
		});
	}
});

customFields.registerFieldSetDialog("FileNode", FileFieldSetDialog);
customFields.registerType(new FileCustomField());

/**
 * What the user may do with a node, see FileNode::rightsForLevel()
 */
export interface FileNodeRights {
	mayRead: boolean,
	mayAddChildren: boolean,
	mayRename: boolean,
	mayDelete: boolean,
	mayModifyContent: boolean,
	mayShare: boolean
}

export interface FileNode {
	id: EntityID,
	/** Null at the top level, also for a folder whose parent the user can't read */
	parentId: EntityID | null,
	"@type": typeof TYPE_DIRECTORY | typeof TYPE_FILE,
	name: string,
	blobId?: string | null,
	size?: number,
	mediaType?: string | null,
	/** "home" for the user's own home folder, "trash" for the trash */
	role?: string | null,
	/** Only of a folder, as in JMAP FileNode. Use {@link rightsOf} for files too. */
	myRights?: FileNodeRights,
	permissionLevel: AclLevel,
	/** The permission level by group ID, of a folder. Null removes a group. */
	acl?: Record<EntityID, number | null>,
	/** Whether a folder has its own permissions, instead of those of the folder that it's in */
	hasOwnAcl?: boolean,
	/** Whether a folder has its own permissions, which give access to others than its owner */
	isShared?: boolean,
	isFavorite?: boolean,
	favoriteName?: string | null,
	comment?: string | null,
	/** When the content of a file must be checked. Nothing happens to the file then. */
	expiresAt?: string | null,
	/** By database name, see the field sets of "FileNode" */
	customFields?: Record<string, any>,
	created?: string,
	modified?: string,
	createdBy?: string | null,
	modifiedBy?: string | null,
	lockedBy?: string | null,
	/** Where a node in the trash was deleted from, with the folders that the user may read from the top down */
	trashedFrom?: {
		path: {name: string, role: string | null}[],
		deletedBy: string | null,
		deletedAt: string
	}
}

/**
 * An item of the navigation that modules add, like projects by book and year, see FileNode/navigation
 */
export interface NavigationItem {
	id: string,
	name: string,
	hasChildren: boolean,
	/** Null while the entity of a leaf has no folder */
	folderId: EntityID | null,
	entity: string | null,
	entityId: EntityID | null
}

export const fileNodeDS = new JmapDataSource<FileNode>("FileNode");

export function isDirectory(node: Pick<FileNode, "@type">): boolean {
	return node["@type"] === TYPE_DIRECTORY;
}

/**
 * What the user may do with a file or folder. The server only gives "myRights" of folders, those of a file follow from
 * its permission level.
 *
 * @param node The file or folder
 * @param parent The folder of a file. In the folder of an item, like a contact, who may write may delete too.
 */
export function rightsOf(node: FileNode, parent?: FileNode): FileNodeRights {
	if (node.myRights) {
		return node.myRights;
	}
	const mayWrite = node.permissionLevel >= AclLevel.WRITE;
	return {
		mayRead: node.permissionLevel >= AclLevel.READ,
		mayAddChildren: false,
		mayRename: mayWrite,
		mayDelete: node.permissionLevel >= AclLevel.DELETE || !!parent?.myRights?.mayDelete,
		mayModifyContent: mayWrite,
		mayShare: node.permissionLevel >= AclLevel.MANAGE
	};
}

/**
 * The extension of a file name, lower case, without the dot
 */
export function extension(name: string): string {
	const dot = name.lastIndexOf(".");
	return dot > 0 ? name.substring(dot + 1).toLowerCase() : "";
}

/**
 * The URL that downloads a file. It goes through the files module, not the blob, so the download is in the history.
 */
export function downloadUrl(node: Pick<FileNode, "id">, inline = false): string {
	return client.downloadUrl("community/files/node/" + node.id) + (inline ? "&inline=1" : "");
}
