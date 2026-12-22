import {EntityID, Format} from "@intermesh/goui";
import {t} from "./translate.js";
import {client, modules} from "@intermesh/groupoffice-core";
import {Email, emailDS, formatAddress, identityDS, mailboxDS} from "./Index.js";
import {Composer, ComposeOptions} from "./Composer.js";
import {AutoLink, ComposerConfig, composerStart, DraftAttachment, FORWARDED_MESSAGE_ID, forwardSubject, Priority, PRIORITY, priorityOf, READ_NOTIFICATION, replyRecipients, replySubject, threadHeaders} from "./compose.js";
import {editableHtml, escapeHtml, textToEditableHtml} from "./MessageHtml.js";
import {EmailBodyPart, showImages} from "./images.js";
import {MESSAGE_READERS, MessageReader} from "./MessageBody.js";

/**
 * The largest body that is quoted, in bytes, as in the reading pane
 */
const MAX_BODY_BYTES = 2 * 1024 * 1024;

/**
 * A message with its body: htmlBody, textBody, attachments and the values of both bodies
 *
 * A message that a reader of another module reads, like an encrypted one, has the body that the reader gives, see
 * {@link MESSAGE_READERS}. When it can't be read, its body is empty.
 *
 * @param properties More properties of the message
 */
export async function readEmail(emailId: EntityID, properties: string[] = []): Promise<any | undefined> {
	const response = await client.jmap("Email/get", {
		ids: [emailId],
		properties: ["htmlBody", "textBody", "attachments", "bodyValues", ...properties],
		fetchHTMLBodyValues: true,
		fetchTextBodyValues: true,
		maxBodyValueBytes: MAX_BODY_BYTES
	});
	const email = response.list[0];
	if (!email) {
		return undefined;
	}
	const reader = modules.getExtensions<MessageReader>(MESSAGE_READERS).find(r => r.readBody && r.handles(email));
	if (!reader) {
		return email;
	}
	const body = await reader.readBody!(emailId, email);
	// the other properties stay those of the message, like its Message-ID
	return {...email, htmlBody: [], textBody: [], attachments: [], bodyValues: {}, ...(body ?? {})};
}

/**
 * The body of a message as HTML for the editor, with its images, and its attachments
 *
 * The images are shown through blob URLs, with their blobs in data attributes, see {@see showImages()}.
 *
 * @param keepExternal For a draft of the user, see {@see editableHtml()}
 */
export async function loadBody(emailId: EntityID, keepExternal: boolean, withAutoLinks = false): Promise<LoadedBody> {
	// autoLinks reads the whole body again on the server, and the headers the header, so only for a draft
	const email = await readEmail(emailId, [FORWARDED_MESSAGE_ID, ...(withAutoLinks ? ["autoLinks", PRIORITY, READ_NOTIFICATION] : [])]);
	return email ? bodyOf(email, keepExternal) : {html: "", attachments: []};
}

/**
 * The body of a message that {@link readEmail} read, as HTML for the editor, see {@link loadBody}
 */
/**
 * The body of a message for the editor, see {@link loadBody}
 */
export interface LoadedBody {
	html: string,
	attachments: DraftAttachment[],
	forwardedMessageId?: string,
	autoLinks?: AutoLink[],
	/** Of a draft */
	priority?: Priority,
	/** Of a draft: whether it asks for a read notification */
	readNotification?: boolean
}

export async function bodyOf(email: any, keepExternal: boolean): Promise<LoadedBody> {
	const parts: EmailBodyPart[] = email.htmlBody ?? [];
	const files: EmailBodyPart[] = email.attachments ?? [];
	const values: Record<string, {value: string}> = email.bodyValues ?? {};

	const html: string[] = [];
	for (const part of parts) {
		const value = values[part.partId]?.value;
		if (part.type === "text/html" && value !== undefined) {
			html.push(editableHtml(value, keepExternal));
		} else if (part.type.startsWith("text/") && value !== undefined) {
			html.push("<div>" + textToEditableHtml(value) + "</div>");
		} else if (part.type.startsWith("image/")) {
			html.push('<img src="cid:' + escapeHtml(part.cid ?? part.partId) + '">');
		}
	}

	const {html: withImages, used} = await showImages(html.join(""), [...parts, ...files]);
	return {
		html: withImages,
		forwardedMessageId: email[FORWARDED_MESSAGE_ID]?.[0],
		autoLinks: email.autoLinks ?? undefined,
		priority: PRIORITY in email ? priorityOf(email[PRIORITY]) : undefined,
		readNotification: READ_NOTIFICATION in email ? !!email[READ_NOTIFICATION]?.length : undefined,
		attachments: files
			.filter(f => !used.has(f.blobId))
			.map(f => ({blobId: f.blobId, type: f.type, name: f.name, size: f.size, disposition: "attachment"}))
	};
}

/**
 * The addresses of the user in the account of a message
 */
async function ownAddresses(accountId: EntityID): Promise<string[]> {
	const identities = await identityDS.get((await identityDS.query({})).ids);
	return identities.list.filter(i => i.emailAccountId == accountId).map(i => i.email);
}

