import {
	avatar,
	btn,
	checkboxselectcolumn,
	column,
	comp,
	Component,
	DataSourceStore,
	datasourcestore,
	h4,
	menu,
	searchbtn,
	splitter,
	t,
	Table,
	tbar
} from "@intermesh/goui";
import {
	client,
	contactToRecipient,
	img,
	JmapDataSource,
	Recipient,
	RecipientPicker,
	RecipientPickerComponent,
	SlideOutWest
} from "@intermesh/groupoffice-core";
import {Contact, contactDS, typeStoreData} from "./Index.js";
import {AddressBookTree, AddressBookTreeRecord} from "./AddressBookTree.js";

/**
 * Options of the {@link ContactPicker}
 */
export interface ContactPickerOptions {
	/**
	 * Only contacts with an e-mail address, to pick as recipients. Default true.
	 */
	emailRequired?: boolean;

	/**
	 * Pick more than one contact, with checkboxes and "Add all results". Default true.
	 */
	multiSelect?: boolean;

	/**
	 * Search for this text in all address books when the picker opens
	 */
	query?: string;
}

/**
 * Contacts to pick in the {@link RecipientPicker}. By default contacts with an e-mail address, as recipients.
 *
 * Select contacts with the checkboxes and "Add selection", which uses the first e-mail address of each contact. Click a
 * contact with more than one address to choose the address and add it right away. Double click a contact with one address
 * to add it right away.
 */
export class ContactPicker extends Component implements RecipientPickerComponent {
	private readonly table: Table<DataSourceStore<JmapDataSource<Contact>, Contact>>;
	private readonly tree: AddressBookTree;
	private readonly query: string;

	/**
	 * Adds all contacts of the list. Only when more than one contact can be picked.
	 */
	public getAll?: () => Promise<Recipient[]>;

	constructor({emailRequired = true, multiSelect = true, query = ""}: ContactPickerOptions = {}) {
		super();

		this.query = query;

		this.cls = "fit hbox";
		this.title = t("Address book");

		this.table = new Table(
			datasourcestore({
				dataSource: contactDS,
				queryParams: {
					limit: 50
				},
				filters: emailRequired ? {required: {hasEmailAddresses: true}} : {},
				sort: [{property: client.user.addressBookSettings?.sortBy ?? "name", isAscending: true}]
			}),
			[
				...(multiSelect ? [checkboxselectcolumn()] : []),
				column({
					id: "photoBlobId",
					width: 64,
					renderer: (value, record: Contact) => comp({cls: "meta"},
						record.photoBlobId
							? img({cls: "goui-avatar", blobId: record.photoBlobId, title: record.name})
							: avatar(record.isOrganization ? {displayName: record.name, icon: "business"} : {displayName: record.name})
					)
				}),
				column({
					id: "name",
					header: t("Name"),
					sortable: true,
					resizable: true,
					width: 240
				}),
				column({
					id: "emailAddresses",
					header: t("E-mail"),
					renderer: (value: Contact["emailAddresses"]) => (value ?? []).map(a => a.email).join(", ")
				})
			]
		);
		this.table.rowSelectionConfig = {multiSelect};

		if (multiSelect) {
			this.getAll = () => this.queryAll();
		}
		this.table.scrollLoad = true;

		// Like the ExtJS picker: a click on a contact with more than one address shows the addresses to choose from.
		// Clicks on the checkbox or with ctrl or shift only select.
		this.table.on("rowclick", ({storeIndex, row, ev}) => {
			const contact = this.table.store.get(storeIndex)!;
			if (!emailRequired || ev.ctrlKey || ev.metaKey || ev.shiftKey ||
				(ev.target as HTMLElement).closest(".checkbox-select-column") ||
				(contact.emailAddresses ?? []).length < 2) {
				return;
			}
			// with the keyboard the menu opens under the row
			const rect = row.getBoundingClientRect();
			this.showAddressMenu(contact, ev instanceof MouseEvent ? ev : {x: rect.x, y: rect.bottom});
		});

		// a contact with one address is added right away. The click shows the menu for the others.
		this.table.on("rowdblclick", ({storeIndex}) => {
			const contact = this.table.store.get(storeIndex)!;
			if (!emailRequired || (contact.emailAddresses ?? []).length < 2) {
				this.select([contactToRecipient(contact)]);
			}
		});

		this.tree = new AddressBookTree(true);
		this.tree.rowSelectionConfig = {
			multiSelect: true,
			listeners: {
				selectionchange: ({selected}) => {
					const filter = AddressBookTree.contactFilter(selected.map(row => row.record as AddressBookTreeRecord));
					if (filter) {
						this.table.store.setFilter("addressbook", filter);
					} else {
						this.table.store.clearFilter("addressbook");
					}
					void this.table.store.load();
				}
			}
		};

		// On small devices the address books slide over the contacts
		const slideOut = new SlideOutWest(this);

		this.items.add(
			slideOut.west = comp({cls: "vbox", width: 300},
				tbar({cls: "border-bottom"},
					h4(t("Address books")),
					"->",
					searchbtn({
						listeners: {
							input: ({text}) => {
								void this.tree.filter(text);
							}
						}
					}),
					slideOut.closeButton()
				),
				comp({flex: 1, cls: "scroll bg-lowest"}, this.tree, this.tree.moreToolbar)
			),
			splitter({
				resizeComponent: s => s.previousSibling()!
			}),
			comp({flex: 1, cls: "vbox"},
				tbar({cls: "border-bottom"},
					slideOut.openButton({icon: "import_contacts", title: t("Address books")}),
					"->",
					this.createSearchButton()
				),
				comp({flex: 1, cls: "scroll bg-lowest"}, this.table)
			)
		);

		this.on("render", () => {
			void this.init();
		});
	}

