import {
	btn,
	checkboxselectcolumn,
	Component,
	Config,
	createComponent,
	EntityID,
	hr,
	menu,
	menucolumn,
	t,
	Tree,
	treecolumn,
	TreeRecord
} from "@intermesh/goui";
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
	name: string
}

export class AddressBookTree extends Tree {
	private filterText?: string;

	constructor() {
		super(
			async (record): Promise<TreeRecord[]> => {
				if (record) {
					return [];
				}

				const q = await addressBookDS.query({
					sort: [{property: "name", isAscending: true}],
					filter: this.filterText ? {text: this.filterText} : {}
				});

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
					children: groups
						.filter(group => group.addressBookId == addressBook.id)
						.map((group): AddressBookTreeRecord => ({
							id: "AddressBookGroup:" + group.id,
							type: "group",
							entityId: group.id,
							addressBookId: group.addressBookId,
							name: group.name,
							icon: "group",
							children: []
						}))
				}));
			},
			[
				checkboxselectcolumn(),
				treecolumn({
					id: "name"
				}),
				menucolumn({
					menu: menu({
							listeners: {
								show: ({target}) => {
									const isGroup = this.menuRecord(target).type === "group";
									target.findChild("addGroupSeparator")!.hidden = isGroup;
									target.findChild("addGroup")!.hidden = isGroup;
								}
							}
						},
						btn({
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
		this.draggable = false;
		this.dropOn = true;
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

export const addressbooktree = (config?: Config<AddressBookTree>) => createComponent(new AddressBookTree(), config);
