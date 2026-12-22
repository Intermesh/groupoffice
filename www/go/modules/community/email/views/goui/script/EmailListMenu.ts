import {btn, Button, comp, EntityID, menu, Menu, t, Window} from "@intermesh/goui";
import {Email, EmailAccount, EmailLabel, emailDS, Mailbox, mailboxDS} from "./Index.js";
import {AllResultsSelection, setAll} from "./allResults.js";
import {deleteEmails, emailsOfRows, labelItem, mailboxName, mailboxPath, moveTo, setKeyword, spamButton, spamTarget} from "./emailActions.js";
import {EmailGrid} from "./EmailGrid.js";

/**
 * What the menu of the list needs to know of the e-mail client
 */
export interface EmailListContext {
	/** The mailbox of the list */
	mailbox(): Mailbox | undefined,
	/** The mailboxes of an account */
	mailboxes(accountId: EntityID): Mailbox[],
	account(accountId: EntityID): EmailAccount | undefined,
	/** Whether a row is a thread, see the user setting collapseThreads */
	collapseThreads(): boolean,
	/** Search the messages from an address */
	searchSender(email: string): void,
	/** All messages of the filter of the list, when the user selected them, see AllResults */
	allResults(): AllResultsSelection | undefined
}

/**
 * The actions on the messages of rows of the list: the menu of a row, its context menu and the "More" swipe action
 *
 * An action applies to the selected rows when the row of the menu is one of them, otherwise to that row. When the
 * user selected all messages of the filter of the list, it applies to all of them, on the server.
 */
export class EmailListMenu {
	public readonly menu: Menu;
	private rows: Email[] = [];
	/** All messages of the filter of the list, instead of the rows */
	private all?: AllResultsSelection;

	constructor(private readonly grid: EmailGrid, private readonly context: EmailListContext) {
		// shown again and again, like the menu of a menucolumn, which the list doesn't have
		this.menu = menu({
			isDropdown: true,
			removeOnClose: false,
			listeners: {
				beforeshow: ({target}) => this.update(target.dataSet.rowIndex)
			}
		});
		grid.on("remove", () => this.menu.remove());

		grid.on("rowcontextmenu", ({storeIndex, ev}) => {
			ev.preventDefault();
			this.menu.dataSet.table = grid;
			this.menu.dataSet.rowIndex = storeIndex;
			this.menu.showAt(ev);
		});

		// the delete key
		grid.on("delete", () => {
			this.rows = this.selectedRows();
			this.all = this.context.allResults();
			void this.delete();
		});

		grid.swipeActionsConfig = {
			start: (record: Email) => this.rights([record])?.maySetSeen ? [{
				icon: record.keywords["$seen"] ? "mark_email_unread" : "mark_email_read",
				cls: "primary",
				text: record.keywords["$seen"] ? t("Mark as unread") : t("Mark as read"),
				handler: (record: Email) => {
					this.rows = [record];
					this.all = undefined;
					void this.keyword("$seen", !record.keywords["$seen"]);
				}
			}] : [],
			// delete last, at the edge of the row
			end: (record: Email) => [
				{icon: "more_vert", text: t("More"), menu: this.menu},
				...(this.rights([record])?.mayRemoveItems ? [{
					icon: "delete" as const,
					cls: "danger",
					text: t("Delete"),
					handler: (record: Email) => {
						this.rows = [record];
						this.all = undefined;
						void this.delete();
					}
				}] : [])
			]
		};
	}

	/**
	 * The rights on the rows: those of the mailbox of the list, or of all mailboxes that the rows are in when the list
	 * shows a search in all mailboxes
	 *
	 * @param rows The rows, by default those of the menu
	 */
	private rights(rows: Email[] = this.rows): Mailbox["myRights"] | undefined {
		const listed = this.context.mailbox();
		if (listed) {
			return listed.myRights;
		}
		if (!rows.length) {
			return undefined;
		}
		const mailboxes = this.context.mailboxes(rows[0].emailAccountId);
		const all = rows.flatMap(r => Object.keys(r.mailboxIds).map(id => mailboxes.find(m => m.id == id)));
		if (!all.length || all.some(m => !m)) {
			// a mailbox that the tree doesn't know
			return undefined;
		}
		const rights = {...all[0]!.myRights};
		for (const key of Object.keys(rights) as (keyof Mailbox["myRights"])[]) {
			rights[key] = all.every(m => m!.myRights[key]);
		}
		return rights;
	}

	private selectedRows(): Email[] {
		return this.grid.rowSelection?.getSelected().map(row => row.record as Email) ?? [];
	}

