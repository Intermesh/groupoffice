import {btn, Button, comp, Component, EntityID, Menu, menu, router, searchbtn, t, tbar, Tree, tree, TreeRecord, Window} from "@intermesh/goui";
import {AclLevel, client, emptystate, MainThreeColumnPanel, modules, tabletitle} from "@intermesh/groupoffice-core";
import {EmailGrid} from "./EmailGrid.js";
import {EmailDetail} from "./EmailDetail.js";
import {EmailAccount, emailAccountDS, Mailbox, mailboxDS} from "./Index.js";
import {showFilters} from "./FilterWindow.js";
import {showVacation} from "./VacationWindow.js";
import {composeNew} from "./composeActions.js";

/**
 * The extension point of the actions on an e-mail account, in the menu of its mailboxes: another module adds an action
 * with `modules.register({..., extensions: {[ACCOUNT_ACTIONS]: [{icon, text, handler}]}})`.
 */
export const ACCOUNT_ACTIONS = "community/email/accountActions";

/**
 * An action of the {@link ACCOUNT_ACTIONS} extension point
 */
export interface AccountAction {
	icon?: string,
	text: string,
	/** Whether the action applies to the account, eg. by its permissionLevel. Without it, it applies to all. */
	isAvailable?: (account: EmailAccount) => boolean,
	handler: (account: EmailAccount) => void
}

const ROLE_ICONS: Record<string, string> = {
	inbox: "inbox",
	sent: "send",
	drafts: "draft",
	trash: "delete",
	junk: "report",
	archive: "archive",
	all: "all_inbox"
};

/**
 * The new e-mail client: the accounts with their mailboxes, the messages of a mailbox and a message
 */
export class Main extends MainThreeColumnPanel<Component, Component, EmailDetail> {
	private mailboxTree!: Tree;
	private emailGrid!: EmailGrid;
	private reloadTimeout?: any;
	private mailboxMenuButton!: Button;
	private favoriteButton!: Button;
	private renameFavoriteButton!: Button;
	private startPageButton!: Button;
	/** The mailboxes in the tree, by ID */
	private mailboxes: Record<string, Mailbox> = {};
	private accounts: Record<string, EmailAccount> = {};
	private filtersSeparator!: Component;
	private filtersButton!: Button;
	private vacationButton!: Button;
	private mailboxMenu!: Menu;
	/** The buttons of the {@link ACCOUNT_ACTIONS} in the mailbox menu */
	private accountActionItems: Component[] = [];
	/** The mailbox of the route, selected once the tree has loaded */
	private routedMailboxId?: EntityID;
	private treeLoaded = false;
	/** Selecting the mailbox that opens by default, which leaves the route alone */
	private selectingDefault = false;

	constructor() {
		super("mail");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		this.on("render", async () => {
			await this.mailboxTree.store.load();
			this.treeLoaded = true;
			this.selectMailbox(this.routedMailboxId ?? this.firstInbox(), this.routedMailboxId === undefined);
		});

		// new mail, read in another client: the counts change
		mailboxDS.on("change", () => {
			clearTimeout(this.reloadTimeout);
			this.reloadTimeout = setTimeout(() => this.reloadTree(), 500);
		});
	}

	/**
	 * Load the accounts with their mailboxes, nested by parentId
	 */
	private async loadNodes(): Promise<TreeRecord[]> {
		const accounts = await emailAccountDS.get((await emailAccountDS.query({sort: [{property: "id", isAscending: true}]})).ids);

		const nodes: TreeRecord[] = [];
		const favorites: Mailbox[] = [];
		this.mailboxes = {};
		this.accounts = {};
		for (const account of accounts.list) {
			this.accounts[account.id] = account;
			const mailboxes = await mailboxDS.get((await mailboxDS.query({filter: {emailAccountId: account.id}} as any)).ids);
			for (const mailbox of mailboxes.list) {
				this.mailboxes[mailbox.id] = mailbox;
				if (mailbox.isFavorite) {
					favorites.push(mailbox);
				}
			}
			nodes.push({
				id: "account-" + account.id,
				accountId: account.id,
				text: account.username + (account.syncStatus === "needsAttention" ? " ⚠" : ""),
				icon: "account_circle",
				expanded: true,
				children: this.mailboxNodes(mailboxes.list, null)
			});
		}
		if (favorites.length) {
			nodes.unshift({
				id: "favorites",
				text: t("Favorites"),
				icon: "star",
				expanded: true,
				children: favorites
					.map(m => ({mailbox: m, name: m.favoriteName || m.name}))
					.sort((a, b) => a.name.localeCompare(b.name))
					.map(({mailbox, name}) => ({
						// the mailbox is in the tree of its account too
						id: "favorite-" + mailbox.id,
						mailboxId: mailbox.id,
						text: name + (mailbox.unreadEmails ? " (" + mailbox.unreadEmails + ")" : ""),
						icon: (ROLE_ICONS[mailbox.role ?? ""] ?? "folder") as any,
						children: []
					}))
			});
		}
		return nodes;
	}

