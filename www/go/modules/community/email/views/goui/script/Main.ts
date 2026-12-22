import {btn, Button, CheckboxField, checkbox, comp, Component, EntityID, fab, Menu, menu, router, SearchButton, searchbtn, tbar, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client, emptystate, modules, MainThreeColumnPanel, TableTitle, tabletitle, userDS} from "@intermesh/groupoffice-core";
import {EmailGrid, ListView} from "./EmailGrid.js";
import {EmailListMenu} from "./EmailListMenu.js";
import {SearchActions} from "./searchActions.js";
import {showAdvancedSearch} from "./AdvancedSearchWindow.js";
import {labelItem, mailboxName} from "./emailActions.js";
import {AdvancedSearch, listFilters, ListState} from "./listFilters.js";
import {EmailDetail} from "./EmailDetail.js";
import {emailAccountDS, Mailbox} from "./Index.js";
import {composeNew} from "./composeActions.js";
import {addAccount} from "./AccountWindow.js";
import {DRAG_GROUP, MailboxTree} from "./MailboxTree.js";
import {usesModule} from "./newMail.js";

export {ACCOUNT_ACTIONS} from "./MailboxTree.js";
export type {AccountAction} from "./MailboxTree.js";

/**
 * The new e-mail client: the accounts with their mailboxes, the messages of a mailbox and a message
 */
export class Main extends MainThreeColumnPanel<Component, Component, EmailDetail> {
	private readonly mailboxTree = new MailboxTree();
	private emailGrid!: EmailGrid;
	/** The name of the mailbox above the number of messages */
	private tableTitle!: TableTitle;
	private searchButton!: SearchButton;
	/** The menu in the search field with actions on all results */
	private searchActions!: SearchActions;
	private filterButton!: Button;
	/** The floating "New message" button, for when the folders with the "New message" button aren't visible */
	private newMessageFab!: Button;
	/** Search all mailboxes of the account, see {@link ListState.allMailboxes} */
	private searchAllSwitch!: CheckboxField;
	/** Under the switch: a menu doesn't show the hint of a field */
	private searchAllHint!: Component;
	/** What the list shows */
	private listState: ListState = {allMailboxes: false, unread: false, flagged: false, hasAttachment: false};
	/** Counts the loads of the list, see {@link loadList} */
	private listRun = 0;
	/** The mailbox of the route, selected once the tree has loaded */
	private routedMailboxId?: EntityID;
	private treeLoaded = false;
	/** Selecting the mailbox that opens by default, which leaves the route alone */
	private selectingDefault = false;

	constructor() {
		super("mail");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		// the labels of the account of the list changed, see LabelsPanel
		emailAccountDS.on("change", ({changes}) => {
			const accountId = this.listState.accountId;
			if (accountId !== undefined && changes.updated?.some(id => id == accountId)) {
				void emailAccountDS.single(accountId).then(account => {
					if (this.listState.accountId == accountId && JSON.stringify(account.labels) != JSON.stringify(this.emailGrid.labels)) {
						this.emailGrid.labels = account.labels;
						// the label of the filter was deleted
						if (this.listState.label && !account.labels.some(l => l.keyword == this.listState.label)) {
							this.listState.label = undefined;
						}
						void this.loadList();
					}
				}).catch(() => {});
			}
		});
		this.showNewMessageFab();
		this.applyCollapseThreads(this.collapseThreads());
		this.emailGrid.view = this.listView();

		this.on("render", async () => {
			await this.mailboxTree.load();
			this.treeLoaded = true;
			void this.selectMailbox(this.routedMailboxId ?? this.firstInbox(), this.routedMailboxId === undefined);
		});
	}

	/**
	 * The mailboxes of the tree, by ID
	 */
	private get mailboxes() {
		return this.mailboxTree.mailboxes;
	}

	/**
	 * The accounts of the tree, by ID
	 */
	private get accounts() {
		return this.mailboxTree.accounts;
	}

	/**
	 * Show the messages of a mailbox, from the route `mail/<accountId>/<mailboxId>`
	 */
	public showMailbox(mailboxId: EntityID) {
		this.routedMailboxId = mailboxId;
		if (this.treeLoaded) {
			void this.selectMailbox(mailboxId);
		}
	}

