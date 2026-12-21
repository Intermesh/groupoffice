import {
	AclLevel,
	client,
	DetailPanel,
	Export,
	filterpanel,
	Import,
	MainThreeColumnPanel,
	modules,
	TableTitle,
	tabletitle
} from "@intermesh/groupoffice-core";
import {
	btn,
	Button,
	checkbox,
	CheckboxField,
	comp,
	Component,
	EntityID,
	h4,
	hr,
	menu,
	mstbar,
	radio,
	RadioField,
	router,
	searchbtn,
	SelectedRow,
	t,
	tbar,
	Window
} from "@intermesh/goui";
import {AddressBookTree, addressbooktree, AddressBookTreeRecord} from "./AddressBookTree.js";
import {contactgrid, ContactGrid} from "./ContactGrid.js";
import {ContactDetail} from "./ContactDetail.js";
import {ContactDialog} from "./ContactDialog.js";
import {AddressBookDialog} from "./AddressBookDialog.js";
import {addressBookDS, Contact, contactDS} from "./Index.js";
import {LabelsDialog} from "./LabelsDialog.js";
import {DuplicateDialog} from "./DuplicateDialog.js";

export class Main extends MainThreeColumnPanel {
	private addressBookTree!: AddressBookTree;
	private contactGrid!: ContactGrid;
	private treeLoad?: Promise<unknown>;
	private selectAllCheckbox!: CheckboxField;
	private typeRadio!: RadioField;
	private tblTitle!: TableTitle;
	private addButton!: Button;
	private importButton!: Button;
	private routedAddressBookId?: EntityID;

	/**
	 * The address book the contacts are filtered on when it isn't loaded in the tree, because it's on a later page
	 */
	private addressBookOutsideTree?: AddressBookTreeRecord;

	constructor() {
		super("addressbook");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		this.on("render", () => {
			void this.init();
		});
	}

	/**
	 * Applies the "Start in" setting of the user and loads the contacts once
	 */
	private async init() {
		const settings = client.user.addressBookSettings;

		this.applyTypeFilter(this.startInType());

		await this.loadTree();

		if (this.routedAddressBookId && await this.selectAddressBook(this.routedAddressBookId)) {
			// selecting it loads the contacts
			return;
		}

		if (settings?.startIn == "default" && settings.defaultAddressBookId && await this.selectAddressBook(settings.defaultAddressBookId)) {
			return;
		}

		await this.contactGrid.store.load();
	}

	private loadTree() {
		return this.treeLoad ??= this.addressBookTree.store.load();
	}

	/**
	 * The type filter to start with: all contacts or starred
	 */
	private startInType(): string {
		const startIn = client.user.addressBookSettings?.startIn;
		return startIn == "starred" ? "starred" : "allcontacts";
	}

	private applyTypeFilter(type: string) {
		const store = this.contactGrid.store;

		store.clearFilter("org");
		store.clearFilter("starred");

		switch (type) {
			case "orgs":
				store.setFilter("org", {isOrganization: true});
				break;
			case "contacts":
				store.setFilter("org", {isOrganization: false});
				break;
			case "starred":
				store.setFilter("starred", {starred: true});
				break;
		}
	}

	/**
	 * Selects an address book in the tree, which filters the contacts on it. When the tree hasn't loaded it, because
	 * it's on a later page, the contacts are filtered on it without a selection in the tree.
	 *
	 * @return false when the user can't read the address book
	 */
	private async selectAddressBook(addressBookId: EntityID): Promise<boolean> {
		const store = this.addressBookTree.store;
		const node = store.findById(AddressBookTree.addressBookNodeId(addressBookId));

		if (node) {
			this.addressBookTree.rowSelection!.selectIndex(store.indexOf(node));
			return true;
		}

		const addressBook = await addressBookDS.single(addressBookId).catch(() => undefined);
		if (!addressBook) {
			return false;
		}

		this.addressBookTree.rowSelection!.clear();
		this.addressBookOutsideTree = {
			id: AddressBookTree.addressBookNodeId(addressBook.id),
			type: "addressbook",
			entityId: addressBook.id,
			addressBookId: addressBook.id,
			name: addressBook.name,
			permissionLevel: addressBook.permissionLevel
		};
		this.applyAddressBookFilter([this.addressBookOutsideTree]);
		this.updateCreateButtons();
		void this.contactGrid.store.load();
		return true;
	}

