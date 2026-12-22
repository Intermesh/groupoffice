import {btn, Button, comp, Component, ComponentEventMap, EntityID, Menu, menu, menucolumn, State, t, Tree, tree, treecolumn, TreeRecord, Window} from "@intermesh/goui";
import {AclLevel, client, modules} from "@intermesh/groupoffice-core";
import {mailboxName} from "./emailActions.js";
import {Email, EmailAccount, emailAccountDS, emailDS, Mailbox, mailboxDS} from "./Index.js";
import {showFilters} from "./FilterWindow.js";
import {showVacation} from "./VacationWindow.js";
import {isShown, setSubscriptions, showSubscriptions} from "./SubscriptionsWindow.js";
import {showShare} from "./ShareWindow.js";
import {showAccount} from "./AccountWindow.js";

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
export const DRAG_GROUP = "community-email-mailbox";

/**
 * The key of the state of the tree, with its expanded nodes
 */
const STATE_ID = "email-mailboxTree";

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
 * A node of the tree: an account, a mailbox, or neither for the favourites group
 */
export interface MailboxNode {
	accountId?: EntityID,
	mailbox?: Mailbox
}

export interface MailboxTreeEventMap extends ComponentEventMap {
	/**
	 * The user selected a mailbox, or {@link MailboxTree.select} did
	 */
	mailboxselect: {mailbox: Mailbox}
}

/**
 * How far the first sync of an account is, see EmailAccount/syncProgress
 */
export interface SyncProgress {
	indexed: number,
	total: number
}

/**
 * How often the tree asks for the {@link SyncProgress} while an account isn't synced completely, in ms
 */
const SYNC_PROGRESS_INTERVAL = 10000;

/**
 * The percentage and the tooltip of a {@link SyncProgress}
 */
export function syncProgressText(progress: SyncProgress): {text: string, title: string} {
	const percent = progress.total ? Math.min(99, Math.floor(progress.indexed / progress.total * 100)) : 0;
	return {
		text: percent + "%",
		title: t("{indexed} of {total} messages synced")
			.replace("{indexed}", progress.indexed.toLocaleString())
			.replace("{total}", progress.total.toLocaleString())
	};
}

/**
 * The column of the tree with the name of a mailbox and its unread messages in a badge on the right, in the same cell.
 * An account that is syncing for the first time shows how far it is.
 */
function unreadTreeColumn(progressOf: (accountId: EntityID) => SyncProgress | undefined) {
	const col = treecolumn({id: "text"});
	const render = col.renderer!;
	col.renderer = (v, record, ...rest) => {
		const node = render(v, record, ...rest);
		if (record.unread) {
			node.items.add(comp({tagName: "span", cls: "email-count", text: String(record.unread)}));
		}
		const progress = record.id === "account-" + record.accountId ? progressOf(record.accountId) : undefined;
		if (progress) {
			const {text, title} = syncProgressText(progress);
			const badge = comp({tagName: "span", cls: "email-sync-progress", title},
				comp({tagName: "i", cls: "icon", text: "sync"}),
				comp({tagName: "span", text})
			);
			badge.el.dataset.accountId = String(record.accountId);
			node.items.add(badge);
		}
		return node;
	};
	return col;
}

/**
 * The properties of a node that change without changing the structure of the tree, see {@link MailboxTree.reload}
 */
const NODE_PROPERTIES = ["text", "unread", "icon", "cls"] as const;

/**
 * The IDs of the nodes and their children, which are the same while the structure of the tree is
 */
export function structureKey(nodes: TreeRecord[]): string {
	return nodes.map(n => n.id + (n.children?.length ? "(" + structureKey(n.children) + ")" : "")).join(",");
}

/**
 * The e-mail accounts of the user with their mailboxes, and the favourite mailboxes
 *
 * The menu of a node has the actions on the mailbox and its account. Mailboxes are dragged onto another mailbox of
 * their account, and messages from the {@link messageList} onto a mailbox. The tree remembers which nodes are expanded.
 */
export class MailboxTree extends Component<MailboxTreeEventMap> {
	public readonly tree: Tree;
	/**
	 * The list that messages are dragged from, onto a mailbox
	 */
	public messageList?: Component;

