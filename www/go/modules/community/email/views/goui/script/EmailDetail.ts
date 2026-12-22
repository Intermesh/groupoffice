import {btn, Button, comp, Component, dl, E, EntityID, Format, h3, hr, menu, Menu, router, tbar, Toolbar, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {Email, EmailAccount, EmailAddress, emailAccountDS, emailDS, EmailLabel, formatAddress, formatNames, Mailbox, mailboxDS, threadDS} from "./Index.js";
import {MessageBody} from "./MessageBody.js";
import {escapeHtml} from "./MessageHtml.js";
import {labelChips, labelItem, mailboxItems, mailboxPath, spamTarget, toOtherAccount} from "./emailActions.js";
import {composeForward, composeReply, editDraft} from "./composeActions.js";
import {activeItem, addressLink, AddressMenu, client, modules} from "@intermesh/groupoffice-core";
import {EmailContent, loadContent} from "./content.js";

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
	/**
	 * @param email The message as the index has it, with its headers
	 * @param content Loads the body and the attachments, see {@see EmailContent}
	 */
	handler?: (email: Email, content: () => Promise<EmailContent>) => void
	/** The actions of a submenu, like "Save as" */
	items?: EmailAction[]
}

/**
 * The extension point of opening an unread e-mail, for example to link it automatically: another module adds a
 * handler with `modules.register({..., extensions: {[EMAIL_OPENED]: [(email) => {...}]}})`. A handler runs once per
 * message, when it's still unread, and the message is marked as read at the same time.
 */
export const EMAIL_OPENED = "community/email/emailOpened";

export type EmailOpenedHandler = (email: Email) => void | Promise<void>;

/**
 * The extension point of what another module shows under the headers of a message, like the items that the
 * savemailas module linked it to: a module adds a function with
 * `modules.register({..., extensions: {[MESSAGE_DETAILS]: [(email) => component]}})`. It's called when the message is
 * expanded the first time, and may return nothing.
 */
export const MESSAGE_DETAILS = "community/email/messageDetails";

export type MessageDetails = (email: Email) => Component | undefined;

/**
 * The roles of the mailboxes whose messages aren't shown in a thread, unless the opened message is in one
 */
const HIDDEN_ROLES = ["trash", "junk"];

/**
 * A message with the other messages of its thread: what the index knows of them (the headers, the mailboxes, the
 * keywords and the thread), and their bodies and attachments from the IMAP server, see {@see MessageBody}
 *
 * The messages are under each other, the oldest on top. The opened message is expanded and scrolled into view, the
 * others are a line that expands on a click. The toolbar acts on the message that was expanded last.
 *
 * The headers are set as text, never as HTML. A message is marked as read when it's expanded.
 */
export class EmailDetail extends Component {
	public readonly toolbar: Toolbar;
	private readonly content: Component;
	private readonly seenButton: Button;
	/** Flag and the labels of the account */
	private readonly labelButton: Button;
	private readonly moveMenu: Menu;
	private readonly moveButton: Button;
	private readonly deleteButton: Button;
	/** Move to spam, or "Not spam" in the spam mailbox, see {@link spamTarget} */
	private readonly spamButton: Button;
	private readonly replyButton: Button;
	private readonly replyAllButton: Button;
	private readonly forwardButton: Button;
	private readonly editButton: Button;
	private readonly moreMenu: Menu;
	private readonly moreButton: Button;
	/** Takes the free space, so the buttons are on the right */
	private readonly spacer: Component;
	/** The buttons that move into the more menu when the toolbar is too narrow, in their order */
	private readonly overflowItems: Component[];
	/** The ones of {@link overflowItems} that are in the more menu now */
	private moved: Component[] = [];
	/** Between the moved buttons and the items of the more menu itself */
	private readonly movedSeparator: Component;
	/** The items of the more menu itself, see {@link updateActions} */
	private moreItems: Component[] = [];
	/** Show the other messages of the thread too, see the user setting collapseThreads */
	public showThread = true;

