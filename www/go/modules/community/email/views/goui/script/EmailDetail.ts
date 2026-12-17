import {comp, Component, E, EntityID, Format, h3, t, tbar, Toolbar} from "@intermesh/goui";
import {Email, EmailAddress, emailDS, formatAddress, formatNames, mailboxDS, threadDS} from "./Index.js";

/**
 * What the index knows of a message: the headers, the mailboxes, the keywords and the thread
 *
 * The body isn't there yet: it comes from the IMAP server with Email/get of the body properties, in a later step.
 * Everything of the message is set as text, never as HTML.
 */
export class EmailDetail extends Component {
	public readonly toolbar: Toolbar;
	private readonly content: Component;

	constructor() {
		super();
		this.cls = "vbox email-detail";
		this.width = 500;

		this.items.add(
			this.toolbar = tbar({cls: "border-bottom"}),
			this.content = comp({cls: "pad scroll", flex: 1})
		);
	}

	public async load(id: EntityID) {
		const email = await emailDS.single(id);
		const [mailboxes, thread] = await Promise.all([
			mailboxDS.get(Object.keys(email.mailboxIds)),
			threadDS.single(email.threadId)
		]);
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
			comp({cls: "pad", text: t("The body of the message isn't shown yet.")})
		);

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
