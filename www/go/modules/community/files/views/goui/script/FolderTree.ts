import {EntityID, Tree, TreeRecord, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {client} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS, NavigationItem, TYPE_DIRECTORY} from "./Index.js";
import {folderIcon} from "./FileTable.js";

/**
 * A node of the tree: a folder, a level of the navigation of a module, or a group like the favourites
 */
export interface FolderTreeRecord extends TreeRecord {
	/** The folder that opens when the node is selected */
	folderId?: EntityID | null,
	/** The folder itself, when it's loaded */
	node?: FileNode,
	/** A level or leaf of the navigation of a module, see FileNode/navigation */
	navigationId?: string,
	/** The entity of a leaf of the navigation, whose folder is made when it has none */
	entity?: string | null,
	entityId?: EntityID | null
}

export interface FolderTreeConfig {
	/** Called with the folder that the user selects */
	onOpen: (folderId: EntityID) => void,
	/** Show the trash. True by default. */
	withTrash?: boolean
}

/** The folders at the top level for the user, other than the home folder and the trash */
const SHARED_FILTER = {isTopLevel: true, nodeType: TYPE_DIRECTORY, hasAnyRole: false};

/**
 * The folders that the user can open: the favourites, the home folder, the shared folders, those that modules add and
 * the trash
 */
export class FolderTree extends Tree {
	private readonly onOpen: (folderId: EntityID) => void;
	private readonly withTrash: boolean;

	constructor(config: FolderTreeConfig) {
		super((record) => this.nodes(record as FolderTreeRecord | undefined));
		this.onOpen = config.onOpen;
		this.withTrash = config.withTrash ?? true;
		this.cls = "no-row-lines";
		this.rowSelectionConfig = {
			multiSelect: false,
			listeners: {
				selectionchange: ({selected}) => {
					if (selected[0]) {
						void this.openRecord(selected[0].record as FolderTreeRecord);
					}
				}
			}
		};
		// the groups are in a fixed order, and the folders are sorted by the server
		this.store.sort = [];
	}

	/**
	 * The nodes of the tree: the groups at the top, or what's in a node. A folder without folders in it has no arrow.
	 */
	private async nodes(record?: FolderTreeRecord): Promise<FolderTreeRecord[]> {
		const nodes = await this.findNodes(record);
		// what isn't loaded yet
		const closed = [...nodes, ...nodes.flatMap(node => (node.children ?? []) as FolderTreeRecord[])]
			.filter(node => node.folderId && !node.expanded && node.children === undefined);
		if (closed.length) {
			try {
				const {ids} = await client.jmap("FileNode/withSubfolders", {ids: [...new Set(closed.map(node => node.folderId))]});
				for (const node of closed) {
					if (!ids.includes(node.folderId)) {
						node.children = [];
					}
				}
			} catch (e) {
				// all have an arrow then
				console.error(e);
			}
		}
		return nodes;
	}

	private async findNodes(record?: FolderTreeRecord): Promise<FolderTreeRecord[]> {
		if (!record) {
			return this.rootNodes();
		}
		if (record.id === "favorites") {
			return this.favoriteNodes();
		}
		if (record.id === "shared") {
			return this.folderNodes(SHARED_FILTER, record.id);
		}
		if (record.navigationId !== undefined && !record.entity) {
			return this.navigationNodes(record.navigationId);
		}
		if (record.folderId) {
			return this.folderNodes({parentId: record.folderId, nodeType: TYPE_DIRECTORY}, record.id!);
		}
		return [];
	}

	private async rootNodes(): Promise<FolderTreeRecord[]> {
		const [home, trash, navigation, favorites, shared] = await Promise.all([
			client.jmap("FileNode/homeFolder", {}).catch(() => undefined),
			this.withTrash ? fileNodeDS.query({filter: {role: "trash"}}) : {ids: [] as EntityID[]},
			client.jmap("FileNode/navigation", {id: null}).catch(() => ({list: []})),
			this.favoriteNodes(),
			fileNodeDS.query({filter: SHARED_FILTER, limit: 1})
		]);

		// the folders that something can be dropped on
		const ids = [home?.folderId, trash.ids[0]].filter(id => id);
		const {list} = ids.length ? await fileNodeDS.get(ids) : {list: []};
		const nodeOf = (id?: EntityID) => list.find(node => node.id === id);

		const nodes: FolderTreeRecord[] = [];
		if (favorites.length) {
			nodes.push({id: "favorites", text: t("Favorites"), icon: "star", expanded: true, children: favorites});
		}
		if (home) {
			nodes.push({id: "home", text: t("My files"), icon: "home", folderId: home.folderId, node: nodeOf(home.folderId), expanded: true});
		}
		nodes.push({id: "shared", text: t("Shared with me"), icon: "group", children: shared.ids.length ? undefined : []});
		for (const item of navigation.list as NavigationItem[]) {
			nodes.push({id: "nav:" + item.id, text: item.name, icon: "folder_special", navigationId: item.id, children: item.hasChildren ? undefined : []});
		}
		if (trash.ids[0]) {
			nodes.push({id: "trash", text: t("Trash"), icon: "delete", folderId: trash.ids[0], node: nodeOf(trash.ids[0]), children: []});
		}
		return nodes;
	}