	private _mailboxes: Record<string, Mailbox> = {};
	private _accounts: Record<string, EmailAccount> = {};
	private readonly mailboxMenu: Menu;
	/** The node that the menu is open for */
	private menuNode: MailboxNode = {};
	/** The buttons of the {@link ACCOUNT_ACTIONS} in the mailbox menu */
	private accountActionItems: Component[] = [];
	/** Ctrl or Alt was held at the drop: messages are copied instead of moved */
	private copyOnDrop = false;
	private reloadTimeout?: any;
	/** The nodes in the tree, see {@link reload} */
	private nodes?: TreeRecord[];
	/** Nodes that {@link reload} loaded for the store to load */
	private loadedNodes?: TreeRecord[];
	/** The accounts that aren't synced completely, by ID, see {@link pollSyncProgress} */
	private syncProgress: Record<string, SyncProgress> = {};
	private syncProgressTimeout?: any;
	private pollingSyncProgress = false;
	private favoriteButton!: Button;
	private renameFavoriteButton!: Button;
	private startPageButton!: Button;
	private subscribeButton!: Button;
	private subscriptionsButton!: Button;
	private shareButton!: Button;
	private filtersSeparator!: Component;
	private filtersButton!: Button;
	private vacationButton!: Button;
	private accountButton!: Button;
	private accountSeparator!: Component;
	private moveUpButton!: Button;
	private markReadButton!: Button;
	private emptyButton!: Button;
	private moveDownButton!: Button;
	private renameButton!: Button;
	private deleteButton!: Button;

	constructor() {
		super();
		this.mailboxMenu = this.createMenu();
		this.tree = this.createTree();
		this.items.add(this.tree);

		// new mail, read in another client: the counts change
		const onChange = () => {
			clearTimeout(this.reloadTimeout);
			this.reloadTimeout = setTimeout(() => void this.reload(), 500);
		};
		mailboxDS.on("change", onChange);
		// an account added, changed or deleted
		emailAccountDS.on("change", onChange);
		this.on("remove", () => {
			mailboxDS.un("change", onChange);
			emailAccountDS.un("change", onChange);
			clearTimeout(this.reloadTimeout);
			clearTimeout(this.syncProgressTimeout);
		});
	}

	/**
	 * Ask how far the first sync of the accounts is, again and again while an account isn't synced completely
	 */
	private async pollSyncProgress() {
		if (this.pollingSyncProgress) {
			return;
		}
		this.pollingSyncProgress = true;
		clearTimeout(this.syncProgressTimeout);
		try {
			const response = await client.jmap("EmailAccount/syncProgress", {});
			this.syncProgress = {};
			for (const item of response.list as ({id: string} & SyncProgress)[]) {
				this.syncProgress[item.id] = {indexed: item.indexed, total: item.total};
			}
		} catch (e) {
			// it's only shown: the next poll tries again
			console.error(e);
		} finally {
			this.pollingSyncProgress = false;
		}
		this.showSyncProgress();
		// a reload of the tree starts it again, like after an account was added
		this.syncProgressTimeout = Object.keys(this.syncProgress).length && !this.removed
			? setTimeout(() => void this.pollSyncProgress(), SYNC_PROGRESS_INTERVAL)
			: undefined;
	}

	/**
	 * Update the progress of the accounts in the tree without rendering it again
	 */
	private showSyncProgress() {
		const rendered = new Set<string>();
		this.tree.el.querySelectorAll<HTMLElement>(".email-sync-progress").forEach(badge => {
			const progress = this.syncProgress[badge.dataset.accountId!];
			if (!progress) {
				badge.remove();
				return;
			}
			rendered.add(badge.dataset.accountId!);
			const {text, title} = syncProgressText(progress);
			badge.title = title;
			badge.lastElementChild!.textContent = text;
		});
		// an account that started syncing after the tree was rendered
		if (Object.keys(this.syncProgress).some(id => !rendered.has(id) && this._accounts[id])) {
			void this.reload();
		}
	}

	/**
	 * The mailboxes in the tree, by ID
	 */
	public get mailboxes(): Readonly<Record<string, Mailbox>> {
		return this._mailboxes;
	}

	/**
	 * The accounts in the tree, by ID
	 */
	public get accounts(): Readonly<Record<string, EmailAccount>> {
		return this._accounts;
	}

	/**
	 * Load the accounts and their mailboxes
	 */
	public async load() {
		await this.tree.store.load();
	}

