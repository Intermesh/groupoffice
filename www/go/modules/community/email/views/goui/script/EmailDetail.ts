import {btn, Button, comp, Component, E, EntityID, Format, h3, menu, Menu, t, tbar, Toolbar} from "@intermesh/goui";
import {Email, EmailAddress, emailDS, formatAddress, formatNames, Mailbox, mailboxDS, threadDS} from "./Index.js";
import {MessageBody} from "./MessageBody.js";
import {composeForward, composeReply, editDraft} from "./composeActions.js";
import {modules} from "@intermesh/groupoffice-core";

/**
 * The extension point of the actions on an e-mail: another module adds an action with
 * `modules.register({..., extensions: {[EMAIL_ACTIONS]: [{icon, text, handler}]}})`.
 */
export const EMAIL_ACTIONS = "community/email/emailActions";

/**
 * An action that another module adds to an e-mail, see {@link EMAIL_ACTIONS}
 */
export interface EmailAction {
	icon?: string
	text: string
	handler: (email: Email) => void
}

/**
 * A message: what the index knows of it (the headers, the mailboxes, the keywords and the thread), and its body and
 * attachments from the IMAP server, see {@see MessageBody}
 *
 * The headers are set as text, never as HTML. A message is marked as read when it's opened.
 */
export class EmailDetail extends Component {
	public readonly toolbar: Toolbar;
	private readonly content: Component;
	private readonly body = new MessageBody();
	private readonly seenButton: Button;
	private readonly flagButton: Button;
	private readonly moveMenu: Menu;
	private readonly moveButton: Button;
	private readonly deleteButton: Button;
	private readonly replyButton: Button;
	private readonly replyAllButton: Button;
	private readonly forwardButton: Button;
	private readonly editButton: Button;
	private readonly moreMenu: Menu;
	private readonly moreButton: Button;
	private email?: Email;
	/** The mailboxes of the account of the message, for moving it */
	private accountMailboxes: Mailbox[] = [];

	constructor() {
		super();
		this.cls = "vbox email-detail";
		this.width = 500;

		this.items.add(
			this.toolbar = tbar({cls: "border-bottom"},
				this.editButton = btn({icon: "edit", text: t("Edit"), hidden: true, handler: () => this.email && void editDraft(this.email)}),
				this.replyButton = btn({icon: "reply", title: t("Reply"), disabled: true, handler: () => this.email && void composeReply(this.email, false)}),
				this.replyAllButton = btn({icon: "reply_all", title: t("Reply all"), disabled: true, handler: () => this.email && void composeReply(this.email, true)}),
				this.forwardButton = btn({icon: "forward", title: t("Forward"), disabled: true, handler: () => this.email && void composeForward(this.email)}),
				this.seenButton = btn({icon: "mark_email_unread", disabled: true, handler: () => this.toggleKeyword("$seen")}),
				this.flagButton = btn({icon: "flag", disabled: true, handler: () => this.toggleKeyword("$flagged")}),
				this.moveButton = btn({icon: "drive_file_move", title: t("Move to"), disabled: true, menu: this.moveMenu = menu()}),
				this.deleteButton = btn({icon: "delete", title: t("Delete"), disabled: true, handler: () => this.delete()}),
				this.moreButton = btn({icon: "more_vert", title: t("More"), hidden: true, menu: this.moreMenu = menu()}),
				"->"
			),
			this.content = comp({cls: "pad scroll", flex: 1})
		);
	}

	public async load(id: EntityID) {
		const email = await emailDS.single(id);
		const [mailboxes, thread, accountMailboxIds] = await Promise.all([
			mailboxDS.get(Object.keys(email.mailboxIds)),
			threadDS.single(email.threadId),
			mailboxDS.query({filter: {emailAccountId: email.emailAccountId}} as any)
		]);
		this.email = email;
		this.accountMailboxes = (await mailboxDS.get(accountMailboxIds.ids)).list;
		this.updateActions(mailboxes.list);
		const threadEmails = thread.emailIds.length > 1 ? (await emailDS.get(thread.emailIds)).list : [];

		this.content.items.clear();
		this.content.items.add(
			h3(email.subject || t("No subject")),
			this.fields([
				[t("From"), this.addresses(email.from)],
				[t("To"), this.addresses(email.to)],
				[t("CC"), this.addresses(email.cc)],
				[t("BCC"), this.addresses(email.bcc)],
				[t("Reply to"), this.addresses(email.replyTo)],
				[t("Received"), Format.dateTime(email.receivedAt)],
				[t("Sent"), email.sentAt ? Format.dateTime(email.sentAt) : ""],
				[t("Size"), Format.fileSize(email.size)],
				[t("Attachment"), email.hasAttachment ? t("Yes") : t("No")],
				[t("Mailboxes"), mailboxes.list.map(m => m.name).join(", ")],
				[t("Keywords"), Object.keys(email.keywords).join(", ")],
				["Message-ID", (email.messageId ?? []).join(" ")],
				["In-Reply-To", (email.inReplyTo ?? []).join(" ")],
				["ID", email.id + " / " + t("Thread") + " " + email.threadId]
			]),
			this.body
		);
		void this.body.load(email.id);

		if (!email.keywords["$seen"] && !this.seenButton.disabled) {
			void emailDS.update(email.id, {"keywords/$seen": true}).then(() => this.setKeyword("$seen", true));
		}

		if (threadEmails.length) {
			this.content.items.add(
				h3(t("Thread")),
				this.fields(threadEmails.map((e: Email) => [
					Format.dateTime(e.receivedAt),
					formatNames(e.from) + ": " + (e.subject || t("No subject")) + (e.id == email.id ? " ◀" : "")
				]))
			);
		}
	}

