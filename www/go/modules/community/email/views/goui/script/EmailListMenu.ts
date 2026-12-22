import {btn, Button, comp, EntityID, menu, Menu, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {Email, EmailAccount, EmailLabel, Mailbox} from "./Index.js";
import {deleteEmails, emailsOfRows, labelItem, mailboxItems, moveTo, setKeyword, spamButton, spamTarget, transferTo} from "./emailActions.js";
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
	/** All accounts of the user, for "Move to" and "Copy to" another account */
	accounts(): EmailAccount[],
	/** Whether a row is a thread, see the user setting collapseThreads */
	collapseThreads(): boolean,
	/** Search the messages from an address */
	searchSender(email: string): void
}

/**
 * The actions on the messages of rows of the list: the menu of a row, its context menu and the "More" swipe action
 *
 * An action applies to the selected rows when the row of the menu is one of them, otherwise to that row.
 */
export class EmailListMenu {
	public readonly menu: Menu;
	private rows: Email[] = [];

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
			void this.delete();
		});

		grid.swipeActionsConfig = {
			start: (record: Email) => this.rights([record])?.maySetSeen ? [{
				icon: record.keywords["$seen"] ? "mark_email_unread" : "mark_email_read",
				cls: "primary",
				text: record.keywords["$seen"] ? t("Mark as unread") : t("Mark as read"),
				handler: (record: Email) => {
					this.rows = [record];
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
		this.rows = selected.some(r => r.id == row.id) ? selected : [row];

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
				menu: menu({}, ...mailboxItems(row.emailAccountId, this.context.accounts(), this.context.mailboxes,
					m => m.id != current?.id, m => this.transferTo(m, false)))
			}),
			btn({
				icon: "file_copy",
				text: t("Copy to"),
				menu: menu({}, ...mailboxItems(row.emailAccountId, this.context.accounts(), this.context.mailboxes,
					m => m.id != current?.id, m => this.transferTo(m, true)))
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
		await this.run(async () => setKeyword(await this.emails(), keyword, value));
	}

	private async moveTo(mailboxId: EntityID) {
		await this.run(async () => moveTo(await this.emails(), mailboxId));
	}

	/**
	 * Move or copy the messages to a mailbox, also of another account
	 */
	private async transferTo(mailbox: Mailbox, copy: boolean) {
		this.grid.mask();
		try {
			await this.run(async () => {
				const failed = await transferTo(await this.emails(), mailbox, copy);
				if (failed) {
					void Window.error(t("{count} messages could not be changed.").replace("{count}", String(failed)));
				}
			});
		} finally {
			this.grid.unmask();
		}
	}

	private async delete() {
		const rows = this.rows;
		if (!rows.length || !this.rights()?.mayRemoveItems) {
			return;
		}
		await this.run(async () => {
			await deleteEmails(await this.emails(), this.context.mailboxes(rows[0].emailAccountId));
		});
	}

	private async run(action: () => Promise<unknown>) {
		try {
			await action();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}
}
