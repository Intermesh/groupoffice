import {EntityID, Format, t, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {Email, emailDS, formatAddress, identityDS, mailboxDS} from "./Index.js";
import {Composer, ComposeOptions} from "./Composer.js";
import {AutoLink, ComposerConfig, composerStart, DraftAttachment, LegacyFile, legacyMessage, FORWARDED_MESSAGE_ID, forwardSubject, replyRecipients, replySubject, threadHeaders} from "./compose.js";
import {editableHtml, escapeHtml, textToEditableHtml} from "./MessageHtml.js";

/**
 * The largest body that is quoted, in bytes, as in the reading pane
 */
const MAX_BODY_BYTES = 2 * 1024 * 1024;

interface EmailBodyPart {
	partId: string,
	blobId: string,
	size: number,
	name: string | null,
	type: string,
	cid: string | null,
	disposition: string | null
}

/**
 * The body of a message as HTML for the editor, with its images, and its attachments
 *
 * @param keepExternal For a draft of the user, see {@see editableHtml()}
 */
async function loadBody(emailId: EntityID, keepExternal: boolean, withAutoLinks = false): Promise<{html: string, attachments: DraftAttachment[], forwardedMessageId?: string, autoLinks?: AutoLink[]}> {
	const response = await client.jmap("Email/get", {
		ids: [emailId],
		// autoLinks reads the whole body again on the server, so only for a draft
		properties: ["htmlBody", "attachments", "bodyValues", FORWARDED_MESSAGE_ID, ...(withAutoLinks ? ["autoLinks"] : [])],
		fetchHTMLBodyValues: true,
		maxBodyValueBytes: MAX_BODY_BYTES
	});
	const email = response.list[0];
	if (!email) {
		return {html: "", attachments: []};
	}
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
		attachments: files
			.filter(f => !used.has(f.blobId))
			.map(f => ({blobId: f.blobId, type: f.type, name: f.name, size: f.size, disposition: "attachment"}))
	};
}

/**
 * Show the images of a message (cid: URLs) in the editor through blob URLs, with their blobs in data attributes so
 * that they become inline parts again, see {@see embedImages()}
 */
async function showImages(html: string, parts: EmailBodyPart[]): Promise<{html: string, used: Set<string>}> {
	const template = document.createElement("template");
	template.innerHTML = html;
	const used = new Set<string>();
	for (const img of Array.from(template.content.querySelectorAll("img"))) {
		const src = img.getAttribute("src") ?? "";
		if (!/^cid:/i.test(src)) {
			// an image from another server, which editableHtml() keeps only in a draft of the user
			continue;
		}
		const cid = src.substring(4);
		const part = parts.find(p => p.cid === cid) ?? parts.find(p => p.partId === cid);
		if (!part || !part.type.startsWith("image/")) {
			img.remove();
			continue;
		}
		used.add(part.blobId);
		img.setAttribute("src", await client.getBlobURL(part.blobId));
		img.dataset.blobId = part.blobId;
		img.dataset.type = part.type;
		if (part.name) {
			img.dataset.name = part.name;
		}
		if (part.cid) {
			img.dataset.cid = part.cid;
		}
	}
	return {html: template.innerHTML, used};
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
	if (!cfg.loaded) {
		composeNew(start);
		return;
	}

	// what the module of the old framework gave, from the "loadUrl" of the config
	const message = legacyMessage(cfg.loaded);
	const {parts, missing} = await legacyFiles(message.files);
	const {html, used} = await showImages(editableHtml(message.html), parts);
	composeNew({
		...start,
		to: message.to.length ? message.to : start.to,
		cc: message.cc.length ? message.cc : start.cc,
		bcc: message.bcc.length ? message.bcc : start.bcc,
		subject: message.subject || start.subject,
		html: html ? "<div>" + html + "</div>" : start.html,
		attachments: [...(start.attachments ?? []), ...parts.filter(p => !used.has(p.blobId)).map(p => ({blobId: p.blobId, type: p.type, name: p.name, size: p.size, disposition: "attachment" as const}))]
	});
	if (missing.length) {
		void Window.error(t("These attachments couldn't be added:") + " " + missing.map(escapeHtml).join(", "));
	}
}

/**
 * The files of a message of the old framework as blobs: its temporary files become blobs, see Email/blobsFromTempFiles
 *
 * @return The blobs, and the names of the files that are gone, like after the temporary folder was cleaned up
 */
async function legacyFiles(files: LegacyFile[]): Promise<{parts: EmailBodyPart[], missing: string[]}> {
	const part = (f: LegacyFile, blobId: string, type: string, size: number): EmailBodyPart =>
		({partId: blobId, blobId, size, name: f.name, type, cid: f.cid ?? null, disposition: f.cid ? "inline" : "attachment"});
	const parts: EmailBodyPart[] = [];
	const missing: string[] = [];
	const temporary = files.filter(f => f.tmpFile);
	const result = temporary.length
		? await client.jmap("Email/blobsFromTempFiles", {files: temporary.map(f => ({tmpFile: f.tmpFile, name: f.name}))})
		: {created: null};
	temporary.forEach((f, i) => {
		const blob = result.created?.[i];
		if (blob) {
			parts.push(part(f, blob.blobId, blob.type || f.type, blob.size));
		} else {
			missing.push(f.name);
		}
	});
	for (const f of files.filter(f => f.blobId)) {
		parts.push(part(f, f.blobId!, f.type, 0));
	}
	return {parts, missing};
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
		original: {emailId: email.id, mailboxId: firstMailbox(email), keyword: "$answered"}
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
		original: {emailId: email.id, mailboxId: firstMailbox(email), keyword: "$forwarded"}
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
		draftId: email.id,
		original
	});
}
