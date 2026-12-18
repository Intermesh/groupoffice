import {
	btn,
	checkboxSelectColumnRenderer,
	Component,
	Config,
	createComponent,
	EntityID,
	hr,
	menu,
	menucolumn,
	t,
	Table,
	Tree,
	TreeColumn,
	TreeRecord,
	tbar
} from "@intermesh/goui";
import {AclLevel, modules} from "@intermesh/groupoffice-core";
import {addressBookDS, addressBookGroupDS} from "./Index.js";
import {AddressBookDialog} from "./AddressBookDialog.js";
import {AddressBookGroupDialog} from "./AddressBookGroupDialog.js";

/**
 * A node of the address book tree: an address book or a group in it.
 *
 * Address book and group ID's can be the same number, so the node id is prefixed with the type and the ID of the
 * entity is in entityId.
 */
export interface AddressBookTreeRecord extends TreeRecord {
	id: string,
	type: "addressbook" | "group",
	entityId: EntityID,
	/**
	 * The address book of a group, or the ID of the address book itself
	 */
	addressBookId: EntityID,
	name: string,
	/**
	 * The permission level of the user on the address book. A group has the level of its address book.
	 */
	permissionLevel: AclLevel
}

/**
 * The name column with the checkbox that selects the row between the expand arrow and the name, so the space for the
 * arrow isn't between the checkbox and the name
 */
class AddressBookTreeColumn extends TreeColumn {
	constructor() {
		super("name");

		const treeRenderer = this.renderer;

		this.renderer = (columnValue, record, td, table, storeIndex, column) => {
			const node = treeRenderer(columnValue, record, td, table, storeIndex, column);

			// before the label, which is the last item
			node.items.insert(-1, checkboxSelectColumnRenderer(false, record, td, table, storeIndex, column) as Component);

			return node;
		};
	}

	init(table: Table) {
		super.init(table);
		// keeps the checkboxes in sync with the selection, like a checkbox select column
		table.enableCheckboxSelectColumnListeners();
	}
}

export class AddressBookTree extends Tree {
	private filterText?: string;

	/**
	 * The number of address books that are loaded at once. "Show more" loads the next ones.
	 */
	private static readonly pageSize = 50;

	private position = 0;

	/**
	 * The toolbar with the button that loads the next address books. Put it under the tree. It's hidden when all
	 * address books are loaded.
	 */
	public readonly moreToolbar = tbar({hidden: true},
		btn({
			text: t("Show more..."),
			handler: () => {
				void this.loadMore();
			}
		})
	);