	/**
	 * The inbox of the first account, or its first mailbox, which opens when the route names no mailbox
	 */
	private firstInbox(): EntityID | undefined {
		const accountId = Object.keys(this.accounts)[0];
		const mailboxes = Object.values(this.mailboxes).filter(m => m.emailAccountId == accountId);
		return (mailboxes.find(m => m.role === "inbox") ?? mailboxes[0])?.id;
	}

	/**
	 * Select a mailbox in the tree, which shows its messages and puts it in the route
	 *
	 * @param mailboxId The mailbox
	 * @param isDefault The mailbox that opens when the route names none
	 */
	private async selectMailbox(mailboxId: EntityID | undefined, isDefault = false) {
		const mailbox = this.mailboxes[mailboxId ?? ""];
		if (!mailbox || this.mailboxTree.selectedNode().mailbox?.id == mailbox.id) {
			return;
		}
		if (isDefault && router.getPath() === "mail") {
			// replaced, so the back button doesn't stop at the panel without a mailbox
			history.replaceState(history.state, "", "#" + this.mailboxRoute(mailbox));
		}
		this.selectingDefault = isDefault;
		try {
			if (!await this.mailboxTree.select(mailbox.id)) {
				// not in the tree, like an unsubscribed mailbox: the messages are shown without selecting it
				this.listMailbox(mailbox.id);
			}
		} finally {
			this.selectingDefault = false;
		}
	}

	private mailboxRoute(mailbox: Mailbox): string {
		return "mail/" + mailbox.emailAccountId + "/" + mailbox.id;
	}

	private listMailbox(mailboxId: EntityID) {
		if (this.listState.mailboxId == mailboxId) {
			// the name may have changed
			this.updateTitle();
			return;
		}
		const mailbox = this.mailboxes[mailboxId];
		const labels = mailbox ? this.accounts[mailbox.emailAccountId]?.labels ?? [] : [];
		this.emailGrid.labels = labels;
		// a label of another account
		if (this.listState.label && !labels.some(l => l.keyword == this.listState.label)) {
			this.listState.label = undefined;
		}
		this.listState.mailboxId = mailboxId;
		this.listState.accountId = mailbox?.emailAccountId;
		this.listState.fullTextSearch = !!(mailbox && this.accounts[mailbox.emailAccountId]?.fullTextSearch);
		this.searchAllHint.hidden = this.listState.fullTextSearch;
		void this.loadList();
	}

	/**
	 * Load the list with the filters of {@link listState}
	 *
	 * A search in the bodies can fail, like when it takes the mail server too long. The list shows the error, and then
	 * what the search finds in the subjects and addresses.
	 */
	private async loadList() {
		const run = ++this.listRun;
		this.setListFilters(listFilters(this.listState));
		this.searchActions.update();
		this.updateTitle();
		this.updateFilterButton();
		try {
			await this.emailGrid.store.load();
		} catch (e) {
			const search = this.listState.search;
			if (run == this.listRun && search && ("text" in search || ("advanced" in search && search.advanced.body))) {
				this.setListFilters(listFilters(this.listState, false));
				void this.emailGrid.store.load();
			}
		}
	}

	private setListFilters(filters: Record<string, any>) {
		for (const [key, filter] of Object.entries(filters)) {
			this.emailGrid.store.setFilter(key, filter);
		}
	}

	private updateTitle() {
		const mailbox = this.mailboxes[this.listState.mailboxId ?? ""];
		this.tableTitle.title = this.listState.search && this.listState.allMailboxes
			? t("All folders")
			: mailbox ? (mailbox.isFavorite && mailbox.favoriteName) || mailboxName(mailbox) : "";
	}

	/**
	 * The mailbox of the list, or undefined while it shows the search in all mailboxes of the account
	 */
	private listedMailbox(): Mailbox | undefined {
		return this.mailboxes[this.emailGrid.store.getFilter("mailbox")?.inMailbox ?? ""];
	}

	private updateFilterButton() {
		const active = this.listState.unread || this.listState.flagged || this.listState.hasAttachment || !!this.listState.label;
		this.filterButton.el.classList.toggle("accent", active);
		this.filterButton.el.classList.toggle("filled", active);
	}