	/**
	 * Searches the messages from an address in the list. Without it, the menu has no "Messages from this sender".
	 */
	public searchSender?: (email: string) => void;
	/** All accounts of the user, for "Move to" another account. Without it, only the mailboxes of the message's own. */
	public accounts?: () => EmailAccount[];
	/** The mailboxes of another account */
	public mailboxesOf?: (accountId: EntityID) => Mailbox[];
	/** The message that the toolbar acts on */
	private email?: Email;
	/** The messages of the thread that are shown, oldest first */
	private threadEmails: Email[] = [];
	/** The card of each shown message, by ID */
	private cards: Record<string, MessageCard> = {};
	/** The ID of the message that is loading, to ignore an earlier load that returns later */
	private loadingId?: EntityID;
	/** The mailboxes of the account of the message, for moving it */
	private accountMailboxes: Mailbox[] = [];
	private labels: EmailLabel[] = [];
	/** The labels of the active message, after the subject */
	private subjectLabels?: Component;

	constructor() {
		super();
		this.cls = "vbox email-detail";
		this.width = 500;

		this.items.add(
			// the buttons are on the right; the ones that don't fit, like on a phone, go into the more menu
			this.toolbar = tbar({cls: "border-bottom"},
				this.spacer = comp({flex: 1, cls: "email-detail-spacer"}),
				this.editButton = btn({icon: "edit", text: t("Edit"), hidden: true, handler: () => this.email && void editDraft(this.email)}),
				this.replyButton = btn({icon: "reply", title: t("Reply"), disabled: true, handler: () => this.email && void composeReply(this.email, false)}),
				this.replyAllButton = btn({icon: "reply_all", title: t("Reply all"), disabled: true, handler: () => this.email && void composeReply(this.email, true)}),
				this.forwardButton = btn({icon: "forward", title: t("Forward"), disabled: true, handler: () => this.email && void composeForward(this.email)}),
				hr(),
				this.seenButton = btn({icon: "mark_email_unread", disabled: true, handler: () => this.toggleKeyword("$seen")}),
				this.labelButton = btn({
					icon: "label",
					title: t("Flag and labels"),
					disabled: true,
					menu: menu({listeners: {beforeshow: ({target}) => this.updateLabelMenu(target)}})
				}),
				this.moveButton = btn({icon: "drive_file_move", title: t("Move to"), disabled: true, menu: this.moveMenu = menu()}),
				this.spamButton = btn({icon: "report", title: t("Move to spam"), hidden: true, handler: () => this.spam()}),
				this.deleteButton = btn({icon: "delete", title: t("Delete"), disabled: true, handler: () => this.delete()}),
				this.moreButton = btn({icon: "more_vert", title: t("More"), hidden: true, menu: this.moreMenu = menu({},
					this.movedSeparator = hr({hidden: true})
				)})
			),
			this.content = comp({cls: "pad scroll", flex: 1})
		);

		const items = this.toolbar.items.getArray();
		this.overflowItems = items.slice(items.indexOf(this.editButton), items.indexOf(this.moreButton));

		let observer: ResizeObserver | undefined;
		this.toolbar.on("render", () => {
			observer = new ResizeObserver(() => this.syncOverflow());
			observer.observe(this.toolbar.el);
		});
		this.on("remove", () => observer?.disconnect());
	}

	/**
	 * Move the last buttons into the more menu while the toolbar is too narrow, and back when they fit
	 */
	private syncOverflow() {
		const el = this.toolbar.el;
		if (!el.offsetWidth) {
			return;
		}
		const gap = parseFloat(getComputedStyle(el).gap) || 0;
		const tooNarrow = () => el.scrollWidth > el.clientWidth + 1;

		while (tooNarrow()) {
			const last = this.overflowItems[this.overflowItems.length - this.moved.length - 1];
			if (!last) {
				break;
			}
			// a separator has no width of its own in the toolbar
			last.dataSet.tbWidth = Math.max(last.el.getBoundingClientRect().width + gap, 16);
			last.dataSet.tbText = last.text;
			if (!last.text && last.title) {
				last.text = last.title;
			}
			// the menu must be rendered to take rendered components
			if (!this.moreMenu.rendered) {
				this.moreMenu.render();
			}
			this.moreMenu.items.insert(0, last);
			this.moved.unshift(last);
		}

		while (this.moved.length && this.spacer.el.getBoundingClientRect().width > Number(this.moved[0].dataSet.tbWidth)) {
			const first = this.moved.shift()!;
			first.text = first.dataSet.tbText;
			this.toolbar.items.insert(this.toolbar.items.indexOf(this.moreButton), first);
		}

		this.movedSeparator.hidden = !this.moved.length || !this.moreItems.length;
		// the more menu holds moved buttons, also without a message
		this.moreButton.hidden = !this.moved.length && !this.email;
	}