	/**
	 * Add the selected mailbox to the favourites of the user, or remove it. Read permission on the account is enough.
	 */
	private async toggleFavorite() {
		const {mailbox} = this.selectedNode();
		if (!mailbox) {
			return;
		}
		try {
			// a removed favourite forgets its name, like in the old module
			await mailboxDS.update(mailbox.id, mailbox.isFavorite ? {isFavorite: false, favoriteName: null} : {isFavorite: true});
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * Show the newest messages of the selected mailbox on the start page of the user, or stop. Read permission on the
	 * account is enough.
	 */
	private async toggleStartPage() {
		const {mailbox} = this.selectedNode();
		if (!mailbox) {
			return;
		}
		try {
			await mailboxDS.update(mailbox.id, {showOnStartPage: !mailbox.showOnStartPage});
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * The name of the selected mailbox in the favourites of the user, without renaming the mailbox
	 */
	private async renameFavorite() {
		const {mailbox} = this.selectedNode();
		if (!mailbox?.isFavorite) {
			return;
		}
		const name = await Window.prompt({title: t("Name in favorites"), inputLabel: t("Name"), defaultValue: mailbox.favoriteName || mailbox.name});
		if (name === undefined || name === null) {
			return;
		}
		try {
			await mailboxDS.update(mailbox.id, {favoriteName: name.trim() === "" || name === mailbox.name ? null : name.trim()});
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * The actions of the mailbox menu for the selected node
	 */
	private updateMailboxMenu() {
		const {accountId, mailbox} = this.selectedNode();
		// nothing applies to the favourites group itself
		this.mailboxMenuButton.disabled = !accountId;
		this.favoriteButton.hidden = !mailbox;
		this.favoriteButton.text = mailbox?.isFavorite ? t("Remove from favorites") : t("Add to favorites");
		this.favoriteButton.icon = mailbox?.isFavorite ? "star_border" : "star";
		this.renameFavoriteButton.hidden = !mailbox?.isFavorite;
		this.startPageButton.hidden = !mailbox;
		this.startPageButton.text = mailbox?.showOnStartPage ? t("Remove from start page") : t("Show on start page");
		// the filters are on the ManageSieve server of the account, for who may manage it
		const managed = this.managedAccount() !== undefined;
		this.filtersSeparator.hidden = this.filtersButton.hidden = this.vacationButton.hidden = !managed;
		this.updateAccountActions(accountId ? this.accounts[accountId] : undefined);
	}

	/**
	 * The actions of other modules on the account of the selected node, see {@link ACCOUNT_ACTIONS}
	 */
	private updateAccountActions(account: EmailAccount | undefined) {
		this.accountActionItems.forEach(item => item.remove());
		this.accountActionItems = [];
		const actions = account ? modules.getExtensions<AccountAction>(ACCOUNT_ACTIONS).filter(a => !a.isAvailable || a.isAvailable(account)) : [];
		if (!actions.length) {
			return;
		}
		this.accountActionItems.push(comp({tagName: "hr"}));
		for (const action of actions) {
			this.accountActionItems.push(btn({icon: action.icon as any, text: action.text, handler: () => action.handler(account!)}));
		}
		this.mailboxMenu.items.add(...this.accountActionItems);
	}

	/**
	 * The account of the selected node when the user may manage it
	 */
	private managedAccount(): EmailAccount | undefined {
		const account = this.accounts[this.selectedNode().accountId ?? ""];
		return account && account.permissionLevel >= AclLevel.MANAGE ? account : undefined;
	}

	private withManagedAccount(open: (account: EmailAccount) => unknown) {
		const account = this.managedAccount();
		if (account) {
			open(account);
		}
	}

	private mailboxNodes(mailboxes: Mailbox[], parentId: EntityID | null): TreeRecord[] {
		return mailboxes
			.filter(m => (m.parentId ?? null) == parentId)
			.sort((a, b) => a.sortOrder - b.sortOrder || a.name.localeCompare(b.name))
			.map(m => {
				const children = this.mailboxNodes(mailboxes, m.id);
				return {
					id: "mailbox-" + m.id,
					mailboxId: m.id,
					text: m.name + (m.unreadEmails ? " (" + m.unreadEmails + ")" : ""),
					icon: (ROLE_ICONS[m.role ?? ""] ?? "folder") as any,
					expanded: children.length > 0,
					children
				};
			});
	}

	/**
	 * The selected node: an account or a mailbox
	 */
	private selectedNode(): {accountId?: EntityID, mailbox?: Mailbox} {
		const record = this.mailboxTree.rowSelection?.getSelected()[0]?.record;
		if (!record) {
			return {};
		}
		const mailbox = record.mailboxId ? this.mailboxes[record.mailboxId] : undefined;
		return {accountId: mailbox?.emailAccountId ?? record.accountId, mailbox};
	}

	/**
	 * Create a mailbox in the selected mailbox, or in the root of the selected account
	 */
	private async createMailbox() {
		const {accountId, mailbox} = this.selectedNode();
		if (!accountId) {
			return;
		}
		const name = await Window.prompt({title: t("New mailbox"), inputLabel: t("Name")});
		if (!name) {
			return;
		}
		try {
			await mailboxDS.create(mailbox ? {name, parentId: mailbox.id} : {name, emailAccountId: accountId} as any);
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	private async renameMailbox() {
		const {mailbox} = this.selectedNode();
		if (!mailbox) {
			return;
		}
		if (mailbox.role) {
			void Window.error(t("A mailbox with a role can't be renamed or deleted."));
			return;
		}
		const name = await Window.prompt({title: t("Rename"), inputLabel: t("Name"), defaultValue: mailbox.name});
		if (!name || name === mailbox.name) {
			return;
		}
		try {
			await mailboxDS.update(mailbox.id, {name});
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * Delete the selected mailbox with its messages, as the old e-mail module does
	 */
	private async deleteMailbox() {
		const {mailbox} = this.selectedNode();
		if (!mailbox) {
			return;
		}
		if (mailbox.role) {
			void Window.error(t("A mailbox with a role can't be renamed or deleted."));
			return;
		}
		if (!await Window.confirm(t("Delete the mailbox \"{name}\" and its messages?").replace("{name}", mailbox.name))) {
			return;
		}
		// the data source can't pass onDestroyRemoveEmails
		const result = await client.jmap("Mailbox/set", {destroy: [mailbox.id], onDestroyRemoveEmails: true});
		const error = result.notDestroyed?.[mailbox.id];
		if (error) {
			void Window.error(error.description ?? error.type);
		}
		await mailboxDS.updateFromServer();
	}

	/**
	 * Show the messages of a mailbox, from the route `mail/<accountId>/<mailboxId>`
	 */
	public showMailbox(mailboxId: EntityID) {
		this.routedMailboxId = mailboxId;
		if (this.treeLoaded) {
			this.selectMailbox(mailboxId);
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
	private selectMailbox(mailboxId: EntityID | undefined, isDefault = false) {
		const mailbox = this.mailboxes[mailboxId ?? ""];
		if (!mailbox || this.selectedNode().mailbox?.id == mailbox.id) {
			return;
		}
		if (isDefault && router.getPath() === "mail") {
			// replaced, so the back button doesn't stop at the panel without a mailbox
			history.replaceState(history.state, "", "#" + this.mailboxRoute(mailbox));
		}
		const record = this.mailboxTree.store.find(r => r.mailboxId == mailbox.id && !String(r.id).startsWith("favorite-"));
		this.selectingDefault = isDefault;
		try {
			if (record) {
				this.mailboxTree.rowSelection!.replace(record);
			} else {
				// in a collapsed folder: the messages are shown without selecting it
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
		if (this.emailGrid.store.getFilter("mailbox")?.inMailbox == mailboxId) {
			return;
		}
		this.emailGrid.store.setFilter("mailbox", {inMailbox: mailboxId});
		void this.emailGrid.store.load();
	}

	private async reloadTree() {
		const selectedId = this.mailboxTree.rowSelection?.getSelected()[0]?.record.id;
		await this.mailboxTree.store.reload();
		if (selectedId) {
			const record = this.mailboxTree.store.find(r => r.id === selectedId);
			if (record) {
				// the list itself reloads on the changes of Email
				this.mailboxTree.rowSelection!.add(record);
			}
		}
	}

	protected createWest() {
		this.mailboxTree = tree({
			// all nodes come with their children, so only the root is asked for
			nodeProvider: (record) => record ? [] : this.loadNodes(),
			rowSelectionConfig: {
				multiSelect: false,
				listeners: {
					selectionchange: ({selected}) => {
						this.mailboxMenuButton.disabled = !selected.length;
						this.updateMailboxMenu();
						const mailbox = this.mailboxes[selected[0]?.record.mailboxId ?? ""];
						if (!mailbox) {
							return;
						}
						this.routedMailboxId = mailbox.id;
						// the route of a message in this mailbox stays, and so does a route like mail/email/<id>
						if (!this.selectingDefault && !router.getPath().startsWith(this.mailboxRoute(mailbox) + "/")) {
							router.setPath(this.mailboxRoute(mailbox));
						}
						this.listMailbox(mailbox.id);
					}
				}
			}
		});
		// the sort of the tree store would sort the mailboxes by name, the nodes are sorted already
		this.mailboxTree.store.sort = [];

		return comp({
				cls: "scroll",
				width: 280
			},
			tbar({cls: "table-aligned compact"},
				btn({
					icon: "edit",
					cls: "filled primary",
					text: t("New message"),
					handler: () => composeNew({accountId: this.selectedNode().accountId, template: true})
				}),
				"->",
				this.mailboxMenuButton = btn({
					icon: "more_vert",
					disabled: true,
					menu: this.mailboxMenu = menu({},
						btn({icon: "create_new_folder", text: t("New mailbox"), handler: () => this.createMailbox()}),
						btn({icon: "edit", text: t("Rename"), handler: () => this.renameMailbox()}),
						btn({icon: "delete", text: t("Delete"), handler: () => this.deleteMailbox()}),
						"-",
						this.favoriteButton = btn({icon: "star", text: t("Add to favorites"), handler: () => this.toggleFavorite()}),
						this.renameFavoriteButton = btn({icon: "edit", text: t("Name in favorites"), hidden: true, handler: () => this.renameFavorite()}),
						this.startPageButton = btn({icon: "dashboard", text: t("Show on start page"), handler: () => this.toggleStartPage()}),
						this.filtersSeparator = comp({tagName: "hr"}),
						this.filtersButton = btn({icon: "filter_list", text: t("Filters"), handler: () => this.withManagedAccount(showFilters)}),
						this.vacationButton = btn({icon: "beach_access", text: t("Automatic reply"), handler: () => this.withManagedAccount(showVacation)})
					)
				}),
				this.hideWestButton(),
				this.closeWestButton()
			),
			this.mailboxTree
		);
	}

	protected createCenter() {
		this.emailGrid = new EmailGrid();
		this.emailGrid.stateId = "email-emailGrid";
		this.emailGrid.rowSelectionConfig = {
			multiSelect: false,
			listeners: {
				selectionchange: ({selected}) => {
					const id = selected[0]?.record.id;
					const mailbox = this.mailboxes[this.emailGrid.store.getFilter("mailbox")?.inMailbox ?? ""];
					if (id) {
						void router.goto(mailbox ? this.mailboxRoute(mailbox) + "/" + id : "mail/email/" + id);
					}
				}
			}
		};
		this.emailGrid.emptyState = emptystate({
			store: this.emailGrid.store,
			icon: "mail",
			heading: t("No messages"),
			description: t("Select a mailbox. New messages come in within a minute.")
		});

		return comp({
				cls: "vbox bg-lowest"
			},
			tbar({
					cls: "bg-mid border-bottom table-aligned"
				},
				this.showWestButton(),
				this.openWestButton(),
				tabletitle({
					store: this.emailGrid.store,
					countEntityText: t("threads")
				}),
				"->",
				searchbtn({
					listeners: {
						input: ({text}) => {
							this.emailGrid.store.setFilter("search", text ? {text} : undefined);
							void this.emailGrid.store.load();
						}
					}
				})
			),
			comp({
					cls: "scroll bg-lowest",
					flex: 1
				},
				this.emailGrid
			)
		);
	}

	protected createEast() {
		const detail = new EmailDetail();
		detail.toolbar.items.add(this.hideEastButton(), this.closeEastButton());
		return detail;
	}

	public showEmail(id: EntityID) {
		this.activatePanel(this.east);
		void this.east.load(id);
	}
}