function firstMailbox(email: Email): EntityID | undefined {
	return Object.keys(email.mailboxIds)[0];
}

export function composeNew(options: ComposeOptions = {}) {
	void new Composer().load(options);
}

/**
 * Write an e-mail that another module starts with go.showComposer(), when the user chose this module for it
 */
export async function composeFromConfig(cfg: ComposerConfig) {
	const start = composerStart(cfg);
	if (start.html && start.inlineBlobIds?.length) {
		// the images of a template: the composer sends them inline, like the images the user adds
		const parts: EmailBodyPart[] = [];
		for (const blobId of start.inlineBlobIds) {
			try {
				const type = (await (await fetch(await client.getBlobURL(blobId))).blob()).type;
				parts.push({partId: blobId, blobId, size: 0, name: null, type, cid: blobId, disposition: "inline"});
			} catch (e) {
				// an image that can't be loaded is left out, see showImages()
			}
		}
		start.html = (await showImages(start.html, parts)).html;
	}
	// a module that brings its own text, like an invoice, has filled its own template
	composeNew({...start, template: start.html ? undefined : true});
}

export async function composeReply(email: Email, all: boolean) {
	const [own, body] = await Promise.all([ownAddresses(email.emailAccountId), loadBody(email.id, false)]);
	const {to, cc} = replyRecipients(email, own, all);
	const sender = email.from?.[0];
	const header = t("On {date}, {name} wrote:")
		.replace("{date}", Format.dateTime(email.sentAt ?? email.receivedAt))
		.replace("{name}", sender ? (sender.name || sender.email) : t("Unknown"));
	void new Composer().load({
		accountId: email.emailAccountId,
		to,
		cc,
		subject: replySubject(email.subject ?? ""),
		quote: "<p>" + escapeHtml(header) + '</p><blockquote type="cite">' + body.html + "</blockquote>",
		...threadHeaders(email),
		original: {emailId: email.id, mailboxId: firstMailbox(email), keyword: "$answered"},
		template: true
	});
}

export async function composeForward(email: Email) {
	const body = await loadBody(email.id, false);
	const rows: [string, string][] = [
		[t("From"), (email.from ?? []).map(formatAddress).join(", ")],
		[t("Date"), Format.dateTime(email.sentAt ?? email.receivedAt)],
		[t("Subject"), email.subject ?? ""],
		[t("To"), (email.to ?? []).map(formatAddress).join(", ")],
		[t("CC"), (email.cc ?? []).map(formatAddress).join(", ")]
	];
	const header = "<p>" + escapeHtml(t("Forwarded message")) + "<br>" +
		rows.filter(([, value]) => value).map(([label, value]) => escapeHtml(label + ": " + value)).join("<br>") + "</p>";
	void new Composer().load({
		accountId: email.emailAccountId,
		subject: forwardSubject(email.subject ?? ""),
		quote: header + body.html,
		attachments: body.attachments,
		forwardedMessageId: email.messageId?.[0] ?? null,
		original: {emailId: email.id, mailboxId: firstMailbox(email), keyword: "$forwarded"},
		template: true
	});
}

/**
 * The message that a draft answers (In-Reply-To) or forwards (X-Forwarded-Message-Id), found by its Message-ID, to
 * mark it when the draft is sent
 */
async function originalMessage(draft: Email, forwardedMessageId?: string): Promise<ComposeOptions["original"]> {
	const inReplyTo = draft.inReplyTo?.[0];
	const messageId = inReplyTo ?? forwardedMessageId;
	if (!messageId) {
		return undefined;
	}
	const keyword = inReplyTo ? "$answered" : "$forwarded";
	const [emails, mailboxes] = await Promise.all([
		emailDS.query({filter: {emailAccountId: draft.emailAccountId, header: ["Message-ID", messageId]}} as any).then(r => emailDS.get(r.ids)),
		mailboxDS.query({filter: {emailAccountId: draft.emailAccountId}} as any).then(r => mailboxDS.get(r.ids))
	]);
	const found = emails.list.filter(e => !e.keywords["$draft"]);
	// a message to yourself is there twice: prefer the one that was received over the sent copy
	const sentId = mailboxes.list.find(m => m.role === "sent")?.id;
	const original = found.find(e => !sentId || !e.mailboxIds[sentId]) ?? found[0];
	return original ? {emailId: original.id, mailboxId: firstMailbox(original), keyword} : undefined;
}

/**
 * Open a draft to change or send it. Saving or sending replaces it.
 */
export async function editDraft(email: Email) {
	const body = await loadBody(email.id, true, true);
	const original = await originalMessage(email, body.forwardedMessageId);
	void new Composer().load({
		accountId: email.emailAccountId,
		fromEmail: email.from?.[0]?.email,
		to: email.to ?? [],
		cc: email.cc ?? [],
		bcc: email.bcc ?? [],
		subject: email.subject ?? "",
		body: body.html,
		attachments: body.attachments,
		inReplyTo: email.inReplyTo,
		references: email.references,
		forwardedMessageId: body.forwardedMessageId ?? null,
		autoLinks: body.autoLinks,
		priority: body.priority,
		readNotification: body.readNotification,
		draftId: email.id,
		original
	});
}