	/**
	 * Load the tree again and keep the selected node
	 */
	public async reload() {
		const nodes = await this.loadNodes();
		// the same accounts and mailboxes in the same places: only the rows that changed are rendered again, so the tree
		// doesn't flicker
		if (this.nodes && this.tree.rendered && structureKey(nodes) === structureKey(this.nodes)) {
			this.updateNodes(this.nodes, nodes);
			return;
		}
		const selectedId = this.tree.rowSelection?.getSelected()[0]?.record.id;
		this.loadedNodes = nodes;
		await this.tree.store.reload();
		if (selectedId) {
			const record = this.tree.store.find(r => r.id === selectedId);
			if (record) {
				// the list itself reloads on the changes of Email
				this.tree.rowSelection!.add(record);
			}
		}
	}

	/**
	 * Copy what the new nodes show into the nodes of the tree, which have the same structure, and render the rows of the
	 * changed ones that show again. The collapsed ones show it when they're expanded.
	 */
	private updateNodes(nodes: TreeRecord[], fresh: TreeRecord[]) {
		nodes.forEach((node, i) => {
			const update = fresh[i];
			const changed = NODE_PROPERTIES.some(p => node[p] !== update[p]);
			if (changed) {
				for (const p of NODE_PROPERTIES) {
					node[p] = update[p];
				}
				const index = this.tree.store.findIndex(r => r === node);
				const row = index > -1 ? this.tree.el.getElementsByClassName("data")[index] : undefined;
				if (row) {
					// renderRow() is protected: there is no other way to render one row again
					row.replaceWith((this.tree as any).renderRow(node, index));
				}
			}
			this.updateNodes(node.children ?? [], update.children ?? []);
		});
	}

	/**
	 * Select a mailbox in the tree of its account, which fires mailboxselect before the promise resolves. Its collapsed
	 * parents are expanded.
	 *
	 * @return False when the mailbox isn't in the tree, like an unsubscribed one
	 */
	public async select(mailboxId: EntityID): Promise<boolean> {
		const mailbox = this._mailboxes[mailboxId];
		if (!mailbox) {
			return false;
		}
		const path = ["account-" + mailbox.emailAccountId];
		const parents: string[] = [];
		for (let m = mailbox.parentId ? this._mailboxes[mailbox.parentId] : undefined; m; m = m.parentId ? this._mailboxes[m.parentId] : undefined) {
			parents.unshift("mailbox-" + m.id);
		}
		path.push(...parents);
		for (const id of path) {
			const parent = this.tree.store.find(r => r.id === id);
			if (parent && !parent.isExpanded) {
				await this.tree.expand(parent);
			}
		}
		const record = this.tree.store.find(r => r.id === "mailbox-" + mailbox.id);
		if (!record) {
			return false;
		}
		this.tree.rowSelection!.replace(record);
		// the selection fires its change in a timeout: mailboxselect fires before this returns
		await new Promise(resolve => setTimeout(resolve));
		return true;
	}

	/**
	 * The selected node: an account or a mailbox
	 */
	public selectedNode(): MailboxNode {
		const record = this.tree.rowSelection?.getSelected()[0]?.record;
		return record ? this.nodeOf(record) : {};
	}

	/**
	 * The account and mailbox of a node of the tree
	 */
	private nodeOf(record: TreeRecord): MailboxNode {
		const mailbox = record.mailboxId ? this._mailboxes[record.mailboxId] : undefined;
		return {accountId: mailbox?.emailAccountId ?? record.accountId, mailbox};
	}