	/**
	 * Show a message with the other messages of its thread
	 */
	public async load(id: EntityID) {
		this.loadingId = id;
		const email = await emailDS.single(id);
		const [thread, accountMailboxIds, account] = await Promise.all([
			threadDS.single(email.threadId),
			mailboxDS.query({filter: {emailAccountId: email.emailAccountId}} as any),
			// the labels; a user who may read the messages may read the account
			emailAccountDS.single(email.emailAccountId).catch(() => undefined)
		]);
		const accountMailboxes = (await mailboxDS.get(accountMailboxIds.ids)).list;
		const emails = this.showThread && thread.emailIds.length > 1 ? (await emailDS.get(thread.emailIds)).list : [email];
		if (this.loadingId !== id) {
			return;
		}
		this.accountMailboxes = accountMailboxes;
		this.labels = account?.labels ?? [];

		const hidden = new Set(accountMailboxes.filter(m => HIDDEN_ROLES.includes(m.role ?? "")).map(m => String(m.id)));
		const isHidden = (e: Email) => Object.keys(e.mailboxIds).every(id => hidden.has(id));
		this.threadEmails = emails
			.filter(e => e.id == email.id || isHidden(email) || !isHidden(e))
			.sort((a, b) => a.receivedAt.localeCompare(b.receivedAt));

		this.content.items.clear();
		this.cards = {};
		// the labels of the active message after the subject, see showKeywords()
		this.subjectLabels = comp({cls: "email-subject-labels"});
		this.content.items.add(comp({cls: "hbox gap email-subject"}, h3(email.subject || t("No subject")), this.subjectLabels));
		for (const e of this.threadEmails) {
			const card = new MessageCard(e, this.mailboxNames(e), () => this.activate(e), this.threadEmails.length > 1,
				(address) => this.searchSender ? [btn({
					icon: "person_search",
					text: t("Messages from this sender"),
					handler: () => this.searchSender!(address.email)
				})] : [],
				this.mayReplace(e) ? (copyId) => this.attachmentsDeleted(e.id, copyId) : undefined);
			// not for the copy of a message that the user sent, which has the header of the user's own request
			card.mayAnswerReadNotification = !!this.accountMailboxes.find(m => e.mailboxIds[m.id] && m.role !== "sent" && m.role !== "drafts")
				&& !e.keywords["$draft"];
			this.cards[e.id] = card;
			this.content.items.add(card);
		}
		this.activate(email);

		// the opened message at the top of the view, the older ones above it
		const card = this.cards[email.id];
		requestAnimationFrame(() => card.el.scrollIntoView({block: "start"}));
	}

	/**
	 * Expand a message of the thread and let the toolbar act on it
	 */
	private activate(email: Email) {
		this.email = email;
		// for AI assistants that are asked about "this e-mail"
		activeItem.set("Email", email.id, email.subject);
		for (const [id, card] of Object.entries(this.cards)) {
			card.el.classList.toggle("active", id == email.id);
		}
		this.cards[email.id]?.expand();
		const mailboxes = this.accountMailboxes.filter(m => email.mailboxIds[m.id]);
		this.updateActions(mailboxes);
		this.opened(email, mailboxes);
	}

	/**
	 * Mark a message as read when it's expanded, and tell the modules that handle opening an unread message
	 */
	private opened(email: Email, mailboxes: Mailbox[]) {
		if (email.keywords["$seen"]) {
			return;
		}
		// an extension point instead of an event: other modules can't reach this component to listen on it, and they
		// add a handler by the point's name without importing this module's script
		for (const handler of modules.getExtensions<EmailOpenedHandler>(EMAIL_OPENED)) {
			// a module's failure doesn't stop opening the message
			Promise.resolve().then(() => handler(email)).catch(e => console.error(e));
		}
		if (mailboxes[0]?.myRights.maySetSeen) {
			void emailDS.update(email.id, {"keywords/$seen": true}).then(() => {
				if (this.email === email) {
					this.setKeyword("$seen", true);
				} else {
					email.keywords = {...email.keywords, "$seen": true};
				}
				this.cards[email.id]?.showKeywords();
			});
		}
	}

	/**
	 * Whether the user may replace a message by a copy, like one without its attachments: add it to and remove it from
	 * all its mailboxes
	 */
	private mayReplace(email: Email): boolean {
		const mailboxes = this.accountMailboxes.filter(m => email.mailboxIds[m.id]);
		return mailboxes.length > 0 && mailboxes.every(m => m.myRights.mayAddItems && m.myRights.mayRemoveItems);
	}