	/**
	 * Shows the contacts of all address books: deselects the address books and groups in the tree
	 */
	private clearAddressBookFilter() {
		const rs = this.addressBookTree.rowSelection!;

		if (rs.getSelected().length) {
			// clear the filter now, because the selectionchange listener that loads the contacts is buffered and the change
			// of the type, when switching from another one, loads them before it
			this.applyAddressBookFilter([]);
			rs.clear();
		} else if (this.addressBookOutsideTree) {
			this.addressBookOutsideTree = undefined;
			this.applyAddressBookFilter([]);
			this.updateCreateButtons();
			void this.contactGrid.store.load();
		}
	}

	/**
	 * The names of the selected address books and groups, or the selected type when none is selected
	 */
	private updateTitle() {
		const selected = this.addressBookTree.rowSelection!.getSelected().map(row => row.record as AddressBookTreeRecord);

		if (!selected.length && this.addressBookOutsideTree) {
			selected.push(this.addressBookOutsideTree);
		}

		this.tblTitle.title = selected.length ?
			selected.map(r => r.name).join(", ") :
			this.typeRadio.options.find(o => o.value == this.typeRadio.value)?.text ?? "";
	}

	/**
	 * Filters the contacts on the selected address books and groups. A contact matches when it's in one of them.
	 */
	private applyAddressBookFilter(records: AddressBookTreeRecord[]) {
		const filter = AddressBookTree.contactFilter(records);

		if (filter) {
			this.contactGrid.store.setFilter("addressbook", filter);
		} else {
			this.contactGrid.store.clearFilter("addressbook");
		}
	}

	/**
	 * Query parameters for exports and labels: all contacts that match the filters in the order of the grid, not just
	 * the page that is loaded
	 */
	private exportParams() {
		return {
			filter: structuredClone(this.contactGrid.store.queryParams.filter),
			sort: this.contactGrid.store.sort
		};
	}

	/**
	 * Moves the dropped contacts to an address book, or adds them to a group. A contact that moves to a group in
	 * another address book leaves the groups of its old address book.
	 */
	private async dropContacts(contacts: Contact[], dropTarget: AddressBookTreeRecord) {
		await Promise.all(contacts.map(contact => {
			if (dropTarget.type === "addressbook") {
				if (contact.addressBookId == dropTarget.entityId) {
					return;
				}

				return contactDS.update(contact.id, {
					addressBookId: dropTarget.entityId,
					groups: []
				});
			}

			const sameAddressBook = contact.addressBookId == dropTarget.addressBookId,
				groups = sameAddressBook ? [...(contact.groups ?? [])] : [];

			if (sameAddressBook && groups.includes(dropTarget.entityId)) {
				return;
			}

			groups.push(dropTarget.entityId);

			return contactDS.update(contact.id, {
				addressBookId: dropTarget.addressBookId,
				groups
			});
		}));
	}

	/**
	 * The first selected address book or group in the tree. New and imported contacts go into its address book.
	 */
	private selectedAddressBook(): AddressBookTreeRecord | undefined {
		return this.addressBookTree.rowSelection?.getSelected()[0]?.record as AddressBookTreeRecord | undefined ??
			this.addressBookOutsideTree;
	}

	/**
	 * Adding and importing contacts needs create permission on the selected address book, like the server checks. Without
	 * a selection the contact goes into the default address book, which the user picks in the dialog.
	 */
	private updateCreateButtons() {
		const selected = this.selectedAddressBook(),
			mayCreate = !selected || selected.permissionLevel >= AclLevel.CREATE;

		this.addButton.disabled = !mayCreate;
		this.importButton.disabled = !mayCreate;
	}

	/**
	 * A dialog for a new contact or organization in the selected address book
	 */
	private newContactDialog(isOrganization: boolean) {
		const dlg = new ContactDialog(isOrganization),
			selected = this.selectedAddressBook();

		if (selected) {
			dlg.form.findField("addressBookId")!.value = selected.addressBookId;
		}

		return dlg;
	}

	/**
	 * Shows the contacts of an address book, for the route addressbook/{id}
	 */
	public async showAddressBook(addressBookId: EntityID) {
		this.routedAddressBookId = addressBookId;

		await this.loadTree();

		await this.selectAddressBook(addressBookId);
	}