	/**
	 * @param readOnly Without the menu to edit address books and groups, and without dropping contacts on them. For
	 *   picking contacts.
	 */
	constructor(readOnly = false) {
		super(
			async (record): Promise<TreeRecord[]> => {
				if (record) {
					return [];
				}

				// one more than the page, to know if there are more
				const q = await addressBookDS.query({
					sort: [{property: "name", isAscending: true}],
					filter: this.filterText ? {text: this.filterText} : {},
					position: this.position,
					limit: AddressBookTree.pageSize + 1
				});

				this.moreToolbar.hidden = q.ids.length <= AddressBookTree.pageSize;
				q.ids = q.ids.slice(0, AddressBookTree.pageSize);

				if (!q.ids.length) {
					return [];
				}

				const [addressBooks, groupQuery] = await Promise.all([
					addressBookDS.get(q.ids),
					addressBookGroupDS.query({
						sort: [{property: "name", isAscending: true}],
						filter: {addressBookId: q.ids}
					})
				]);

				const groups = groupQuery.ids.length ? (await addressBookGroupDS.get(groupQuery.ids)).list : [];

				return addressBooks.list.map((addressBook): AddressBookTreeRecord => ({
					id: AddressBookTree.addressBookNodeId(addressBook.id),
					type: "addressbook",
					entityId: addressBook.id,
					addressBookId: addressBook.id,
					name: addressBook.name,
					permissionLevel: addressBook.permissionLevel,
					children: groups
						.filter(group => group.addressBookId == addressBook.id)
						.map((group): AddressBookTreeRecord => ({
							id: "AddressBookGroup:" + group.id,
							type: "group",
							entityId: group.id,
							addressBookId: group.addressBookId,
							name: group.name,
							permissionLevel: addressBook.permissionLevel,
							icon: "group",
							children: []
						}))
				}));
			},
			readOnly ? [new AddressBookTreeColumn()] : [
				new AddressBookTreeColumn(),
				menucolumn({
					menu: menu({
							listeners: {
								show: ({target}) => {
									const record = this.menuRecord(target),
										isGroup = record.type === "group",
										level = record.permissionLevel;

									target.findChild("addGroupSeparator")!.hidden = isGroup;
									target.findChild("addGroup")!.hidden = isGroup;

									// like the server: a group is created with create permission on the address book
									target.findChild("addGroup")!.disabled = level < AclLevel.CREATE;
									if (isGroup) {
										target.findChild("edit")!.disabled = level < AclLevel.DELETE;
										target.findChild("delete")!.disabled = level < AclLevel.MANAGE;
									} else {
										target.findChild("edit")!.disabled = level < AclLevel.MANAGE;
										target.findChild("delete")!.disabled = level < AclLevel.MANAGE ||
											!modules.get("community", "addressbook")?.userRights.mayChangeAddressbooks;
									}
								}
							}
						},
						btn({
							itemId: "edit",
							icon: "edit",
							text: t("Edit"),
							handler: (b) => {
								const record = this.menuRecord(b.parent!),
									dlg = record.type === "group" ? new AddressBookGroupDialog() : new AddressBookDialog();

								dlg.form.on("save", () => {
									void this.store.load();
								});

								void dlg.load(record.entityId);
								dlg.show();
							}
						}),
						btn({
							itemId: "delete",
							icon: "delete",
							text: t("Delete"),
							handler: async (b) => {
								const record = this.menuRecord(b.parent!),
									ds = record.type === "group" ? addressBookGroupDS : addressBookDS;

								if (await ds.confirmDestroy([record.entityId]) !== false) {
									void this.store.load();
								}
							}
						}),
						hr({
							itemId: "addGroupSeparator"
						}),
						btn({
							itemId: "addGroup",
							icon: "group",
							text: t("Add group"),
							handler: (b) => {
								const record = this.menuRecord(b.parent!),
									dlg = new AddressBookGroupDialog();

								dlg.form.value = {
									addressBookId: record.entityId
								};

								dlg.form.on("save", () => {
									void this.store.load();
								});

								dlg.show();
							}
						})
					)
				})
			]
		);

		this.headers = false;
		this.dropOn = !readOnly;

		// contacts can only be moved to address books and groups the user may write to
		this.on("dropallowed", ({toIndex}) => {
			const record = this.store.get(toIndex) as AddressBookTreeRecord | undefined;
			return !!record && record.permissionLevel >= AclLevel.WRITE;
		});

		// a load that doesn't append, like a reload after a change, starts at the first address books again
		this.store.on("beforeload", ({append}) => {
			if (!append) {
				this.position = 0;
			}
		});
	}

	/**
	 * Adds the next address books to the tree
	 */
	private async loadMore() {
		this.position += AddressBookTree.pageSize;
		await this.store.load(true);
	}

	/**
	 * The contact filter for the selected address books and groups. A contact matches when it's in one of them.
	 *
	 * @return undefined when nothing is selected
	 */
	public static contactFilter(records: AddressBookTreeRecord[]): Record<string, any> | undefined {
		const addressBookIds = records.filter(r => r.type === "addressbook").map(r => r.entityId),
			groupIds = records.filter(r => r.type === "group").map(r => r.entityId),
			conditions: Record<string, any>[] = [];

		if (addressBookIds.length) {
			conditions.push({addressBookId: addressBookIds});
		}

		if (groupIds.length) {
			conditions.push({groupId: groupIds});
		}

		if (conditions.length < 2) {
			return conditions[0];
		}

		return {operator: "OR", conditions};
	}

	/**
	 * The record of the row of which the menu of the menu column was opened
	 */
	private menuRecord(menu: Component): AddressBookTreeRecord {
		return this.store.get(menu.dataSet.rowIndex) as AddressBookTreeRecord;
	}

	/**
	 * The node id of an address book
	 */
	public static addressBookNodeId(addressBookId: EntityID): string {
		return "AddressBook:" + addressBookId;
	}

	public filter(text: string) {
		this.filterText = text;

		return this.store.load();
	}
}

/**
 * Create an address book tree
 *
 * @param config
 * @param readOnly See {@link AddressBookTree}
 */
export const addressbooktree = (config?: Config<AddressBookTree>, readOnly = false) => createComponent(new AddressBookTree(readOnly), config);
