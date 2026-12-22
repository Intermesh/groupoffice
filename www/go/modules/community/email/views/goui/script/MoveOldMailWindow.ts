import {btn, comp, datefield, DateTime, fieldset, form, Form, Format, select, tbar, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client} from "@intermesh/groupoffice-core";
import {emailDS, Mailbox, mailboxDS} from "./Index.js";
import {mailboxName, mailboxPath} from "./emailActions.js";
import {dayToUtc} from "./rules.js";

/**
 * Move the messages of a mailbox that are older than a date to another mailbox of the account, like an archive, as
 * "Move old mails" of the old module did. The server moves them, see Email/setAll.
 */
export class MoveOldMailWindow extends Window {
	private readonly form: Form;

	/**
	 * @param mailbox The mailbox with the old messages
	 * @param mailboxes The mailboxes of its account
	 */
	constructor(private readonly mailbox: Mailbox, private readonly mailboxes: Mailbox[]) {
		super();
		this.title = t("Move old mail") + ": " + mailboxName(mailbox);
		this.width = 480;
		this.modal = true;

		const targets = mailboxes.filter(m => m.id != mailbox.id && m.myRights.mayAddItems);
		// an archive, like the old module had the trash
		const target = targets.find(m => m.role === "archive") ?? targets.find(m => m.role === "trash") ?? targets[0];

		this.items.add(
			this.form = form({
					cls: "vbox fit",
					handler: () => void this.move()
				},
				fieldset({flex: 1, cls: "flow"},
					comp({
						tagName: "p",
						text: t("All messages in this mailbox that were received before the date are moved to the other mailbox.")
					}),
					datefield({
						name: "before",
						label: t("Received before"),
						required: true,
						value: new DateTime().addYears(-1).format("Y-m-d")
					}),
					select({
						name: "mailboxId",
						label: t("Move to"),
						required: true,
						value: target?.id,
						options: targets.map(m => ({value: m.id, name: mailboxPath(m, mailboxes)}))
					})
				),
				tbar({},
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Move")})
				)
			)
		);
	}

	private async move() {
		const {before, mailboxId} = this.form.value;
		const target = this.mailboxes.find(m => m.id == mailboxId);
		const filter = {inMailbox: this.mailbox.id, before: dayToUtc(before, false)};
		try {
			this.mask();
			const total = (await emailDS.query({filter, limit: 1, calculateTotal: true})).total ?? 0;
			this.unmask();
			if (!total) {
				void Window.alert(t("No messages were received before this date."));
				return;
			}
			if (!target || !await Window.confirm(t("Move all {count} messages received before {date} to {mailbox}?")
				.replace("{count}", String(total))
				.replace("{date}", Format.date(before))
				.replace("{mailbox}", mailboxName(target)))) {
				return;
			}
			this.mask();
			const result = await client.jmap("Email/setAll", {filter, update: {mailboxIds: {[target.id]: true}}});
			if (result.notUpdated) {
				void Window.error(t("{count} messages could not be changed.").replace("{count}", String(result.notUpdated)));
			}
			this.close();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
			void emailDS.updateFromServer();
			void mailboxDS.updateFromServer();
		}
	}
}

/**
 * Open "Move old mail" for a mailbox
 */
export function showMoveOldMail(mailbox: Mailbox, mailboxes: Mailbox[]): MoveOldMailWindow {
	const win = new MoveOldMailWindow(mailbox, mailboxes);
	win.show();
	return win;
}