	/**
	 * Enable the actions that the user may do on the message, and show its state
	 */
	private updateActions(mailboxes: Mailbox[]) {
		const rights = mailboxes[0]?.myRights;
		this.seenButton.disabled = !rights?.maySetSeen;
		this.flagButton.disabled = !rights?.maySetKeywords;
		this.deleteButton.disabled = !rights?.mayRemoveItems;
		this.moveButton.disabled = !rights?.mayRemoveItems;
		for (const button of [this.replyButton, this.replyAllButton, this.forwardButton]) {
			button.disabled = !rights?.maySubmit;
		}
		this.editButton.hidden = !this.email?.keywords["$draft"] || !rights?.maySubmit;
		this.showKeywords();

		this.moreMenu.items.clear();
		const email = this.email!;
		for (const action of modules.getExtensions<EmailAction>(EMAIL_ACTIONS)) {
			this.moreMenu.items.add(btn({icon: action.icon as any, text: action.text, handler: () => action.handler(email)}));
		}
		this.moreButton.hidden = this.moreMenu.items.count() === 0;

		this.moveMenu.items.clear();
		for (const mailbox of this.accountMailboxes) {
			if (mailbox.myRights.mayAddItems && !this.email!.mailboxIds[mailbox.id]) {
				this.moveMenu.items.add(btn({
					text: this.path(mailbox),
					handler: () => this.moveTo(mailbox.id)
				}));
			}
		}
	}

	/**
	 * The name of a mailbox with the names of its parents, eg. "Projects / 2026"
	 */
	private path(mailbox: Mailbox): string {
		const parent = mailbox.parentId ? this.accountMailboxes.find(m => m.id == mailbox.parentId) : undefined;
		return parent ? this.path(parent) + " / " + mailbox.name : mailbox.name;
	}

	private showKeywords() {
		const keywords = this.email?.keywords ?? {};
		this.seenButton.icon = keywords["$seen"] ? "mark_email_unread" : "mark_email_read";
		this.seenButton.title = keywords["$seen"] ? t("Mark as unread") : t("Mark as read");
		this.flagButton.title = keywords["$flagged"] ? t("Remove flag") : t("Flag");
		this.flagButton.el.classList.toggle("email-flagged", !!keywords["$flagged"]);
	}

	private setKeyword(keyword: string, value: boolean) {
		if (!this.email) {
			return;
		}
		const keywords = {...this.email.keywords};
		if (value) {
			keywords[keyword] = true;
		} else {
			delete keywords[keyword];
		}
		this.email.keywords = keywords;
		this.showKeywords();
	}

	private async toggleKeyword(keyword: string) {
		const email = this.email;
		if (!email) {
			return;
		}
		const value = !email.keywords[keyword];
		await emailDS.update(email.id, {["keywords/" + keyword]: value ? true : null});
		if (this.email === email) {
			this.setKeyword(keyword, value);
		}
	}

	private async moveTo(mailboxId: EntityID) {
		const email = this.email;
		if (!email) {
			return;
		}
		await emailDS.update(email.id, {mailboxIds: {[mailboxId]: true}});
		this.clear();
	}

	/**
	 * Move the message to the trash, or delete it for good when it's in the trash already or there is no trash
	 */
	private async delete() {
		const email = this.email;
		if (!email) {
			return;
		}
		const trash = this.accountMailboxes.find(m => m.role === "trash");
		if (trash && !email.mailboxIds[trash.id]) {
			await this.moveTo(trash.id);
		} else if (await emailDS.confirmDestroy([email.id]) !== false) {
			this.clear();
		}
	}

	private clear() {
		this.email = undefined;
		this.content.items.clear();
		for (const button of [this.seenButton, this.flagButton, this.moveButton, this.deleteButton, this.replyButton, this.replyAllButton, this.forwardButton]) {
			button.disabled = true;
		}
		this.editButton.hidden = true;
		this.moreButton.hidden = true;
	}

	private addresses(addresses: EmailAddress[] | null): string {
		return (addresses ?? []).map(formatAddress).join(", ");
	}

	/**
	 * A definition list of the fields that have a value
	 */
	private fields(rows: [string, string][]): Component {
		const dl = comp({tagName: "dl"});
		for (const [label, value] of rows) {
			if (value) {
				dl.items.add(comp({tagName: "dt", text: label}), comp({tagName: "dd", text: value}));
			}
		}
		return dl;
	}
}