	/**
	 * Show the copy without attachments instead of the message, also in the address bar
	 */
	private attachmentsDeleted(emailId: EntityID, copyId: EntityID) {
		const path = router.getPath();
		if (path.endsWith("/" + emailId)) {
			router.setPath(path.substring(0, path.length - String(emailId).length) + copyId);
		}
		void this.load(copyId);
	}

	private mailboxNames(email: Email): string {
		return this.accountMailboxes.filter(m => email.mailboxIds[m.id]).map(m => this.path(m)).join(", ");
	}

	/**
	 * Enable the actions that the user may do on the message, and show its state
	 */
	private updateActions(mailboxes: Mailbox[]) {
		const rights = mailboxes[0]?.myRights;
		this.seenButton.disabled = !rights?.maySetSeen;
		this.labelButton.disabled = !rights?.maySetKeywords;
		this.deleteButton.disabled = !rights?.mayRemoveItems;
		const spam = this.email ? spamTarget([this.email], this.accountMailboxes) : undefined;
		this.spamButton.hidden = !spam;
		this.spamButton.disabled = !rights?.mayRemoveItems;
		if (spam) {
			this.spamButton.icon = spam.spam ? "report" : "report_off";
			this.spamButton.title = spam.spam ? t("Move to spam") : t("Not spam");
		}
		this.moveButton.disabled = !rights?.mayRemoveItems;
		for (const button of [this.replyButton, this.replyAllButton, this.forwardButton]) {
			button.disabled = !rights?.maySubmit;
		}
		this.editButton.hidden = !this.email?.keywords["$draft"] || !rights?.maySubmit;
		this.showKeywords();

		// the buttons that moved into the menu stay
		this.moreItems.forEach(item => item.remove());
		const email = this.email!;
		this.moreItems = [
			btn({icon: "print", text: t("Print"), handler: () => this.cards[email.id]?.printMessage()}),
			btn({icon: "code", text: t("View source"), handler: () => void showSource(email)}),
			btn({icon: "download", text: t("Download"), handler: () => void client.downloadBlobId(email.blobId, (email.subject || "message") + ".eml")})
		];
		const sender = email.from?.[0]?.email;
		if (sender && this.searchSender) {
			const search = this.searchSender;
			this.moreItems.push(btn({icon: "person_search", text: t("Messages from this sender"), handler: () => search(sender)}));
		}
		for (const action of modules.getExtensions<EmailAction>(EMAIL_ACTIONS)) {
			// a submenu without items, like "Save as" without modules to save in
			if (!action.items || action.items.length) {
				this.moreItems.push(this.actionButton(action, email));
			}
		}
		this.moreMenu.items.add(...this.moreItems);
		this.moreButton.hidden = false;
		// the edit button of a draft takes room
		requestAnimationFrame(() => this.syncOverflow());

		this.moveMenu.items.clear();
		this.moveMenu.items.add(...mailboxItems(
			email.emailAccountId,
			this.accounts?.() ?? [],
			(accountId) => accountId == email.emailAccountId ? this.accountMailboxes : this.mailboxesOf?.(accountId) ?? [],
			(mailbox) => !email.mailboxIds[mailbox.id],
			(mailbox) => void (mailbox.emailAccountId == email.emailAccountId ? this.moveTo(mailbox.id) : this.moveToAccount(mailbox))
		));
	}

	private actionButton(action: EmailAction, email: Email): Button {
		const config: Partial<Button> & {menu?: Menu} = {icon: action.icon as any, text: action.text};
		if (action.items?.length) {
			config.menu = menu({}, ...action.items.map(item => this.actionButton(item, email)));
		} else if (action.handler) {
			config.handler = () => action.handler!(email, () => loadContent(email.id));
		}
		return btn(config);
	}

	/**
	 * The name of a mailbox with the names of its parents, eg. "Projects / 2026"
	 */
	private path(mailbox: Mailbox): string {
		return mailboxPath(mailbox, this.accountMailboxes);
	}

	private showKeywords() {
		const keywords = this.email?.keywords ?? {};
		this.seenButton.icon = keywords["$seen"] ? "mark_email_unread" : "mark_email_read";
		this.seenButton.title = keywords["$seen"] ? t("Mark as unread") : t("Mark as read");
		// a flagged message shows the flag, like the list
		this.labelButton.icon = keywords["$flagged"] ? "flag" : "label";
		this.labelButton.el.classList.toggle("email-flagged", !!keywords["$flagged"]);
		const chips = labelChips(this.labels, keywords);
		this.subjectLabels?.items.replace(...(chips ? [chips] : []));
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
		this.cards[this.email.id]?.showKeywords();
	}