	/**
	 * The filter menu: unread, flagged, with attachments and the labels of the account of the list
	 */
	private updateFilterMenu(filterMenu: Menu) {
		const state = this.listState;
		const change = (changes: Partial<ListState>) => {
			Object.assign(state, changes);
			void this.loadList();
		};
		filterMenu.items.clear();
		filterMenu.items.add(
			btn({icon: state.unread ? "check" : "mark_email_unread", text: t("Unread"), handler: () => change({unread: !state.unread})}),
			btn({icon: state.flagged ? "check" : "flag", text: t("Flagged"), handler: () => change({flagged: !state.flagged})}),
			btn({icon: state.hasAttachment ? "check" : "attach_file", text: t("Has attachments"), handler: () => change({hasAttachment: !state.hasAttachment})})
		);
		if (this.emailGrid.labels.length) {
			filterMenu.items.add(comp({tagName: "hr"}));
		}
		for (const label of this.emailGrid.labels) {
			// one label at a time, like the old module
			filterMenu.items.add(labelItem(label, label.keyword == state.label,
				() => change({label: label.keyword == state.label ? undefined : label.keyword})));
		}
		if (state.unread || state.flagged || state.hasAttachment || state.label) {
			filterMenu.items.add(
				comp({tagName: "hr"}),
				btn({icon: "filter_list_off", text: t("All messages"), handler: () => change({unread: false, flagged: false, hasAttachment: false, label: undefined})})
			);
		}
	}

	/**
	 * Search the messages from an address, in the search field like a search of the user
	 */
	/**
	 * Open the advanced search, with the one of the list if it has one
	 */
	private openAdvancedSearch() {
		const search = this.listState.search;
		const accountId = this.listState.accountId;
		showAdvancedSearch({
			search: search && "advanced" in search ? search.advanced : undefined,
			allMailboxes: this.listState.allMailboxes,
			fullTextSearch: !!this.listState.fullTextSearch,
			labels: accountId === undefined ? [] : this.accounts[accountId]?.labels ?? [],
			onSearch: (advanced, allMailboxes) => this.advancedSearch(advanced, allMailboxes)
		});
	}

	/**
	 * Search with the advanced search, or stop searching without one. The search field shows that an advanced search is
	 * active, and typing in it replaces it.
	 */
	private advancedSearch(advanced: AdvancedSearch | undefined, allMailboxes: boolean) {
		this.listState.allMailboxes = allMailboxes;
		this.searchAllSwitch.value = allMailboxes;
		if (!advanced) {
			// fires input, which loads the list without a search
			this.searchButton.reset();
			return;
		}
		this.searchButton.searchField.value = "";
		this.searchButton.searchField.placeholder = t("Advanced search");
		this.searchButton.text = t("Advanced search");
		this.searchButton.el.classList.add("accent", "filled");
		this.listState.search = {advanced};
		void this.loadList();
	}

	private searchSender(email: string) {
		this.searchButton.searchField.value = email;
		this.searchButton.text = email;
		this.searchButton.el.classList.add("accent", "filled");
		this.listState.search = {from: email};
		void this.loadList();
	}

	protected createWest() {
		this.mailboxTree.on("mailboxselect", ({mailbox}) => {
			this.routedMailboxId = mailbox.id;
			// the route of a message in this mailbox stays, and so does a route like mail/email/<id>
			if (!this.selectingDefault && !router.getPath().startsWith(this.mailboxRoute(mailbox) + "/")) {
				router.setPath(this.mailboxRoute(mailbox));
			}
			this.listMailbox(mailbox.id);
		});

		// the toolbar with "New message" stays on top, only the folders scroll
		return comp({
				cls: "vbox",
				width: 280
			},
			tbar({cls: "table-aligned"},
				btn({
					flex: 1,
					icon: "edit",
					cls: "filled primary",
					text: t("New message"),
					handler: () => composeNew({accountId: this.mailboxTree.selectedNode().accountId, template: true})
				}),

				this.hideWestButton(),
				this.closeWestButton()
			),
			comp({cls: "scroll", flex: 1},
				this.mailboxTree,
				// who may create accounts
				modules.isAvailable("community", "email", undefined, "mayChangeAccounts") ? tbar({},
					btn({icon: "add", text: t("Add account"), handler: () => addAccount()})
				) : comp()
			)
		);
	}

