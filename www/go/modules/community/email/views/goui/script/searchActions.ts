import {btn, Button, comp, Component, EntityID, menu, Menu, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client} from "@intermesh/groupoffice-core";
import {EmailAccount, emailDS, Mailbox, mailboxDS} from "./Index.js";
import {mailboxName, mailboxPath} from "./emailActions.js";

/**
 * What the actions on all results of a search need to know of the e-mail client
 */
export interface SearchActionsContext {
	/** The filter of Email/query of the list, undefined without a search */
	filter(): Record<string, any> | undefined,
	/** The mailbox of the list, undefined for a search in all mailboxes of the account */
	mailbox(): Mailbox | undefined,
	/** The account of the list */
	accountId(): EntityID | undefined,
	mailboxes(accountId: EntityID): Mailbox[],
	account(accountId: EntityID): EmailAccount | undefined,
	/** Mask the list while the server changes the messages */
	mask(masked: boolean): void
}

/**
 * The menu in the search field with actions on all messages that a search finds, also those the list didn't load,
 * like "Move all" and "Delete all" of the old module. The server changes them, see Email/setAll.
 */
export class SearchActions {
	public readonly button: Button;
	private readonly count: Component;

	constructor(private readonly context: SearchActionsContext) {
		this.count = comp({cls: "email-menu-hint"});
		this.button = btn({
			icon: "more_vert",
			title: t("Actions on all results"),
			disabled: true,
			menu: menu({
				listeners: {
					beforeshow: ({target}) => this.update(target)
				}
			})
		});
	}

	/**
	 * Enable the menu when the list shows a search
	 */
	public update(target?: Menu) {
		const filter = this.context.filter();
		this.button.disabled = !filter;
		if (!target || !filter) {
			return;
		}
		const accountId = this.context.accountId();
		const mailboxes = accountId === undefined ? [] : this.context.mailboxes(accountId);
		const current = this.context.mailbox();
		// in all mailboxes the server checks every message
		const rights = current?.myRights;

		this.count.text = t("Counting the results...");
		void this.total(filter).then(total => this.count.text = t("{count} results").replace("{count}", String(total)));

		target.items.clear();
		target.items.add(
			this.count,
			btn({
				icon: "mark_email_read",
				text: t("Mark all as read"),
				disabled: rights ? !rights.maySetSeen : false,
				handler: () => this.change(filter, {"keywords/$seen": true})
			}),
			btn({
				icon: "mark_email_unread",
				text: t("Mark all as unread"),
				disabled: rights ? !rights.maySetSeen : false,
				handler: () => this.change(filter, {"keywords/$seen": null})
			}),
			btn({
				icon: "flag",
				text: t("Flag all"),
				disabled: rights ? !rights.maySetKeywords : false,
				handler: () => this.change(filter, {"keywords/$flagged": true})
			}),
			btn({
				icon: "outlined_flag",
				text: t("Remove all flags"),
				disabled: rights ? !rights.maySetKeywords : false,
				handler: () => this.change(filter, {"keywords/$flagged": null})
			}),
			comp({tagName: "hr"}),
			btn({
				icon: "drive_file_move",
				text: t("Move all to"),
				disabled: rights ? !rights.mayRemoveItems : !mailboxes.length,
				menu: menu({}, ...mailboxes
					.filter(m => m.myRights.mayAddItems && m.id != current?.id)
					.map(m => btn({text: mailboxPath(m, mailboxes), handler: () => this.moveAll(filter, m)})))
			}),
			btn({
				icon: "delete",
				text: t("Delete all"),
				disabled: rights ? !rights.mayRemoveItems : !mailboxes.length,
				handler: () => this.deleteAll(filter, mailboxes)
			})
		);
	}

	private async moveAll(filter: Record<string, any>, mailbox: Mailbox) {
		const total = await this.total(filter);
		if (await Window.confirm(t("Move all {count} results to {mailbox}?")
			.replace("{count}", String(total)).replace("{mailbox}", mailboxName(mailbox)))) {
			await this.change(filter, {mailboxIds: {[mailbox.id]: true}});
		}
	}

	/**
	 * Move all results to the trash, or delete them for good in the trash or without a trash, after the user confirmed
	 * it
	 */
	private async deleteAll(filter: Record<string, any>, mailboxes: Mailbox[]) {
		const total = await this.total(filter);
		const trash = mailboxes.find(m => m.role === "trash");
		const toTrash = trash && this.context.mailbox()?.id != trash.id;
		const question = toTrash ? t("Move all {count} results to the trash?") : t("Delete all {count} results for good?");
		if (await Window.confirm(question.replace("{count}", String(total)))) {
			await this.change(filter, toTrash ? {mailboxIds: {[trash.id]: true}} : "destroy");
		}
	}

	/**
	 * The number of messages of the filter, not threads: those an action changes
	 */
	private async total(filter: Record<string, any>): Promise<number> {
		return (await emailDS.query({filter, limit: 1, calculateTotal: true})).total ?? 0;
	}

	/**
	 * Change or delete all messages of the filter on the server, see Email/setAll
	 *
	 * @param change A patch of Email/set for every message, or "destroy" to delete them for good
	 */
	private async change(filter: Record<string, any>, change: Record<string, any> | "destroy") {
		this.context.mask(true);
		try {
			const result = await client.jmap("Email/setAll", change === "destroy"
				? {filter, destroy: true}
				: {filter, update: change});
			const failed = change === "destroy" ? result.notDestroyed : result.notUpdated;
			if (failed) {
				void Window.error(t("{count} messages could not be changed.").replace("{count}", String(failed)));
			}
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.context.mask(false);
			void emailDS.updateFromServer();
			void mailboxDS.updateFromServer();
		}
	}
}