	private createSearchButton() {
		const button = searchbtn({
			listeners: {
				input: ({text}) => {
					this.table.store.setFilter("search", {text});
					void this.table.store.load();
				}
			}
		});

		if (this.query) {
			button.searchField.value = this.query;
			button.text = this.query;
			this.table.store.setFilter("search", {text: this.query});
		}

		return button;
	}

	/**
	 * Starts in the default address book of the user, like the address book itself. With a query it searches all address
	 * books.
	 */
	private async init() {
		await this.tree.store.load();

		if (this.query) {
			await this.table.store.load();
			return;
		}

		const defaultAddressBookId = client.user.addressBookSettings?.defaultAddressBookId;
		if (defaultAddressBookId) {
			const node = this.tree.store.findById(AddressBookTree.addressBookNodeId(defaultAddressBookId));
			if (node) {
				// selecting it loads the contacts
				this.tree.rowSelection!.selectIndex(this.tree.store.indexOf(node));
				return;
			}
		}

		await this.table.store.load();
	}

	/**
	 * Shows the e-mail addresses of the contact. Choosing one adds the contact with that address.
	 */
	private showAddressMenu(contact: Contact, at: MouseEvent | {x: number, y: number}) {
		const types = Object.fromEntries(typeStoreData("emailTypes").map(type => [type.value, type.name]));

		menu({isDropdown: true, removeOnClose: true},
			...(contact.emailAddresses ?? []).map(address => btn({
				text: address.email + (types[address.type] ? " (" + types[address.type] + ")" : ""),
				handler: () => {
					this.select([contactToRecipient(contact, address.email)]);
				}
			}))
		).showAt(at);
	}

	private select(recipients: Recipient[]) {
		const picker = this.findAncestorByType(RecipientPicker)!;
		picker.fire("select", {recipients});
		picker.close();
	}

	private async queryAll(): Promise<Recipient[]> {
		const query = await contactDS.query({
			filter: structuredClone(this.table.store.queryParams.filter),
			sort: this.table.store.sort
		});

		if (!query.ids.length) {
			return [];
		}

		const contacts = await contactDS.get(query.ids);
		return contacts.list.map(contact => contactToRecipient(contact));
	}

	public getSelected(): Recipient[] {
		return this.table.rowSelection!.getSelected().map(row => contactToRecipient(row.record));
	}
}

RecipientPicker.addType(ContactPicker);