	protected createCenter() {
		this.emailGrid = new EmailGrid();
		this.emailGrid.stateId = "email-emailGrid";
		// onto a mailbox in the tree
		this.emailGrid.sortableGroup = DRAG_GROUP;
		this.emailGrid.draggableRows = true;
		this.mailboxTree.messageList = this.emailGrid;
		this.emailGrid.rowSelectionConfig = {
			multiSelect: true,
			listeners: {
				selectionchange: ({selected}) => {
					// several selected rows are for the actions of the menu of the list
					const id = selected.length == 1 ? selected[0].record.id : undefined;
					const mailbox = this.listedMailbox();
					if (id) {
						void router.goto(mailbox ? this.mailboxRoute(mailbox) + "/" + id : "mail/email/" + id);
					}
				}
			}
		};
		// the menu opens with a right click or a swipe, the rows have no menu button
		new EmailListMenu(this.emailGrid, {
			mailbox: () => this.listedMailbox(),
			mailboxes: (accountId) => Object.values(this.mailboxes).filter(m => m.emailAccountId == accountId),
			account: (accountId) => this.accounts[accountId],
			accounts: () => Object.values(this.accounts),
			collapseThreads: () => this.collapseThreads(),
			searchSender: (email) => this.searchSender(email)
		});

		this.emailGrid.emptyState = emptystate({
			store: this.emailGrid.store,
			icon: "mail",
			heading: t("No messages"),
			description: t("Select a mailbox. New messages come in within a minute.")
		});

		this.searchActions = new SearchActions({
			filter: () => this.listState.search ? this.emailGrid.store.queryParams.filter : undefined,
			mailbox: () => this.listedMailbox(),
			accountId: () => this.listState.accountId,
			mailboxes: (accountId) => Object.values(this.mailboxes).filter(m => m.emailAccountId == accountId),
			account: (accountId) => this.accounts[accountId],
			mask: (masked) => masked ? this.emailGrid.mask() : this.emailGrid.unmask()
		});

		const center = comp({
				// positioned, for the floating "New message" button
				cls: "vbox bg-lowest email-center"
			},
			tbar({
					cls: "bg-mid border-bottom table-aligned"
				},
				this.showWestButton(),
				this.openWestButton(),
				this.tableTitle = tabletitle({
					store: this.emailGrid.store
				}),
				"->",
				this.filterButton = btn({
					icon: "filter_list",
					title: t("Filter"),
					menu: menu({
						listeners: {
							beforeshow: ({target}) => this.updateFilterMenu(target)
						}
					})
				}),
				this.searchButton = searchbtn({
					listeners: {
						input: ({text}) => {
							this.searchButton.searchField.placeholder = t("Search") + "...";
							this.listState.search = text ? {text} : undefined;
							void this.loadList();
						},
						// the button shows the text of the field when it closes, which is empty for an advanced search
						close: () => {
							if (this.listState.search && "advanced" in this.listState.search) {
								this.searchButton.text = t("Advanced search");
							}
						}
					}
				}),
				btn({
					icon: "more_vert",
					title: t("More options"),
					menu: menu({},
						// the visible columns of the table; in compact rows, which have no columns, the sort
						this.emailGrid.getVisibleColumnButton(),
						this.searchAllSwitch = checkbox({
							type: "switch",
							label: t("Search all folders"),
							value: this.listState.allMailboxes,
							listeners: {
								change: ({newValue}) => {
									this.listState.allMailboxes = !!newValue;
									if (this.listState.search) {
										void this.loadList();
									}
								}
							}
						}),
						this.searchAllHint = comp({
							cls: "email-menu-hint",
							text: t("Without a full-text index on the mail server, only the subjects and addresses are searched in all folders")
						}),
						checkbox({
							type: "switch",
							label: t("Compact list"),
							value: this.listView() === "compact",
							listeners: {
								change: ({newValue}) => void this.setListView(newValue ? "compact" : "table")
							}
						}),
						checkbox({
							type: "switch",
							label: t("Group by conversation"),
							value: this.collapseThreads(),
							listeners: {
								change: ({newValue}) => void this.setCollapseThreads(!!newValue)
							}
						})
					)
				})
			),
			this.createChooseNotice(),
			comp({
					cls: "scroll bg-lowest",
					flex: 1
				},
				this.emailGrid
			),
			// on a phone the folders with the "New message" button are hidden, see showNewMessageFab()
			this.newMessageFab = fab({
				icon: "edit",
				title: t("New message"),
				handler: () => composeNew({accountId: this.mailboxTree.selectedNode().accountId, template: true})
			})
		);
		// after the clear button, like the advanced search and the buttons "Move all" and "Delete all" in the search of
		// the old module
		this.searchButton.searchField.addButton(btn({
			icon: "tune",
			title: t("Advanced search"),
			handler: () => this.openAdvancedSearch()
		}));
		this.searchButton.searchField.addButton(this.searchActions.button);
		return center;
	}