	/**
	 * The rows of the actions, and the items of the menu for them
	 *
	 * @return false when there is no row, so the menu doesn't show
	 */
	private update(rowIndex: number): boolean {
		const row = this.grid.store.get(rowIndex) as Email | undefined;
		if (!row) {
			return false;
		}
		const selected = this.selectedRows();
		const inSelection = selected.some(r => r.id == row.id);
		this.rows = inSelection ? selected : [row];
		this.all = inSelection ? this.context.allResults() : undefined;

		const rows = this.rows;
		const rights = this.rights(rows);
		const all = (keyword: string) => rows.every(r => r.keywords[keyword]);
		const seen = all("$seen"), flagged = all("$flagged");
		const account = this.context.account(row.emailAccountId);
		const mailboxes = this.context.mailboxes(row.emailAccountId);
		const current = this.context.mailbox();

		this.menu.items.clear();
		this.menu.items.add(
			btn({
				icon: seen ? "mark_email_unread" : "mark_email_read",
				text: seen ? t("Mark as unread") : t("Mark as read"),
				disabled: !rights?.maySetSeen,
				handler: () => this.keyword("$seen", !seen)
			}),
			btn({
				icon: "flag",
				text: flagged ? t("Remove flag") : t("Flag"),
				disabled: !rights?.maySetKeywords,
				handler: () => this.keyword("$flagged", !flagged)
			})
		);

		if (account?.labels.length) {
			this.menu.items.add(btn({
				icon: "label",
				text: t("Labels"),
				disabled: !rights?.maySetKeywords,
				menu: menu({}, ...account.labels.map(label => this.labelButton(label, all(label.keyword))))
			}));
		}

		this.menu.items.add(
			btn({
				icon: "drive_file_move",
				text: t("Move to"),
				disabled: !rights?.mayRemoveItems,
				menu: menu({}, ...mailboxes
					.filter(m => m.myRights.mayAddItems && m.id != current?.id)
					.map(m => btn({text: mailboxPath(m, mailboxes), handler: () => this.moveTo(m.id)})))
			}),
			btn({
				icon: "delete",
				text: t("Delete"),
				disabled: !rights?.mayRemoveItems,
				handler: () => this.delete()
			})
		);
		const spam = spamTarget(rows, mailboxes);
		if (spam) {
			const button = spamButton(spam, true, () => this.moveTo(spam.mailbox.id));
			button.disabled = !rights?.mayRemoveItems;
			this.menu.items.add(button);
		}

		const sender = row.from?.[0]?.email;
		if (sender && rows.length == 1) {
			this.menu.items.add(
				comp({tagName: "hr"}),
				btn({
					icon: "person_search",
					text: t("Messages from this sender"),
					handler: () => this.context.searchSender(sender)
				})
			);
		}
		return true;
	}

	private labelButton(label: EmailLabel, on: boolean): Button {
		return labelItem(label, on, () => this.keyword(label.keyword, !on));
	}

	/**
	 * The messages of the rows: of the threads in the mailbox when a row is a thread
	 */
	private emails(): Promise<Email[]> {
		return emailsOfRows(this.rows, this.context.mailbox()?.id, this.context.collapseThreads());
	}

	private async keyword(keyword: string, value: boolean) {
		if (this.all) {
			await this.setAll(this.all, {["keywords/" + keyword]: value ? true : null});
			return;
		}
		await this.run(async () => setKeyword(await this.emails(), keyword, value));
	}

	private async moveTo(mailboxId: EntityID) {
		if (this.all) {
			const mailbox = this.context.mailboxes(this.rows[0].emailAccountId).find(m => m.id == mailboxId);
			if (await Window.confirm(t("Move all {count} messages to {mailbox}?")
				.replace("{count}", String(this.all.total)).replace("{mailbox}", mailbox ? mailboxName(mailbox) : ""))) {
				await this.setAll(this.all, {mailboxIds: {[mailboxId]: true}});
			}
			return;
		}
		await this.run(async () => moveTo(await this.emails(), mailboxId));
	}

	private async delete() {
		const rows = this.rows;
		if (!rows.length || !this.rights()?.mayRemoveItems) {
			return;
		}
		if (this.all) {
			await this.deleteAll(this.all, this.context.mailboxes(rows[0].emailAccountId));
			return;
		}
		await this.run(async () => {
			await deleteEmails(await this.emails(), this.context.mailboxes(rows[0].emailAccountId));
		});
	}

	/**
	 * Move all messages of the filter to the trash, or delete them for good in the trash or without a trash, after the
	 * user confirmed it
	 */
	private async deleteAll(all: AllResultsSelection, mailboxes: Mailbox[]) {
		const trash = mailboxes.find(m => m.role === "trash");
		const listed = this.context.mailbox();
		const toTrash = trash && listed?.id != trash.id;
		const question = toTrash ? t("Move all {count} messages to the trash?") : t("Delete all {count} messages for good?");
		if (await Window.confirm(question.replace("{count}", String(all.total)))) {
			await this.setAll(all, toTrash ? {mailboxIds: {[trash.id]: true}} : "destroy");
		}
	}

	/**
	 * Change all messages of the filter on the server, see Email/setAll
	 */
	private async setAll(all: AllResultsSelection, change: Record<string, any> | "destroy") {
		this.grid.mask();
		try {
			const failed = await setAll(all, change);
			if (failed) {
				void Window.error(t("{count} messages could not be changed.").replace("{count}", String(failed)));
			}
			this.grid.rowSelection?.clear();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.grid.unmask();
			void emailDS.updateFromServer();
			void mailboxDS.updateFromServer();
		}
	}

	private async run(action: () => Promise<unknown>) {
		try {
			await action();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}
}
