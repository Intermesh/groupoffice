import {btn, Button, CheckboxField, checkbox, comp, Component, EntityID, fab, Menu, menu, menucolumn, router, SearchButton, searchbtn, t, tbar, Tree, tree, treecolumn, TreeRecord, Window} from "@intermesh/goui";
import {AclLevel, client, emptystate, MainThreeColumnPanel, modules, TableTitle, tabletitle, userDS} from "@intermesh/groupoffice-core";
import {EmailGrid, ListView} from "./EmailGrid.js";
import {EmailListMenu} from "./EmailListMenu.js";
import {labelItem, mailboxName} from "./emailActions.js";
import {listFilters, ListState} from "./listFilters.js";
import {EmailDetail} from "./EmailDetail.js";
import {Email, EmailAccount, emailAccountDS, emailDS, Mailbox, mailboxDS} from "./Index.js";
import {showFilters} from "./FilterWindow.js";
import {showVacation} from "./VacationWindow.js";
import {composeNew} from "./composeActions.js";
import {isShown, setSubscriptions, showSubscriptions} from "./SubscriptionsWindow.js";
import {showShare} from "./ShareWindow.js";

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

/**
 * The group of drag and drop between the message list and the tree
 */
const DRAG_GROUP = "community-email-mailbox";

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
 * The column of the tree with the name of a mailbox and its unread messages in a badge on the right, in the same cell
 */
function unreadTreeColumn() {
	const col = treecolumn({id: "text"});
	const render = col.renderer!;
	col.renderer = (v, record, ...rest) => {
		const node = render(v, record, ...rest);
		if (record.unread) {
			node.items.add(comp({tagName: "span", cls: "email-count", text: String(record.unread)}));
		}
		return node;
	};
	return col;
}

/**
 * The new e-mail client: the accounts with their mailboxes, the messages of a mailbox and a message
 */