	protected createWest(): Component {
		return comp({
				cls: "scroll",
				width: 300
			},
			// the sidebar buttons go on the "All contacts" row to save space
			comp({cls: "addressbook-west-types"},
				this.typeRadio = radio({
					type: "list",
					options: [
						{value: "allcontacts", text: t("All contacts"), icon: "select_all"},
						{value: "starred", text: t("Starred"), icon: "star"},
						{value: "orgs", text: t("Organization"), icon: "business"},
						{value: "contacts", text: t("Contacts"), icon: "person"}
					],
					value: this.startInType(),
					listeners: {
						change: ({newValue}) => {
							this.applyTypeFilter(newValue);
							void this.contactGrid.store.load();
						},
						render: ({target}) => {
							// a click, not change, because "All contacts" is usually selected already
							target.el.addEventListener("click", (ev) => {
								if (ev.target instanceof HTMLInputElement && target.value == "allcontacts") {
									this.clearAddressBookFilter();
								}
							});
						}
					}
				}),
				tbar({cls: "addressbook-west-tools"},
					this.hideWestButton(),
					this.closeWestButton()
				)
			),
			tbar({},
				this.selectAllCheckbox = checkbox({
					listeners: {
						change: ({newValue}) => {
							const rs = this.addressBookTree.rowSelection!;
							newValue ? rs.selectAll() : rs.clear();
						}
					}
				}),
				h4(t("Address books")),
				'->',
				searchbtn({
					listeners: {
						input: ({text}) => {
							this.addressBookTree.filter(text);
						}
					}
				}),
				btn({
					icon: "add",
					hidden: !modules.get("community", "addressbook")?.userRights.mayChangeAddressbooks,
					handler: () => {
						const dlg = new AddressBookDialog();

						dlg.form.on("save", () => {
							void this.addressBookTree.store.load();
						});

						dlg.show();
					}
				})
			),
			this.addressBookTree = addressbooktree({
				cls: "no-row-lines",
				dropOn: true,
				sortableGroup: "contactgrid-addressbooktree",
				rowSelectionConfig: {
					multiSelect: true,
					listeners: {
						selectionchange: ({selected}) => {
							this.selectAllCheckbox.value = selected.length > 0 && selected.length == this.addressBookTree.store.count();
							if (!selected.length && this.addressBookOutsideTree) {
								// the selection was cleared to show an address book that isn't in the tree
								return;
							}
							this.addressBookOutsideTree = undefined;
							this.applyAddressBookFilter(selected.map((row) => row.record as AddressBookTreeRecord));
							this.updateCreateButtons();
							void this.contactGrid.store.load();
						}
					}
				},
				listeners: {
					drop: async ({target, dragDataSet, toIndex}) => {
						const contacts = ((dragDataSet.selectedRowIndexes ?? []) as SelectedRow<any>[]).map(row => row.record as Contact),
							dropTarget = target.store.get(toIndex) as AddressBookTreeRecord | undefined;

						if (!dropTarget || !contacts.length) {
							return;
						}

						if (client.user.confirmOnMove) {
							const confirm = await Window.confirm(t('Are you sure you want to move the item(s)?'), t("Confirm"));

							if (!confirm) {
								return
							}
						}

						try {
							await this.dropContacts(contacts, dropTarget);
						} catch (e) {
							void Window.error(e);
						}

						void this.contactGrid.store.load();
					}
				}
			}),
			this.addressBookTree.moreToolbar,
			filterpanel({
				flex: 1,
				store: this.contactGrid.store,
				entityName: "Contact"
			})
		);
	}