	/**
	 * The menu of the label button: flag and the labels of the account
	 */
	private updateLabelMenu(labelMenu: Menu) {
		const keywords = this.email?.keywords ?? {};
		labelMenu.items.clear();
		labelMenu.items.add(btn({
			icon: "flag",
			cls: keywords["$flagged"] ? "email-flagged" : "",
			text: keywords["$flagged"] ? t("Remove flag") : t("Flag"),
			handler: () => this.toggleKeyword("$flagged")
		}));
		if (this.labels.length) {
			labelMenu.items.add(comp({tagName: "hr"}));
		}
		for (const label of this.labels) {
			labelMenu.items.add(labelItem(label, !!keywords[label.keyword], () => this.toggleKeyword(label.keyword)));
		}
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

	/**
	 * Move the message to a mailbox of another account
	 */
	private async moveToAccount(mailbox: Mailbox) {
		const email = this.email;
		if (!email) {
			return;
		}
		this.mask();
		try {
			if (await toOtherAccount([email], mailbox.id, false)) {
				void Window.error(t("{count} messages could not be changed.").replace("{count}", "1"));
			} else {
				this.removeFromThread(email);
			}
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}

	private async moveTo(mailboxId: EntityID) {
		const email = this.email;
		if (!email) {
			return;
		}
		await emailDS.update(email.id, {mailboxIds: {[mailboxId]: true}});
		this.removeFromThread(email);
	}

	/**
	 * Move the message to the spam mailbox, or out of it to the inbox
	 */
	private async spam() {
		const target = this.email ? spamTarget([this.email], this.accountMailboxes) : undefined;
		if (target) {
			await this.moveTo(target.mailbox.id);
		}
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
			this.removeFromThread(email);
		}
	}

	/**
	 * After a message was moved or deleted: the newest of the other messages is the one the toolbar acts on
	 */
	private removeFromThread(email: Email) {
		this.cards[email.id]?.remove();
		delete this.cards[email.id];
		this.threadEmails = this.threadEmails.filter(e => e.id != email.id);
		const newest = this.threadEmails[this.threadEmails.length - 1];
		if (newest) {
			this.activate(newest);
		} else {
			this.clear();
		}
	}

	private clear() {
		this.email = undefined;
		this.threadEmails = [];
		this.cards = {};
		this.content.items.clear();
		for (const button of [this.seenButton, this.labelButton, this.moveButton, this.deleteButton, this.replyButton, this.replyAllButton, this.forwardButton]) {
			button.disabled = true;
		}
		this.editButton.hidden = true;
		this.spamButton.hidden = true;
		this.moreItems.forEach(item => item.remove());
		this.moreItems = [];
		this.movedSeparator.hidden = true;
		this.moreButton.hidden = !this.moved.length;
	}

}

export function addresses(addresses: EmailAddress[] | null, extraItems?: AddressMenu["extraItems"]): FieldValue {
	const list = addresses ?? [];
	if (!list.length) {
		return "";
	}
	// each address opens the menu of the address, like in the old module
	return (dd: Component) => list.forEach((address, i) => {
		if (i) {
			dd.items.add(comp({tagName: "span", text: ", "}));
		}
		dd.items.add(addressLink(address, {text: formatAddress(address), extraItems}));
	});
}

/**
 * A value of {@link fieldList}: text, or a function that fills the element of the value
 */
export type FieldValue = string | ((dd: Component) => void);

/**
 * A message of a thread in {@link EmailDetail}: a line with the sender, the date and the preview, which expands to the
 * headers and the body. The body is loaded when it's expanded for the first time.
 */
class MessageCard extends Component {
	private readonly summary: Component;
	private readonly from: Component;
	private readonly preview: Component;
	private readonly details: Component;
	/** Shows the other headers, after the sender */
	private readonly moreButton: Button;
	private body?: MessageBody;
	private readNotificationBar?: Toolbar;

	/**
	 * Whether to offer to send the read notification that the sender asks for, see {@link offerReadNotification}
	 */
	public mayAnswerReadNotification = false;