	/**
	 * Tells a user who still uses the old e-mail module that their mail isn't synced here, with a button to choose this
	 * module
	 */
	private createChooseNotice(): Component {
		const notice = comp({cls: "hbox gap pad border-bottom email-choose-notice", hidden: usesModule()},
			comp({
				flex: 1,
				text: t("New mail isn't loaded here, because you use the E-mail module. If you choose the Mail module, your mail is synced to it, and e-mail that you start elsewhere and your phone (ActiveSync) use it too. You can change it back in your settings.")
			}),
			btn({
				cls: "filled primary",
				text: t("Use the Mail module"),
				handler: async (button) => {
					button.disabled = true;
					try {
						await userDS.update(client.user.id, {mailSettings: {mailClient: "email"}} as any);
						notice.hidden = true;
						// asks the server to sync the accounts
						await this.mailboxTree.load();
						void this.selectMailbox(this.firstInbox(), true);
					} catch (e: any) {
						void Window.error(e.description ?? e);
					} finally {
						button.disabled = false;
					}
				}
			})
		);
		return notice;
	}

	protected createEast() {
		const detail = new EmailDetail();
		detail.searchSender = (email) => this.searchSender(email);
		detail.accounts = () => Object.values(this.accounts);
		detail.mailboxesOf = (accountId) => Object.values(this.mailboxes).filter(m => m.emailAccountId == accountId);
		// the back button first, like in the notes module: on a phone the buttons don't fit and the last ones move into a menu
		detail.toolbar.items.insert(0, this.hideEastButton(), this.closeEastButton());
		return detail;
	}

	/**
	 * Whether the user sees a thread as one row with its messages in the detail, see the user setting collapseThreads
	 */
	private collapseThreads(): boolean {
		return (client.user as any).mailSettings?.collapseThreads ?? true;
	}

	private applyCollapseThreads(collapse: boolean) {
		(this.emailGrid.store.queryParams as any).collapseThreads = collapse;
		this.tableTitle.countEntityText = collapse ? t("conversations") : t("messages");
		const column = this.emailGrid.findColumnById("thread");
		if (column) {
			column.hidden = !collapse;
		}
		this.east.showThread = collapse;
	}

	/**
	 * Compact rows or a table, see the user setting listView
	 */
	private listView(): ListView {
		return (client.user as any).mailSettings?.listView === "table" ? "table" : "compact";
	}

	/**
	 * Show the list as compact rows or a table, and save it as a setting of the user
	 */
	private async setListView(view: ListView) {
		this.emailGrid.view = view;
		try {
			await userDS.update(client.user.id, {mailSettings: {listView: view}} as any);
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * Group the list by conversation or not, and save it as a setting of the user
	 */
	private async setCollapseThreads(collapse: boolean) {
		this.applyCollapseThreads(collapse);
		void this.emailGrid.store.load();
		try {
			await userDS.update(client.user.id, {mailSettings: {collapseThreads: collapse}} as any);
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * Show the floating "New message" button on a phone, where the folders slide out, and on a larger screen when the
	 * user hid the folders
	 */
	private showNewMessageFab() {
		const update = () => this.newMessageFab.el.classList.toggle("for-small-device", !this.west.hidden);
		this.west.on("show", update);
		this.west.on("hide", update);
		// the folders may be hidden by the state of the panel
		this.on("render", update);
		update();
	}

	public showEmail(id: EntityID) {
		this.activatePanel(this.east);
		void this.east.load(id);
	}
}
