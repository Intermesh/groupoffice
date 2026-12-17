import {comp, Component, EntityID, h4, router, searchbtn, t, tbar, Tree, tree, TreeRecord} from "@intermesh/goui";
import {emptystate, MainThreeColumnPanel, tabletitle} from "@intermesh/groupoffice-core";
import {EmailGrid} from "./EmailGrid.js";
import {EmailDetail} from "./EmailDetail.js";
import {emailAccountDS, Mailbox, mailboxDS} from "./Index.js";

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
 * The new e-mail client, read only for now: the accounts with their mailboxes, the messages of a mailbox and what the
 * index knows of a message
 */
export class Main extends MainThreeColumnPanel<Component, Component, EmailDetail> {
	private mailboxTree!: Tree;
	private emailGrid!: EmailGrid;
	private reloadTimeout?: any;

	constructor() {
		super("mail");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		this.on("render", () => {
			void this.mailboxTree.store.load();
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
		for (const account of accounts.list) {
			const mailboxes = await mailboxDS.get((await mailboxDS.query({filter: {emailAccountId: account.id}} as any)).ids);
			nodes.push({
				id: "account-" + account.id,
				text: account.username + (account.syncStatus === "needsAttention" ? " ⚠" : ""),
				icon: "account_circle",
				expanded: true,
				children: this.mailboxNodes(mailboxes.list, null)
			});
		}
		return nodes;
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
						const mailboxId = selected[0]?.record.mailboxId;
						if (!mailboxId || this.emailGrid.store.getFilter("mailbox")?.inMailbox == mailboxId) {
							return;
						}
						this.emailGrid.store.setFilter("mailbox", {inMailbox: mailboxId});
						void this.emailGrid.store.load();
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
				h4(t("Mailboxes")),
				"->",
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
					if (id) {
						router.goto("mail/email/" + id);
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