	private async favoriteNodes(): Promise<FolderTreeRecord[]> {
		const {ids} = await fileNodeDS.query({filter: {isFavorite: true}});
		if (!ids.length) {
			return [];
		}
		const {list} = await fileNodeDS.get(ids);
		return list
			.map(node => ({node, name: node.favoriteName || node.name}))
			.sort((a, b) => a.name.localeCompare(b.name))
			// the folder is elsewhere in the tree too
			.map(({node, name}) => ({id: "favorite:" + node.id, text: name, icon: folderIcon(node), folderId: node.id, node}));
	}

	private async folderNodes(filter: Record<string, any>, parentNodeId: string): Promise<FolderTreeRecord[]> {
		const {ids} = await fileNodeDS.query({filter, sort: [{property: "name", isAscending: true}]});
		if (!ids.length) {
			return [];
		}
		const {list} = await fileNodeDS.get(ids);
		return list.map(node => ({
			// unique in the tree, where a folder can be a favourite too
			id: parentNodeId + "/" + node.id,
			text: node.name,
			icon: node.role === "home" ? "home" : folderIcon(node),
			folderId: node.id,
			node
		}));
	}

	private async navigationNodes(navigationId: string): Promise<FolderTreeRecord[]> {
		const {list} = await client.jmap("FileNode/navigation", {id: navigationId});
		return (list as NavigationItem[]).map(item => ({
			id: "nav:" + item.id,
			text: item.name,
			icon: item.entity ? "folder" : "folder_special",
			navigationId: item.id,
			folderId: item.folderId,
			entity: item.entity,
			entityId: item.entityId,
			children: item.hasChildren ? undefined : []
		}));
	}

	private async openRecord(record: FolderTreeRecord) {
		if (record.folderId) {
			this.onOpen(record.folderId);
			return;
		}
		if (record.entity && record.entityId) {
			// the folder of an entity is made when it's opened, if the user may write the entity
			try {
				const {folderId} = await client.jmap("FileNode/entityFolder", {entity: record.entity, entityId: record.entityId});
				record.folderId = folderId;
				this.onOpen(folderId);
			} catch (e: any) {
				void Window.error(e.type === "forbidden" ? t("This item has no folder yet, and you may not create it.") : (e.description ?? e));
			}
			return;
		}
		void this.expand(record);
	}
}

/**
 * The name of a folder for the user, who has a home folder with their username as its name
 */
export function folderName(node: FileNode): string {
	switch (node.role) {
		case "home":
			return t("My files");
		case "trash":
			return t("Trash");
		default:
			return node.name;
	}
}

/**
 * The folders from the top to a folder, with the folder itself, as far as the user may read them
 */
export async function folderPath(folder: FileNode): Promise<FileNode[]> {
	const {ids} = await fileNodeDS.query({filter: {descendantId: folder.id}});
	const ancestors: Record<string, FileNode> = {};
	if (ids.length) {
		for (const node of (await fileNodeDS.get(ids)).list) {
			ancestors[node.id] = node;
		}
	}
	const path = [folder];
	for (let parentId = folder.parentId; parentId && ancestors[parentId]; parentId = ancestors[parentId].parentId) {
		path.unshift(ancestors[parentId]);
	}
	return path;
}

/**
 * Ask for a name and make a folder
 *
 * @param parentId The folder that it's made in
 * @returns The ID of the new folder, or undefined when there's none
 */
export async function addFolder(parentId: EntityID): Promise<EntityID | undefined> {
	const name = await Window.prompt({title: t("New folder"), inputLabel: t("Name")});
	if (!name?.trim()) {
		return undefined;
	}
	try {
		return (await fileNodeDS.create({"@type": TYPE_DIRECTORY, parentId, name: name.trim()})).id;
	} catch (e: any) {
		void Window.error(e.type === "alreadyExists" ? t("A file or folder with this name exists already.") : (e.description ?? e));
		return undefined;
	}
}