export class Main extends MainThreeColumnPanel<Component, Component, EmailDetail> {
	private mailboxTree!: Tree;
	private emailGrid!: EmailGrid;
	/** The name of the mailbox above the number of messages */
	private tableTitle!: TableTitle;
	private searchButton!: SearchButton;
	private filterButton!: Button;
	/** The floating "New message" button, for when the folders with the "New message" button aren't visible */
	private newMessageFab!: Button;
	/** Search all mailboxes of the account, see {@link ListState.allMailboxes} */
	private searchAllSwitch!: CheckboxField;
	/** What the list shows */
	private listState: ListState = {allMailboxes: false, unread: false, flagged: false};
	/** Counts the loads of the list, see {@link loadList} */
	private listRun = 0;
	private reloadTimeout?: any;
	private favoriteButton!: Button;
	private renameFavoriteButton!: Button;
	private startPageButton!: Button;
	private subscribeButton!: Button;
	private subscriptionsButton!: Button;
	private shareButton!: Button;
	/** The mailboxes in the tree, by ID */
	private mailboxes: Record<string, Mailbox> = {};
	private accounts: Record<string, EmailAccount> = {};
	private filtersSeparator!: Component;
	private filtersButton!: Button;
	private vacationButton!: Button;
	/** The menu of a node of the tree, from its button or the context menu */
	private mailboxMenu!: Menu;
	/** The node that the menu is open for */
	private menuNode: {accountId?: EntityID, mailbox?: Mailbox} = {};
	/** Ctrl or Alt was held at the drop: messages are copied instead of moved */
	private copyOnDrop = false;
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
		this.showNewMessageFab();
		this.applyCollapseThreads(this.collapseThreads());
		this.emailGrid.view = this.listView();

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
					.map(m => ({mailbox: m, name: m.favoriteName || mailboxName(m)}))
					.sort((a, b) => a.name.localeCompare(b.name))
					.map(({mailbox, name}) => ({
						// the mailbox is in the tree of its account too
						id: "favorite-" + mailbox.id,
						mailboxId: mailbox.id,
						text: name,
						unread: mailbox.unreadEmails,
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
		const {mailbox} = this.menuNode;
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
		const {mailbox} = this.menuNode;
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
		const {mailbox} = this.menuNode;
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
	 * The actions of the mailbox menu for a node of the tree
	 *
	 * @return False for a node without actions, like the favourites group itself
	 */
	private updateMailboxMenu(record: TreeRecord | undefined): boolean {
		this.menuNode = record ? this.nodeOf(record) : {};
		const {accountId, mailbox} = this.menuNode;
		if (!accountId) {
			return false;
		}
		this.favoriteButton.hidden = !mailbox;
		this.favoriteButton.text = mailbox?.isFavorite ? t("Remove from favorites") : t("Add to favorites");
		this.favoriteButton.icon = mailbox?.isFavorite ? "star_border" : "star";
		this.renameFavoriteButton.hidden = !mailbox?.isFavorite;
		this.startPageButton.hidden = !mailbox;
		this.startPageButton.text = mailbox?.showOnStartPage ? t("Remove from start page") : t("Show on start page");
		// the subscriptions are on the mail server, for who may use the account
		const usable = this.accounts[accountId]?.permissionLevel >= AclLevel.CREATE;
		this.subscribeButton.hidden = !usable || !mailbox || !!mailbox.role;
		this.subscribeButton.text = mailbox?.isSubscribed ? t("Unsubscribe") : t("Subscribe");
		this.subscriptionsButton.hidden = !usable;
		// on a mail server with ACL, by who may manage the account
		this.shareButton.hidden = !mailbox?.mayShare;
		// the filters are on the ManageSieve server of the account, for who may manage it
		const managed = this.managedAccount() !== undefined;
		this.filtersSeparator.hidden = this.filtersButton.hidden = this.vacationButton.hidden = !managed;
		this.updateAccountActions(this.accounts[accountId]);
		return true;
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
		const account = this.accounts[this.menuNode.accountId ?? ""];
		return account && account.permissionLevel >= AclLevel.MANAGE ? account : undefined;
	}

	private withManagedAccount(open: (account: EmailAccount) => unknown) {
		const account = this.managedAccount();
		if (account) {
			open(account);
		}
	}

	/**
	 * The nodes of the mailboxes that show: the subscribed ones and those with a role. An unsubscribed parent of a
	 * subscribed mailbox shows greyed out.
	 */
	private mailboxNodes(mailboxes: Mailbox[], parentId: EntityID | null): TreeRecord[] {
		return mailboxes
			.filter(m => (m.parentId ?? null) == parentId && isShown(m, mailboxes))
			.sort((a, b) => a.sortOrder - b.sortOrder || a.name.localeCompare(b.name))
			.map(m => {
				const children = this.mailboxNodes(mailboxes, m.id);
				return {
					id: "mailbox-" + m.id,
					mailboxId: m.id,
					text: mailboxName(m),
					unread: m.unreadEmails,
					icon: (ROLE_ICONS[m.role ?? ""] ?? "folder") as any,
					cls: m.isSubscribed || m.role ? undefined : "email-unsubscribed",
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
		return record ? this.nodeOf(record) : {};
	}

	/**
	 * The account and mailbox of a node of the tree
	 */
	private nodeOf(record: TreeRecord): {accountId?: EntityID, mailbox?: Mailbox} {
		const mailbox = record.mailboxId ? this.mailboxes[record.mailboxId] : undefined;
		return {accountId: mailbox?.emailAccountId ?? record.accountId, mailbox};
	}

	/**
	 * Create a mailbox in the selected mailbox, or in the root of the selected account
	 */
	private async createMailbox() {
		const {accountId, mailbox} = this.menuNode;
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
		const {mailbox} = this.menuNode;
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
	/**
	 * Subscribe to the mailbox of the menu, or unsubscribe: an unsubscribed one is gone from the tree, unless a
	 * subscribed child keeps it there
	 */
	private async toggleSubscription() {
		const {mailbox} = this.menuNode;
		if (mailbox) {
			await setSubscriptions({[mailbox.id]: !mailbox.isSubscribed});
		}
	}

	private openSubscriptions() {
		const accountId = this.menuNode.accountId;
		const account = this.accounts[accountId ?? ""];
		if (account) {
			showSubscriptions(account, Object.values(this.mailboxes).filter(m => m.emailAccountId == accountId));
		}
	}

	private openShare() {
		const {accountId, mailbox} = this.menuNode;
		const account = this.accounts[accountId ?? ""];
		if (account && mailbox) {
			showShare(account, mailbox);
		}
	}

	private async deleteMailbox() {
		const {mailbox} = this.menuNode;
		if (!mailbox) {
			return;
		}
		if (mailbox.role) {
			void Window.error(t("A mailbox with a role can't be renamed or deleted."));
			return;
		}
		if (!await Window.confirm(t("Delete the mailbox \"{name}\" and its messages?").replace("{name}", mailboxName(mailbox)))) {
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
		this.searchAllSwitch.hint = this.listState.fullTextSearch
			? ""
			: t("Without a full-text index on the mail server, only the subjects and addresses are searched in all folders");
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
		this.updateTitle();
		this.updateFilterButton();
		try {
			await this.emailGrid.store.load();
		} catch (e) {
			const search = this.listState.search;
			if (run == this.listRun && search && "text" in search) {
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
		const active = this.listState.unread || this.listState.flagged || !!this.listState.label;
		this.filterButton.el.classList.toggle("accent", active);
		this.filterButton.el.classList.toggle("filled", active);
	}

	/**
	 * The filter menu: unread, flagged and the labels of the account of the list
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
			btn({icon: state.flagged ? "check" : "flag", text: t("Flagged"), handler: () => change({flagged: !state.flagged})})
		);
		if (this.emailGrid.labels.length) {
			filterMenu.items.add(comp({tagName: "hr"}));
		}
		for (const label of this.emailGrid.labels) {
			// one label at a time, like the old module
			filterMenu.items.add(labelItem(label, label.keyword == state.label,
				() => change({label: label.keyword == state.label ? undefined : label.keyword})));
		}
		if (state.unread || state.flagged || state.label) {
			filterMenu.items.add(
				comp({tagName: "hr"}),
				btn({icon: "filter_list_off", text: t("All messages"), handler: () => change({unread: false, flagged: false, label: undefined})})
			);
		}
	}

	/**
	 * Search the messages from an address, in the search field like a search of the user
	 */
	private searchSender(email: string) {
		this.searchButton.searchField.value = email;
		this.searchButton.text = email;
		this.searchButton.el.classList.add("accent", "filled");
		this.listState.search = {from: email};
		void this.loadList();
	}

	/**
	 * What a drop on a node of the tree does, or undefined when it's not allowed there
	 *
	 * @param record The node it's dropped on
	 * @param source The tree, for a mailbox, or the message list
	 * @param dragDataSet The drag data, with the dragged rows in selectedRowIndexes
	 */
	private dropTarget(record: TreeRecord | undefined, source: Component, dragDataSet: Record<string, any>):
		{mailboxes: Mailbox[], parentId: EntityID | null} | {emails: Email[], mailboxId: EntityID} | undefined {
		if (!record) {
			return undefined;
		}
		const target = this.nodeOf(record);
		const dragged: any[] = (dragDataSet.selectedRowIndexes ?? []).map((row: any) => row.record);

		if (source === this.mailboxTree) {
			// a mailbox into another mailbox of the account, or into the root of the account
			if (String(record.id).startsWith("favorite-") || record.id === "favorites") {
				return undefined;
			}
			const mailboxes = dragged
				.filter(r => !String(r.id).startsWith("favorite-"))
				.map(r => this.mailboxes[r.mailboxId ?? ""])
				.filter(m => m !== undefined);
			if (!mailboxes.length || mailboxes.length !== dragged.length) {
				return undefined;
			}
			for (const mailbox of mailboxes) {
				if (mailbox.role || mailbox.emailAccountId != target.accountId || !mailbox.myRights.mayRename ||
					(target.mailbox && this.isInside(target.mailbox, mailbox)) ||
					(mailbox.parentId ?? null) == (target.mailbox?.id ?? null)) {
					return undefined;
				}
			}
			if (target.mailbox ? !target.mailbox.myRights.mayCreateChild : !(this.accounts[target.accountId!]?.permissionLevel >= AclLevel.CREATE)) {
				return undefined;
			}
			return {mailboxes, parentId: target.mailbox?.id ?? null};
		}

		if (source === this.emailGrid) {
			// messages into a mailbox of the same account
			const mailbox = target.mailbox;
			if (!mailbox || !mailbox.myRights.mayAddItems || !dragged.length) {
				return undefined;
			}
			const emails = dragged as Email[];
			for (const email of emails) {
				const accountId = this.mailboxes[Object.keys(email.mailboxIds)[0] ?? ""]?.emailAccountId;
				if (accountId != mailbox.emailAccountId || email.mailboxIds[mailbox.id]) {
					return undefined;
				}
			}
			return {emails, mailboxId: mailbox.id};
		}
		return undefined;
	}

	/**
	 * Whether a mailbox is the other mailbox or inside it
	 */
	private isInside(mailbox: Mailbox, other: Mailbox): boolean {
		for (let m: Mailbox | undefined = mailbox; m; m = m.parentId ? this.mailboxes[m.parentId] : undefined) {
			if (m.id == other.id) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Move the dropped mailboxes, or move or copy the dropped messages
	 */
	private async drop(record: TreeRecord | undefined, source: Component, dragDataSet: Record<string, any>) {
		const target = this.dropTarget(record, source, dragDataSet);
		if (!target) {
			return;
		}
		try {
			if ("mailboxes" in target) {
				for (const mailbox of target.mailboxes) {
					await mailboxDS.update(mailbox.id, {parentId: target.parentId});
				}
			} else {
				for (const email of target.emails) {
					// Ctrl or Alt copies: the message is in the mailbox too, like the old module
					await emailDS.update(email.id, this.copyOnDrop
						? {["mailboxIds/" + target.mailboxId]: true}
						: {mailboxIds: {[target.mailboxId]: true}});
				}
			}
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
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
		this.mailboxMenu = menu({
				listeners: {
					beforeshow: ({target}) => this.updateMailboxMenu(this.mailboxTree.store.get(target.dataSet.rowIndex))
				}
			},
			btn({icon: "create_new_folder", text: t("New mailbox"), handler: () => this.createMailbox()}),
			btn({icon: "edit", text: t("Rename"), handler: () => this.renameMailbox()}),
			btn({icon: "delete", text: t("Delete"), handler: () => this.deleteMailbox()}),
			"-",
			this.favoriteButton = btn({icon: "star", text: t("Add to favorites"), handler: () => this.toggleFavorite()}),
			this.renameFavoriteButton = btn({icon: "edit", text: t("Name in favorites"), hidden: true, handler: () => this.renameFavorite()}),
			this.startPageButton = btn({icon: "dashboard", text: t("Show on start page"), handler: () => this.toggleStartPage()}),
			this.subscribeButton = btn({icon: "visibility_off", text: t("Unsubscribe"), handler: () => this.toggleSubscription()}),
			this.subscriptionsButton = btn({icon: "checklist", text: t("Subscriptions"), handler: () => this.openSubscriptions()}),
			this.shareButton = btn({icon: "share", text: t("Share"), handler: () => this.openShare()}),
			this.filtersSeparator = comp({tagName: "hr"}),
			this.filtersButton = btn({icon: "filter_list", text: t("Filters"), handler: () => this.withManagedAccount(showFilters)}),
			this.vacationButton = btn({icon: "beach_access", text: t("Automatic reply"), handler: () => this.withManagedAccount(showVacation)})
		);

		this.mailboxTree = tree({
			// replaces the tree's own class, so that's here too
			cls: "no-row-lines email-tree",
			// all nodes come with their children, so only the root is asked for
			nodeProvider: (record) => record ? [] : this.loadNodes(),
			columns: [
				unreadTreeColumn(),
				// the actions of each node, on its own button
				menucolumn({menu: this.mailboxMenu})
			],
			// mailboxes are dragged onto another mailbox or an account, messages from the list onto a mailbox
			draggableRows: true,
			dropOn: true,
			sortableGroup: DRAG_GROUP,
			listeners: {
				rowcontextmenu: ({storeIndex, ev}) => {
					ev.preventDefault();
					this.mailboxMenu.dataSet.rowIndex = storeIndex;
					this.mailboxMenu.showAt(ev);
				},
				dropallowed: ({toIndex, source, dragDataSet}) =>
					this.dropTarget(this.mailboxTree.store.get(toIndex), source, dragDataSet) !== undefined,
				drop: ({toIndex, source, dragDataSet}) => {
					void this.drop(this.mailboxTree.store.get(toIndex), source, dragDataSet);
				}
			},
			rowSelectionConfig: {
				multiSelect: false,
				listeners: {
					selectionchange: ({selected}) => {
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
		// two columns, the node and its menu, but no header
		this.mailboxTree.headers = false;
		// the drop event of the tree doesn't tell which keys were held
		this.mailboxTree.el.addEventListener("drop", (ev) => {
			this.copyOnDrop = ev.ctrlKey || ev.altKey;
		}, {capture: true});

		return comp({
				cls: "scroll",
				width: 280
			},
			tbar({cls: "table-aligned"},
				btn({
					flex: 1,
					icon: "edit",
					cls: "filled primary",
					text: t("New message"),
					handler: () => composeNew({accountId: this.selectedNode().accountId, template: true})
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
		// onto a mailbox in the tree
		this.emailGrid.sortableGroup = DRAG_GROUP;
		this.emailGrid.draggableRows = true;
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
			collapseThreads: () => this.collapseThreads(),
			searchSender: (email) => this.searchSender(email)
		});

		this.emailGrid.emptyState = emptystate({
			store: this.emailGrid.store,
			icon: "mail",
			heading: t("No messages"),
			description: t("Select a mailbox. New messages come in within a minute.")
		});

		return comp({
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
							this.listState.search = text ? {text} : undefined;
							void this.loadList();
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
				handler: () => composeNew({accountId: this.selectedNode().accountId, template: true})
			})
		);
	}

	protected createEast() {
		const detail = new EmailDetail();
		detail.searchSender = (email) => this.searchSender(email);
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