	protected createCenter(): Component {
		this.contactGrid = contactgrid({
			stateId: "addressbook-contactgrid",
			draggableRows: true,
			sortableGroup: "contactgrid-addressbooktree",
			rowSelectionConfig: {
				multiSelect: true,
				listeners: {
					selectionchange: ({selected}) => {
						const contactIds = selected.map((row) => row.record.id);

						if (contactIds[0]) {
							router.goto("contact/" + contactIds[0]);
						}
					}
				}
			},
			listeners: {
				rowdblclick: async ({target, storeIndex}) => {
					const contact = target.store.get(storeIndex)!;
					if (contact.permissionLevel < AclLevel.WRITE) {
						return;
					}
					const dlg = new ContactDialog(contact.isOrganization);
					dlg.show();
					await dlg.load(contact.id);
				}
			}
		});

		// every change of the address books or the type loads the contacts
		this.contactGrid.store.on("beforeload", () => this.updateTitle());

		return comp({
				cls: "vbox bg-lowest"
			},
			tbar({cls: "bg-mid border-bottom"},
				this.showWestButton(),
				this.openWestButton(),
				this.tblTitle = tabletitle({
					store: this.contactGrid.store,
					countEntityText: t("contacts")
				}),
				'->',
				searchbtn({
					listeners: {
						input: ({text}) => {
							this.contactGrid.store.setFilter("search", {text});
							void this.contactGrid.store.load();
						}
					}
				}),
				this.addButton = btn({
					title: t("Add"),
					icon: "add",
					cls: "primary filled",
					menu: menu({},
						btn({
							icon: "person",
							text: t("Contact"),
							handler: () => {
								const dlg = this.newContactDialog(false);

								dlg.form.on("submit", () => {
									void this.contactGrid.store.load();
								});

								dlg.show();
							}
						}),
						btn({
							icon: "business",
							text: t("Organization"),
							handler: () => {
								const dlg = this.newContactDialog(true);

								dlg.form.on("submit", () => {
									void this.contactGrid.store.load();
								});

								dlg.show();
							}
						})
					)
				}),
				btn({
					icon: "more_vert",
					menu: menu({
							isDropdown: true
						},
						this.contactGrid.getVisibleColumnButton(),
						hr(),
						this.importButton = btn({
							icon: "cloud_upload",
							text: t("Import"),
							handler: () => {
								void Import.fromFile(
									'Contact',
									".csv, .vcf, text/vcard, .json, .xlsx",
									{addressBookId: this.selectedAddressBook()?.addressBookId ?? client.user.addressBookSettings?.defaultAddressBookId},
									{
										// These fields can be selected to update contacts if ID or e-mail matches
										lookupFields: {'id': "ID", 'email': 'E-mail'},

										// This hash map is used to aid in auto selecting the right mappings. Key is possible header in CSV and value is property name in Group-Office
										aliases: {
											"Given name": "firstName",
											"First name": "firstName",

											"Middle name": "middleName",

											"Family Name": "lastName",
											"Last Name": "lastName",

											"Job Title": "jobTitle",
											"Suffix": "suffixes",
											"Web page": {field: "urls[].url", fixed: {"type": "homepage"}},
											"Birthday": {field: "dates[].date", fixed: {"type": "birthday"}},
											"Anniversary": {field: "dates[].date", fixed: {"type": "anniversary"}},

											"E-mail 1 - Value": {
												field: "emailAddresses[].email",
												related: {"type": "E-mail 1 - Type"}
											},
											"email": {field: "emailAddresses[].email", fixed: {"type": "work"}},
											"E-mail Address": {
												field: "emailAddresses[].email",
												fixed: {"type": "work"}
											},
											"E-mail 2 Address": {
												field: "emailAddresses[].email",
												fixed: {"type": "work"}
											},
											"E-mail 3 Address": {
												field: "emailAddresses[].email",
												fixed: {"type": "work"}
											},
											"E-mail": {field: "emailAddresses[].email", fixed: {"type": "work"}},

											"Primary Phone": {field: "phoneNumbers[].number", fixed: {"type": "work"}},
											"Home Phone": {field: "phoneNumbers[].number", fixed: {"type": "home"}},
											"Home Phone 2": {field: "phoneNumbers[].number", fixed: {"type": "home"}},

											"Business Phone": {field: "phoneNumbers[].number", fixed: {"type": "work"}},
											"Business Phone 2": {
												field: "phoneNumbers[].number",
												fixed: {"type": "work"}
											},

											"Mobile Phone": {field: "phoneNumbers[].number", fixed: {"type": "cell"}},
											"Pager": {field: "phoneNumbers[].number", fixed: {"type": "other"}},
											"Home Fax": {field: "phoneNumbers[].number", fixed: {"type": "fax"}},

											"Other Phone": {field: "phoneNumbers[].number", fixed: {"type": "other"}},
											"Other Fax": {field: "phoneNumbers[].number", fixed: {"type": "fax"}},

											"Home Street": {
												field: "addresses[].street",
												fixed: {type: "home"},
												related: {
													city: "Home City",
													state: "Home State",
													zipCode: "Home Postal Code",
													country: "Home Country"
												}
											},
											"Business Street": {
												field: "addresses[].street",
												fixed: {type: "work"},
												related: {
													city: "Business City",
													state: "Business State",
													zipCode: "Business Postal Code",
													country: "Business Country"

												}
											},
											"Other Street": {
												field: "addresses[].street",
												fixed: {type: "other"},
												related: {
													city: "Other City",
													state: "Other State",
													zipCode: "Other Postal Code",
													country: "Other Country"

												}
											},

											"Company": "organizations"
										},

										// Fields with labels and possible subproperties.
										// For example e-mail and type of an array of e-mail addresses should be grouped together.
										fields: {
											prefixes: {label: t("Prefixes")},
											initials: {label: t("Initials")},
											salutation: {label: t("Salutation")},
											color: {label: t("Color")},
											firstName: {label: t("First name")},
											middleName: {label: t("Middle name")},
											lastName: {label: t("Last name")},
											name: {label: t("Name")},
											suffixes: {label: t("Suffixes")},
											gender: {label: t("Gender")},
											notes: {label: t("Notes")},
											isOrganization: {label: t("Is organization")},
											IBAN: {label: t("IBAN")},
											registrationNumber: {label: t("Registration number")},
											vatNo: {label: t("VAT number")},
											vatReverseCharge: {label: t("Reverse charge VAT")},
											debtorNumber: {label: t("Debtor number")},
											photoBlobId: {label: t("Photo blob ID")},
											language: {label: t("Language")},
											jobTitle: {label: t("Job title")},
											uid: {label: t("UUID")},
											//starred: {label: t("Starred")},

											"emailAddresses": {
												label: t("E-mail addresses"),
												properties: {
													"email": {label: t("E-mail")},
													"type": {label: t("Type")}
												}
											},

											"dates": {
												label: t("Dates"),
												properties: {
													"date": {label: t("Date")},
													"type": {label: t("Type")}
												}
											},

											"phonenumbers": {
												label: t("Phone numbers"),
												properties: {
													"number": {label: t("Number")},
													"type": {label: t("Type")}
												}
											},

											"urls": {
												label: t("URL's"),
												properties: {
													"url": {label: t("URL")},
													"type": {label: t("Type")}
												}
											},

											"addresses": {
												label: t("Addresses"),
												properties: {
													"type": {label: t("Type")},
													"street": {label: t("Street")},
													"street 2": {label: t("Street 2")},
													"zipCode": {label: t("ZIP code")},
													"city": {label: t("City")},
													"state": {label: t("State")},
													"country": {label: t("Country")},
													"countryCode": {label: t("Country code")},
													"latitude": {label: t("Latitude")},
													"longitude": {label: t("Longitude")}
												}
											}
										}
									});
							}
						}),
						btn({
							icon: "cloud_download",
							text: t("Export"),
							disabled: !modules.get("community", "addressbook")?.userRights.mayExportContacts,
							menu: menu({
									isDropdown: true
								},
								btn({
									icon: "contact_mail",
									text: t("vCard (Virtual Contact File)"),
									handler: () => {
										Export.toFile(
											"Contact",
											this.exportParams(),
											"vcf"
										);
									}
								}),
								btn({
									icon: "unknown_document",
									text: t("Microsoft Excel"),
									handler: () => {
										Export.toFile(
											"Contact",
											this.exportParams(),
											"xlsx"
										);
									}
								}),
								btn({
									icon: "csv",
									text: "Comma Separated Values",
									handler: () => {
										Export.toFile(
											"Contact",
											this.exportParams(),
											"csv"
										);
									}
								}),
								btn({
									icon: "html",
									text: t("Web page") + " (HTML)",
									handler: () => {
										Export.toFile(
											"Contact",
											this.exportParams(),
											"html"
										);
									}
								}),
								btn({
									icon: "text_snippet",
									text: "JSON",
									handler: () => {
										Export.toFile(
											"Contact",
											this.exportParams(),
											"json"
										);
									}
								}),
								hr(),
								btn({
									icon: "print",
									text: t("Labels"),
									handler: () => {
										const dlg = new LabelsDialog(this.exportParams());

										dlg.show();
									}
								})
							)
						}),
						hr(),
						btn({
							icon: "merge",
							text: t("Look for duplicates"),
							handler: () => {
								const dlg = new DuplicateDialog();

								dlg.show();
							}
						})
					)
				}),
				mstbar({
						table: this.contactGrid
					},
					"->",
					btn({
						icon: "merge",
						title: t("Merge"),
						handler: async (btn) => {
							const confirm = await Window.confirm(t("Are you sure you want to merge the selected items? This can't be undone."), t("Confirm"));

							if (!confirm) {
								return
							}

							const ids = this.contactGrid!.rowSelection!.getSelected().map((row) => row.record.id);

							try {
								await contactDS.merge(ids);
								btn.parent!.hide();
							} catch (e) {
								void Window.error(e);
							}
						}
					}),
					btn({
						icon: "delete",
						title: t("Delete"),
						handler: async (btn) => {
							const ids = this.contactGrid!.rowSelection!.getSelected().map((row) => row.record.id);

							if (await contactDS.confirmDestroy(ids) !== false) {
								btn.parent!.hide();
							}
						}
					})
				)
			),
			comp({
					cls: "scroll bg-lowest",
					flex: 1,
				},
				this.contactGrid
			)
		);
	}

	protected createEast(): Component {
		return new ContactDetail();
	}

	public showContact(contactId: EntityID) {
		this.activatePanel(this.east);
		void (this.east as DetailPanel).load(contactId);
	}
}