	/**
	 * Load the accounts with their mailboxes, nested by parentId
	 */
	private async loadNodes(): Promise<TreeRecord[]> {
		const accounts = await emailAccountDS.get((await emailAccountDS.query({sort: [{property: "id", isAscending: true}]})).ids);
		accounts.list.sort(compareAccounts);
		// without a remembered state, the accounts, the favourites and the mailboxes with children are expanded
		const remembered = Array.isArray(State.get().getItem(STATE_ID)?.expanded);

		const nodes: TreeRecord[] = [];
		const favorites: Mailbox[] = [];
		this._mailboxes = {};
		this._accounts = {};
		for (const account of accounts.list) {
			this._accounts[account.id] = account;
			const mailboxes = await mailboxDS.get((await mailboxDS.query({filter: {emailAccountId: account.id}} as any)).ids);
			for (const mailbox of mailboxes.list) {
				this._mailboxes[mailbox.id] = mailbox;
				if (mailbox.isFavorite) {
					favorites.push(mailbox);
				}
			}
			nodes.push({
				id: "account-" + account.id,
				accountId: account.id,
				text: account.username + (account.syncStatus === "needsAttention" ? " ⚠" : ""),
				icon: "account_circle",
				expanded: !remembered,
				children: this.mailboxNodes(mailboxes.list, null, remembered)
			});
		}
		if (!this.syncProgressTimeout && !this.pollingSyncProgress) {
			// after the nodes are rendered
			this.syncProgressTimeout = setTimeout(() => void this.pollSyncProgress());
		}
		if (favorites.length) {
			nodes.unshift({
				id: "favorites",
				text: t("Favorites"),
				icon: "star",
				expanded: !remembered,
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
	 * The nodes of the mailboxes that show: the subscribed ones and those with a role. An unsubscribed parent of a
	 * subscribed mailbox shows greyed out.
	 *
	 * @param remembered The expanded nodes come from the state, not from the default
	 */
	private mailboxNodes(mailboxes: Mailbox[], parentId: EntityID | null, remembered: boolean): TreeRecord[] {
		return mailboxes
			.filter(m => (m.parentId ?? null) == parentId && isShown(m, mailboxes))
			.sort((a, b) => a.sortOrder - b.sortOrder || a.name.localeCompare(b.name))
			.map(m => {
				const children = this.mailboxNodes(mailboxes, m.id, remembered);
				return {
					id: "mailbox-" + m.id,
					mailboxId: m.id,
					text: mailboxName(m),
					unread: m.unreadEmails,
					icon: (ROLE_ICONS[m.role ?? ""] ?? "folder") as any,
					cls: m.isSubscribed || m.role ? undefined : "email-unsubscribed",
					expanded: !remembered && children.length > 0,
					children
				};
			});
	}

	private createMenu(): Menu {
		return menu({
				listeners: {
					beforeshow: ({target}) => this.updateMailboxMenu(this.tree.store.get(target.dataSet.rowIndex))
				}
			},
			// the menu of an account starts with its settings
			this.accountButton = btn({icon: "settings", text: t("Account settings"), handler: () => this.openAccount()}),
			this.moveUpButton = btn({icon: "arrow_upward", text: t("Move up"), handler: () => this.moveAccount(-1)}),
			this.moveDownButton = btn({icon: "arrow_downward", text: t("Move down"), handler: () => this.moveAccount(1)}),
			this.accountSeparator = comp({tagName: "hr"}),
			btn({icon: "create_new_folder", text: t("New mailbox"), handler: () => this.createMailbox()}),
			this.renameButton = btn({icon: "edit", text: t("Rename"), handler: () => this.renameMailbox()}),
			this.deleteButton = btn({icon: "delete", text: t("Delete"), handler: () => this.deleteMailbox()}),
			this.markReadButton = btn({icon: "mark_email_read", text: t("Mark all as read"), handler: () => void this.markAllRead()}),
			this.emptyButton = btn({icon: "delete_sweep", text: t("Empty mailbox"), handler: () => void this.emptyMailbox()}),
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
	}

	private createTree(): Tree {
		const mailboxTree = tree({
			// replaces the tree's own class, so that's here too
			cls: "no-row-lines email-tree",
			stateId: STATE_ID,
			// all nodes come with their children, so only the root is asked for
			nodeProvider: async (record) => {
				if (record) {
					return [];
				}
				// the nodes that reload() loaded already
				const nodes = this.loadedNodes ?? await this.loadNodes();
				this.loadedNodes = undefined;
				return this.nodes = nodes;
			},
			columns: [
				unreadTreeColumn(accountId => this.syncProgress[accountId]),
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
					this.dropTarget(this.tree.store.get(toIndex), source, dragDataSet) !== undefined,
				drop: ({toIndex, source, dragDataSet}) => {
					void this.drop(this.tree.store.get(toIndex), source, dragDataSet);
				}
			},
			rowSelectionConfig: {
				multiSelect: false,
				listeners: {
					selectionchange: ({selected}) => {
						const mailbox = this._mailboxes[selected[0]?.record.mailboxId ?? ""];
						if (mailbox) {
							this.fire("mailboxselect", {mailbox});
						}
					}
				}
			}
		});
		// the sort of the tree store would sort the mailboxes by name, the nodes are sorted already
		mailboxTree.store.sort = [];
		// two columns, the node and its menu, but no header
		mailboxTree.headers = false;
		// the drop event of the tree doesn't tell which keys were held
		mailboxTree.el.addEventListener("drop", (ev) => {
			this.copyOnDrop = ev.ctrlKey || ev.altKey;
		}, {capture: true});
		return mailboxTree;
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
		const usable = this._accounts[accountId]?.permissionLevel >= AclLevel.CREATE;
		this.subscribeButton.hidden = !usable || !mailbox || !!mailbox.role;
		this.subscribeButton.text = mailbox?.isSubscribed ? t("Unsubscribe") : t("Subscribe");
		this.subscriptionsButton.hidden = !usable;
		// on a mail server with ACL, by who may manage the account
		this.shareButton.hidden = !mailbox?.mayShare;
		// the filters are on the ManageSieve server of the account, for who may manage it
		const managed = this.managedAccount() !== undefined;
		this.filtersSeparator.hidden = this.filtersButton.hidden = this.vacationButton.hidden = !managed;
		// the settings in the menu of the account, for who may write; renaming and deleting are for mailboxes
		this.accountButton.hidden = !!mailbox || !(this._accounts[accountId]?.permissionLevel >= AclLevel.WRITE);
		// every user orders the accounts for themselves
		const order = this.accountOrder();
		const index = order.indexOf(String(accountId));
		this.moveUpButton.hidden = !!mailbox || index <= 0;
		this.moveDownButton.hidden = !!mailbox || index < 0 || index >= order.length - 1;
		this.accountSeparator.hidden = this.accountButton.hidden && this.moveUpButton.hidden && this.moveDownButton.hidden;
		this.renameButton.hidden = this.deleteButton.hidden = !mailbox;
		this.markReadButton.hidden = !mailbox?.unreadEmails || !mailbox.myRights.maySetSeen;
		// like the old module only the trash and spam, which the user empties now and then
		this.emptyButton.hidden = !mailbox?.totalEmails || !mailbox.myRights.mayRemoveItems || !["trash", "junk"].includes(mailbox.role ?? "");
		this.updateAccountActions(this._accounts[accountId]);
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
	 * The account of the node of the menu when the user may manage it
	 */
	private managedAccount(): EmailAccount | undefined {
		const account = this._accounts[this.menuNode.accountId ?? ""];
		return account && account.permissionLevel >= AclLevel.MANAGE ? account : undefined;
	}

	/**
	 * Open the settings of the account of the menu
	 */
	private openAccount() {
		const account = this._accounts[this.menuNode.accountId ?? ""];
		if (account) {
			showAccount(account, Object.values(this._mailboxes).filter(m => m.emailAccountId == account.id));
		}
	}

	private withManagedAccount(open: (account: EmailAccount) => unknown) {
		const account = this.managedAccount();
		if (account) {
			open(account);
		}
	}

	/**
	 * Add the mailbox of the menu to the favourites of the user, or remove it. Read permission on the account is enough.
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
	 * Show the newest messages of the mailbox of the menu on the start page of the user, or stop. Read permission on the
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
	 * The name of the mailbox of the menu in the favourites of the user, without renaming the mailbox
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
	 * Create a mailbox in the mailbox of the menu, or in the root of its account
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
	 * Delete the mailbox of the menu with its messages, as the old e-mail module does
	 */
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

	private async markAllRead() {
		const {mailbox} = this.menuNode;
		if (mailbox) {
			await this.changeAll("Mailbox/markRead", mailbox, "notUpdated");
		}
	}

	/**
	 * Delete all messages of the trash or spam mailbox of the menu for good, after the user confirmed it
	 */
	private async emptyMailbox() {
		const {mailbox} = this.menuNode;
		if (!mailbox || !await Window.confirm(t("Delete all {count} messages in {mailbox} for good?")
			.replace("{count}", String(mailbox.totalEmails)).replace("{mailbox}", mailboxName(mailbox)))) {
			return;
		}
		await this.changeAll("Mailbox/empty", mailbox, "notDestroyed");
	}

	/**
	 * Change all messages of a mailbox on the server, see Mailbox/empty and Mailbox/markRead
	 */
	private async changeAll(method: string, mailbox: Mailbox, failed: string) {
		this.mask();
		try {
			const result = await client.jmap(method, {mailboxId: mailbox.id});
			if (result[failed]) {
				void Window.error(t("{count} messages could not be changed.").replace("{count}", String(result[failed])));
			}
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
			void emailDS.updateFromServer();
			void mailboxDS.updateFromServer();
		}
	}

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
		const account = this._accounts[accountId ?? ""];
		if (account) {
			showSubscriptions(account, Object.values(this._mailboxes).filter(m => m.emailAccountId == accountId));
		}
	}

	private openShare() {
		const {accountId, mailbox} = this.menuNode;
		const account = this._accounts[accountId ?? ""];
		if (account && mailbox) {
			showShare(account, mailbox);
		}
	}

	/**
	 * The IDs of the accounts in the order of the tree
	 */
	private accountOrder(): string[] {
		return Object.values(this._accounts).sort(compareAccounts).map(a => String(a.id));
	}

	/**
	 * Move the account of the menu one place up or down
	 */
	private async moveAccount(step: -1 | 1) {
		const order = this.accountOrder();
		const index = order.indexOf(String(this.menuNode.accountId));
		if (index < 0 || !order[index + step]) {
			return;
		}
		[order[index], order[index + step]] = [order[index + step], order[index]];
		await this.saveAccountOrder(order);
	}

	/**
	 * Save the order of the accounts for the user: the ones whose place changed
	 */
	private async saveAccountOrder(order: string[]) {
		try {
			await Promise.all(order
				.map((id, i) => ({id, sortOrder: i + 1}))
				.filter(({id, sortOrder}) => this._accounts[id]?.sortOrder !== sortOrder)
				.map(({id, sortOrder}) => emailAccountDS.update(id, {sortOrder})));
		} catch (e: any) {
			void Window.error(e.description ?? e);
		}
	}

	/**
	 * What a drop on a node of the tree does, or undefined when it's not allowed there
	 *
	 * @param record The node it's dropped on
	 * @param source The tree, for a mailbox, or the message list
	 * @param dragDataSet The drag data, with the dragged rows in selectedRowIndexes
	 */
	private dropTarget(record: TreeRecord | undefined, source: Component, dragDataSet: Record<string, any>):
		{mailboxes: Mailbox[], parentId: EntityID | null} | {emails: Email[], mailboxId: EntityID} | {accountOrder: string[]} | undefined {
		if (!record) {
			return undefined;
		}
		const target = this.nodeOf(record);
		const dragged: any[] = (dragDataSet.selectedRowIndexes ?? []).map((row: any) => row.record);

		if (source === this.tree && dragged.length === 1 && String(dragged[0].id).startsWith("account-")) {
			// an account onto another account takes its place
			if (!String(record.id).startsWith("account-") || record.id === dragged[0].id) {
				return undefined;
			}
			const order = this.accountOrder();
			const from = order.indexOf(String(dragged[0].accountId));
			const to = order.indexOf(String(record.accountId));
			if (from < 0 || to < 0) {
				return undefined;
			}
			order.splice(from, 1);
			order.splice(to, 0, String(dragged[0].accountId));
			return {accountOrder: order};
		}

		if (source === this.tree) {
			// a mailbox into another mailbox of the account, or into the root of the account
			if (String(record.id).startsWith("favorite-") || record.id === "favorites") {
				return undefined;
			}
			const mailboxes = dragged
				.filter(r => !String(r.id).startsWith("favorite-"))
				.map(r => this._mailboxes[r.mailboxId ?? ""])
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
			if (target.mailbox ? !target.mailbox.myRights.mayCreateChild : !(this._accounts[target.accountId!]?.permissionLevel >= AclLevel.CREATE)) {
				return undefined;
			}
			return {mailboxes, parentId: target.mailbox?.id ?? null};
		}

		if (source === this.messageList) {
			// messages into a mailbox of the same account
			const mailbox = target.mailbox;
			if (!mailbox || !mailbox.myRights.mayAddItems || !dragged.length) {
				return undefined;
			}
			const emails = dragged as Email[];
			for (const email of emails) {
				const accountId = this._mailboxes[Object.keys(email.mailboxIds)[0] ?? ""]?.emailAccountId;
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
		for (let m: Mailbox | undefined = mailbox; m; m = m.parentId ? this._mailboxes[m.parentId] : undefined) {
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
			if ("accountOrder" in target) {
				await this.saveAccountOrder(target.accountOrder);
			} else if ("mailboxes" in target) {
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
}

/**
 * The order of the accounts in the tree: the ones the user placed, then the others in the order they were added
 */
export function compareAccounts(a: EmailAccount, b: EmailAccount): number {
	return (a.sortOrder ?? Number.MAX_SAFE_INTEGER) - (b.sortOrder ?? Number.MAX_SAFE_INTEGER) || Number(a.id) - Number(b.id);
}