	/**
	 * @param email The message
	 * @param mailboxNames The mailboxes it's in, for the details
	 * @param onActivate Called when the user clicks the line of a collapsed or inactive message, to expand it and make it active
	 * @param collapsible A click on the line of the active message collapses it, when the thread has more messages
	 * @param extraItems The items of the module in the menu of an address
	 * @param onAttachmentsDeleted Called with the copy without attachments, see {@link MessageBody.onAttachmentsDeleted}
	 */
	constructor(private readonly email: Email, mailboxNames: string, onActivate: () => void, collapsible: boolean, extraItems?: AddressMenu["extraItems"],
				private readonly onAttachmentsDeleted?: (emailId: EntityID) => void) {
		super();
		this.cls = "email-message";

		this.summary = comp({cls: "email-message-summary"},
			comp({cls: "hbox gap"},
				this.from = comp({cls: "email-message-from", flex: 1, text: formatNames(email.from) || t("Unknown sender")}),
				comp({tagName: "i", cls: "icon email-message-attachment", text: "attach_file", title: t("Attachment"), hidden: !email.hasAttachment}),
				comp({cls: "email-message-date", text: Format.smartDateTime(email.receivedAt), title: Format.dateTime(email.sentAt ?? email.receivedAt)})
			),
			this.preview = comp({cls: "email-message-preview", text: email.preview ?? ""})
		);
		this.summary.el.addEventListener("click", () => {
			// an expanded message that isn't the active one becomes active first, so switching doesn't collapse it
			if (!this.el.classList.contains("expanded") || !this.el.classList.contains("active")) {
				onActivate();
			} else if (collapsible) {
				this.collapse();
			}
		});

		// before the headers, which add it after the sender
		this.moreButton = btn({
			cls: "small email-message-more",
			icon: "more_horiz",
			title: t("Details"),
			handler: () => {
				more.hidden = !more.hidden;
				this.moreButton.title = more.hidden ? t("Details") : t("Hide details");
				this.moreButton.el.classList.toggle("pressed", !more.hidden);
			}
		});
		const from = addresses(email.from, extraItems);
		const headers = fieldList([
			// the more button after the sender, also without one
			[t("From"), (dd: Component) => {
				if (typeof from === "function") {
					from(dd);
				}
				dd.items.add(this.moreButton);
			}],
			[t("To"), addresses(email.to, extraItems)],
			[t("CC"), addresses(email.cc, extraItems)],
			[t("BCC"), addresses(email.bcc, extraItems)]
		]);
		const more = fieldList([
			[t("Reply to"), addresses(email.replyTo, extraItems)],
			[t("Received"), Format.dateTime(email.receivedAt)],
			[t("Size"), Format.fileSize(email.size)],
			[t("Mailboxes"), mailboxNames],
			[t("Keywords"), Object.keys(email.keywords).join(", ")],
			["Message-ID", (email.messageId ?? []).join(" ")],
			["In-Reply-To", (email.inReplyTo ?? []).join(" ")],
			["ID", email.id + " / " + t("Thread") + " " + email.threadId]
		]);
		more.hidden = true;
		this.details = comp({cls: "email-message-details", hidden: true}, headers, more);

		this.items.add(this.summary, this.details);
		this.showKeywords();
	}

	/**
	 * Show the headers and the body, which is loaded the first time
	 */
	public expand() {
		this.el.classList.add("expanded");
		this.details.hidden = false;
		this.preview.hidden = true;
		if (!this.body) {
			// under the headers, above the other headers
			let index = 1;
			for (const details of modules.getExtensions<MessageDetails>(MESSAGE_DETAILS)) {
				try {
					const component = details(this.email);
					if (component) {
						this.details.items.insert(index++, component);
					}
				} catch (e) {
					// a module's failure doesn't stop showing the message
					console.error(e);
				}
			}
			this.body = new MessageBody();
			this.body.onAttachmentsDeleted = this.onAttachmentsDeleted;
			this.items.add(this.body);
			void this.body.load(this.email.id).then(() => this.offerReadNotification());
		}
		this.body.hidden = false;
	}

	/**
	 * A bar above the body when the sender asks for a read notification. It's only sent when the user chooses to, and
	 * the bar doesn't keep the user from reading the message.
	 */
	private offerReadNotification() {
		const to = this.body?.readNotificationTo;
		if (!this.mayAnswerReadNotification || !to?.length || this.email.keywords[READ_NOTIFICATION_KEYWORD] || this.readNotificationBar) {
			return;
		}
		const emailId = this.email.id;
		const bar: Toolbar = this.readNotificationBar = tbar({cls: "email-read-notification"},
			comp({tagName: "i", cls: "icon", text: "mark_email_read"}),
			comp({flex: 1, text: t("{sender} asks for a notification that you read this message.").replace("{sender}", formatAddresses(to))}),
			btn({
				cls: "filled primary",
				text: t("Send notification"),
				handler: async (button) => {
					button.disabled = true;
					try {
						await client.jmap("Email/sendReadNotification", {emailId});
						bar.remove();
						void emailDS.updateFromServer();
					} catch (e: any) {
						button.disabled = false;
						void Window.error(e.description ?? e);
					}
				}
			}),
			btn({
				text: t("Don't send"),
				handler: () => {
					bar.remove();
					// so it isn't asked again, also by other mail programs
					void emailDS.update(emailId, {["keywords/" + READ_NOTIFICATION_KEYWORD]: true}).catch((e: any) => Window.error(e.description ?? e));
				}
			})
		);
		this.items.insert(this.items.indexOf(this.body!), bar);
	}

	/**
	 * Show only the line with the sender, the date and the preview. The body stays loaded.
	 */
	public collapse() {
		this.el.classList.remove("expanded");
		this.details.hidden = true;
		this.preview.hidden = false;
		if (this.body) {
			this.body.hidden = true;
		}
	}

	/**
	 * Print the message with its headers, see {@link MessageBody.printMessage}
	 */
	public printMessage() {
		this.expand();
		const email = this.email;
		const rows: [string, string][] = [
			[t("From"), formatAddresses(email.from)],
			[t("To"), formatAddresses(email.to)],
			[t("CC"), formatAddresses(email.cc)],
			[t("Date"), Format.dateTime(email.sentAt ?? email.receivedAt)]
		];
		const header = "<h2>" + escapeHtml(email.subject || t("No subject")) + "</h2><table>" +
			rows.filter(([, value]) => value)
				.map(([label, value]) => "<tr><th>" + escapeHtml(label) + "</th><td>" + escapeHtml(value) + "</td></tr>").join("") +
			"</table>";
		// characters that aren't allowed in a file name, for saving as PDF
		const title = [Format.dateTime(email.sentAt ?? email.receivedAt), formatNames(email.from), email.subject ?? ""].join(" - ")
			.replace(/:/g, ".").replace(/[/\\?%*|"<>]+/g, "-");
		this.body!.printMessage(header, title);
	}

	/**
	 * Show whether the message is unread, after its keywords changed
	 */
	public showKeywords() {
		this.from.el.classList.toggle("email-unread", !this.email.keywords["$seen"]);
	}
}

/**
 * The keyword of a message that was answered with a read notification, or that the user chose not to answer (RFC 9007)
 */
const READ_NOTIFICATION_KEYWORD = "$mdnsent";

/**
 * The fields that have a value, with the label next to the value
 */
function formatAddresses(list: EmailAddress[] | null | undefined): string {
	return (list ?? []).map(a => formatAddress(a)).join(", ");
}

/**
 * The source of a message: its headers and MIME parts as they're on the mail server
 */
export async function showSource(email: Email): Promise<void> {
	if (email.size > MAX_SOURCE_BYTES) {
		// too large to show: the browser shows a downloaded .eml file as text
		await client.downloadBlobId(email.blobId, (email.subject || "message") + ".eml");
		return;
	}
	const win = new Window();
	win.title = t("Source") + ": " + (email.subject || t("No subject"));
	win.width = 900;
	win.height = 700;
	win.maximizable = true;
	win.resizable = true;
	win.cls = "email-source-window";
	const source = comp({tagName: "pre", cls: "pad scroll email-source", flex: 1});
	win.items.add(source);
	win.show();
	win.mask();
	try {
		const url = await client.getBlobURL(email.blobId);
		try {
			source.text = await (await fetch(url)).text();
		} finally {
			void client.revokeBlobURL(email.blobId);
		}
	} catch (e) {
		void Window.error(e);
	} finally {
		win.unmask();
	}
}

/** Larger messages are downloaded instead of shown, see {@link showSource} */
const MAX_SOURCE_BYTES = 5 * 1024 * 1024;

export function fieldList(rows: [string, FieldValue][]): Component {
	return dl({cls: "horizontal", records: rows.filter(([, value]) => value)});
}
