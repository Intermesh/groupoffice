import type {EntityID} from "@intermesh/goui";
import type {Email, EmailAddress} from "./Index.js";
import {editableHtml, textToEditableHtml} from "./MessageHtml.js";

/**
 * What the composer sends to the server, without the user interface, so it can be tested on its own
 *
 * A message is created as a draft with Email/set (see DraftBuilder on the server) and sent with EmailSubmission/set
 * in the same request. The composer decides where the copy of a sent message goes, as RFC 8621 expects of a client:
 * see {@see submission()}.
 */

/**
 * The prefixes of a reply in English, German, Dutch and the Scandinavian languages
 */
const REPLY_PREFIX = /^\s*(re|aw|antw|sv)\s*:/i;

/**
 * The prefixes of a forwarded message
 */
const FORWARD_PREFIX = /^\s*(fwd?|wg|doorst|tr)\s*:/i;

/**
 * The most references a reply keeps: the oldest are left out of a long thread
 */
const MAX_REFERENCES = 20;

export interface DraftAttachment {
	blobId: string,
	type: string,
	name: string | null,
	size?: number,
	disposition: "attachment" | "inline",
	/** The Content-ID of an inline image, without brackets */
	cid?: string | null
}

/**
 * An item that a message is linked to when it's sent, like a contact, see the property autoLinks of Email/set
 */
export interface AutoLink {
	/** The name of the entity, like "Contact" */
	entity: string,
	entityId: EntityID
}

export interface Draft {
	from: EmailAddress,
	to: EmailAddress[],
	cc: EmailAddress[],
	bcc: EmailAddress[],
	subject: string,
	/** The HTML of the message, with its images as cid: URLs, see {@see embedImages()} */
	html: string,
	attachments: DraftAttachment[],
	inReplyTo: string[] | null,
	references: string[] | null,
	/** The Message-ID of the message that this one forwards, so a draft of it still knows which */
	forwardedMessageId: string | null,
	autoLinks: AutoLink[]
}

/**
 * The property of Email/get and Email/set create with the message that a forward forwards. Thunderbird writes the
 * header too.
 */
export const FORWARDED_MESSAGE_ID = "header:X-Forwarded-Message-Id:asMessageIds";

export function replySubject(subject: string): string {
	return REPLY_PREFIX.test(subject) ? subject : "Re: " + subject;
}

export function forwardSubject(subject: string): string {
	return FORWARD_PREFIX.test(subject) ? subject : "Fwd: " + subject;
}

function normalize(address: string): string {
	return address.trim().toLowerCase();
}

/**
 * The addresses without the ones in "without" and without doubles
 */
function withoutAddresses(addresses: EmailAddress[], without: Set<string>): EmailAddress[] {
	const result: EmailAddress[] = [];
	for (const address of addresses) {
		const key = normalize(address.email);
		if (!without.has(key)) {
			without.add(key);
			result.push(address);
		}
	}
	return result;
}

/**
 * The recipients of a reply
 *
 * A reply goes to the Reply-To addresses, or else to the sender. Reply all also goes to the other recipients, in CC.
 * The addresses of the user (of all identities of the account) are left out, and a reply to a message that the user
 * sent goes to its recipients again.
 *
 * @param own The addresses of the user
 */
export function replyRecipients(email: Pick<Email, "from" | "to" | "cc" | "replyTo">, own: string[], all: boolean): {to: EmailAddress[], cc: EmailAddress[]} {
	const ownSet = new Set(own.map(normalize));
	let to = email.replyTo?.length ? email.replyTo : (email.from ?? []);
	const fromSelf = to.length > 0 && to.every(a => ownSet.has(normalize(a.email)));
	if (fromSelf) {
		to = email.to ?? [];
	}

	const seen = new Set(ownSet);
	const toResult = withoutAddresses(to, seen);
	if (!all) {
		return {to: toResult, cc: []};
	}
	const others = fromSelf ? (email.cc ?? []) : [...(email.to ?? []), ...(email.cc ?? [])];
	return {to: toResult, cc: withoutAddresses(others, seen)};
}

/**
 * In-Reply-To and References of a reply (RFC 5322 section 3.6.4)
 */
export function threadHeaders(email: Pick<Email, "messageId" | "inReplyTo" | "references">): {inReplyTo: string[] | null, references: string[] | null} {
	const messageId = email.messageId?.[0];
	if (!messageId) {
		return {inReplyTo: null, references: null};
	}
	const parents = email.references?.length ? email.references : (email.inReplyTo ?? []);
	const references = [...parents.filter(id => id !== messageId), messageId];
	return {inReplyTo: [messageId], references: references.slice(-MAX_REFERENCES)};
}

/**
 * The images in the HTML of the composer as cid: URLs with their parts
 *
 * The editor shows an image through a blob URL and keeps its blob in data attributes: data-blob-id, data-type and
 * optionally data-cid and data-name. The message gets "cid:" URLs, and the images become inline parts. An image
 * without a blob, like a pasted blob: or data: URL that wasn't uploaded, is left out: its URL means nothing to the
 * recipient.
 */
export function embedImages(html: string): {html: string, inline: DraftAttachment[]} {
	const template = document.createElement("template");
	template.innerHTML = html;
	const inline: DraftAttachment[] = [];
	const byBlob: Record<string, string> = {};
	let n = 0;
	for (const img of Array.from(template.content.querySelectorAll("img"))) {
		const blobId = img.dataset.blobId;
		if (!blobId) {
			const src = img.getAttribute("src") ?? "";
			if (src.startsWith("blob:") || src.startsWith("data:") || src.startsWith("cid:")) {
				img.remove();
			}
			continue;
		}
		let cid = byBlob[blobId];
		if (!cid) {
			cid = img.dataset.cid || "image" + (++n) + "." + Date.now() + "@groupoffice";
			byBlob[blobId] = cid;
			inline.push({
				blobId,
				type: img.dataset.type || "image/png",
				name: img.dataset.name || null,
				disposition: "inline",
				cid
			});
		}
		img.setAttribute("src", "cid:" + cid);
		for (const attribute of ["blobId", "type", "cid", "name"]) {
			delete img.dataset[attribute];
		}
	}
	return {html: template.innerHTML, inline};
}

/**
 * The properties of Email/set create for a draft
 *
 * @param mailboxId The mailbox to create it in, normally the drafts mailbox
 */
export function draftProperties(draft: Draft, mailboxId: EntityID, sentAt: Date = new Date()): Record<string, any> {
	const {html, inline} = embedImages(draft.html);
	const properties: Record<string, any> = {
		mailboxIds: {[mailboxId]: true},
		keywords: {"$draft": true, "$seen": true},
		from: [draft.from],
		subject: draft.subject,
		sentAt: sentAt.toISOString(),
		htmlBody: [{partId: "html", type: "text/html"}],
		bodyValues: {html: {value: html}},
		attachments: [...draft.attachments, ...inline].map(a => {
			const part: Record<string, any> = {blobId: a.blobId, type: a.type, name: a.name, disposition: a.disposition};
			if (a.disposition === "inline" && a.cid) {
				part.cid = a.cid;
			}
			return part;
		})
	};
	for (const field of ["to", "cc", "bcc"] as const) {
		if (draft[field].length) {
			properties[field] = draft[field];
		}
	}
	if (draft.inReplyTo?.length) {
		properties.inReplyTo = draft.inReplyTo;
	}
	if (draft.references?.length) {
		properties.references = draft.references;
	}
	if (draft.forwardedMessageId) {
		properties[FORWARDED_MESSAGE_ID] = [draft.forwardedMessageId];
	}
	// always, so that the server removes the links that the user removed
	properties.autoLinks = draft.autoLinks;
	return properties;
}

/**
 * Where the copy of a sent message goes, from the settings of the account as in the old e-mail module
 *
 * @param sentMailboxId The mailbox with the role "sent"
 * @param replyMailboxId The mailbox of the message that this one replies to
 * @return The mailbox, or null when no copy is kept: with saveSent off, eg. for Gmail, which keeps one itself
 */
export function sentCopyMailbox(account: {saveSent: boolean, ignoreSentFolder: boolean}, sentMailboxId?: EntityID, replyMailboxId?: EntityID): EntityID | null {
	if (!account.saveSent) {
		return null;
	}
	if (account.ignoreSentFolder && replyMailboxId) {
		return replyMailboxId;
	}
	return sentMailboxId ?? null;
}

/**
 * The arguments of EmailSubmission/set that send the draft created as "#draft" in the same request
 *
 * On success the draft becomes the sent copy: it moves to the sent copy mailbox and loses $draft. Without a sent copy
 * it's deleted.
 *
 * @param draftMailboxId The mailbox the draft is created in
 * @param copyMailboxId From {@see sentCopyMailbox()}
 */
export function submissionArguments(identityId: EntityID, draftMailboxId: EntityID, copyMailboxId: EntityID | null): Record<string, any> {
	const args: Record<string, any> = {
		create: {send: {identityId, emailId: "#draft"}}
	};
	if (copyMailboxId === null) {
		args.onSuccessDestroyEmail = ["#send"];
	} else {
		args.onSuccessUpdateEmail = {"#send": sentCopyPatch(draftMailboxId, copyMailboxId)};
	}
	return args;
}

/**
 * The Email/set update that turns the sent draft into the sent copy
 */
export function sentCopyPatch(draftMailboxId: EntityID, copyMailboxId: EntityID): Record<string, any> {
	const patch: Record<string, any> = {"keywords/$draft": null};
	if (copyMailboxId != draftMailboxId) {
		patch["mailboxIds/" + draftMailboxId] = null;
		patch["mailboxIds/" + copyMailboxId] = true;
	}
	return patch;
}

/**
 * The configuration of go.showComposer() that other modules pass, from before this module
 */
export interface ComposerConfig {
	/** Addresses as a string, like 'Name <a@example.com>, b@example.com', or a list */
	to?: string | string[],
	/** The name of a single address in to */
	name?: string,
	cc?: string | string[],
	bcc?: string | string[],
	subject?: string,
	/** Plain text */
	body?: string,
	/** The form of the old composer, with the body in HTML */
	values?: {to?: string, cc?: string, bcc?: string, subject?: string, body?: string},
	/** The account of the old e-mail module, which is the same */
	account_id?: number | string,
	/** The item that the message is written from, like a contact, which it's linked to */
	entity?: string,
	entityId?: EntityID | number,
	/**
	 * Files to attach that the module made, like an export: blobs as core gives them, with "id", or with "blobId"
	 */
	blobs?: {id?: string, blobId?: string, name?: string, type?: string, size?: number}[],
	/**
	 * What the "loadUrl" of the config gave: go.showComposer() loads it from the module of the old framework, see
	 * {@see legacyMessage()}
	 */
	loaded?: LegacyMessage
}

/**
 * What the composer starts with, from a {@see ComposerConfig}
 */
export interface ComposerStart {
	accountId?: EntityID,
	to: EmailAddress[],
	cc: EmailAddress[],
	bcc: EmailAddress[],
	subject: string,
	/** HTML for above the signature */
	html?: string,
	autoLinks?: AutoLink[],
	attachments?: DraftAttachment[]
}

/**
 * The addresses in a header like value: 'Name <a@example.com>, "Last, First" <b@example.com>; c@example.com'. What
 * isn't an address is left out.
 */
export function parseAddressList(input: string | string[] | null | undefined): EmailAddress[] {
	const parts = Array.isArray(input) ? input : splitAddresses(input ?? "");
	const addresses: EmailAddress[] = [];
	for (const part of parts) {
		const text = String(part).trim();
		const angle = /^(.*)<([^<>\s]+)>\s*$/.exec(text);
		const email = (angle ? angle[2] : text).trim();
		if (!/^[^\s@<>",;]+@[^\s@<>",;]+\.[^\s@<>",;]+$/.test(email)) {
			continue;
		}
		const name = angle ? angle[1].trim().replace(/^"(.*)"$/, "$1").replace(/\\(.)/g, "$1").trim() : "";
		addresses.push({name: name || null, email});
	}
	return addresses;
}

/**
 * Split a list of addresses on commas and semicolons outside quotes and angle brackets
 */
function splitAddresses(input: string): string[] {
	const parts: string[] = [];
	let current = "", quoted = false, angle = false;
	for (let i = 0; i < input.length; i++) {
		const c = input[i];
		if (c === "\\" && quoted && i + 1 < input.length) {
			current += c + input[++i];
			continue;
		}
		if (c === '"' && !angle) {
			quoted = !quoted;
		} else if (c === "<" && !quoted) {
			angle = true;
		} else if (c === ">" && !quoted) {
			angle = false;
		} else if ((c === "," || c === ";") && !quoted && !angle) {
			parts.push(current);
			current = "";
			continue;
		}
		current += c;
	}
	parts.push(current);
	return parts.filter(p => p.trim() !== "");
}

/**
 * What the composer starts with when another module starts an e-mail through go.showComposer()
 *
 * The body comes from anywhere, like a mailto link that someone sent, and the editor is part of the page: text is
 * escaped and HTML sanitised like a quoted message, see {@see editableHtml()}.
 */
export function composerStart(cfg: ComposerConfig): ComposerStart {
	const values = cfg.values;
	const to = parseAddressList(values?.to ?? cfg.to);
	if (!values && cfg.name && to.length === 1 && !to[0].name) {
		to[0].name = cfg.name;
	}
	const start: ComposerStart = {
		to,
		cc: parseAddressList(values?.cc ?? cfg.cc),
		bcc: parseAddressList(values?.bcc ?? cfg.bcc),
		subject: String(values?.subject ?? cfg.subject ?? "")
	};
	const body = values ? (values.body ? editableHtml(String(values.body)) : "") : (cfg.body ? textToEditableHtml(String(cfg.body)) : "");
	if (body) {
		start.html = "<div>" + body + "</div>";
	}
	if (cfg.account_id) {
		start.accountId = String(cfg.account_id);
	}
	if (typeof cfg.entity === "string" && cfg.entity && (typeof cfg.entityId === "string" || typeof cfg.entityId === "number") && cfg.entityId !== "") {
		start.autoLinks = [{entity: cfg.entity, entityId: String(cfg.entityId)}];
	}
	const attachments: DraftAttachment[] = [];
	for (const b of Array.isArray(cfg.blobs) ? cfg.blobs : []) {
		const blobId = typeof b?.blobId === "string" ? b.blobId : typeof b?.id === "string" ? b.id : "";
		if (!blobId) {
			continue;
		}
		attachments.push({
			blobId,
			type: typeof b.type === "string" && b.type ? b.type : "application/octet-stream",
			name: typeof b.name === "string" && b.name ? b.name : null,
			size: typeof b.size === "number" ? b.size : undefined,
			disposition: "attachment"
		});
	}
	if (attachments.length) {
		start.attachments = attachments;
	}
	return start;
}

/**
 * An attachment in what a module of the old framework gives the old composer
 */
export interface LegacyAttachment {
	name?: string,
	mime?: string,
	/** A temporary file, relative to the temporary folder */
	tmp_file?: string | false | null,
	blobId?: string | null,
	content_id?: string | null,
	/** Where an inline image is in htmlbody */
	url?: string
}

/**
 * The message that a module of the old framework gives the old composer, from its "loadUrl"
 */
export interface LegacyMessage {
	to?: string,
	cc?: string,
	bcc?: string,
	subject?: string,
	htmlbody?: string,
	attachments?: LegacyAttachment[],
	inlineAttachments?: LegacyAttachment[]
}

/**
 * A file of a {@see LegacyMessage}, a blob or a temporary file that Email/blobsFromTempFiles makes a blob
 */
export interface LegacyFile {
	name: string,
	type: string,
	blobId?: string,
	tmpFile?: string,
	/** The Content-ID of an inline image, as it is in the HTML */
	cid?: string
}

/**
 * The recipients, subject, HTML and files of a {@see LegacyMessage}
 *
 * The old framework put the URLs of its inline images in the HTML; they get their cid: again, for the composer to show
 * them like the images of a quoted message. The HTML isn't sanitised here.
 */
export function legacyMessage(data: LegacyMessage): {to: EmailAddress[], cc: EmailAddress[], bcc: EmailAddress[], subject: string, html: string, files: LegacyFile[]} {
	let html = typeof data.htmlbody === "string" ? data.htmlbody : "";
	const files: LegacyFile[] = [];
	const add = (a: LegacyAttachment, cid?: string) => {
		const name = typeof a.name === "string" && a.name ? a.name : "attachment";
		const type = typeof a.mime === "string" && a.mime ? a.mime : "application/octet-stream";
		if (typeof a.blobId === "string" && a.blobId) {
			files.push({name, type, blobId: a.blobId, cid});
		} else if (typeof a.tmp_file === "string" && a.tmp_file) {
			files.push({name, type, tmpFile: a.tmp_file, cid});
		}
	};
	for (const a of data.attachments ?? []) {
		add(a);
	}
	for (const a of data.inlineAttachments ?? []) {
		if (typeof a.content_id !== "string" || !a.content_id || typeof a.url !== "string" || !a.url) {
			add(a);
			continue;
		}
		html = html.split(a.url).join("cid:" + a.content_id);
		add(a, a.content_id);
	}
	return {
		to: parseAddressList(data.to),
		cc: parseAddressList(data.cc),
		bcc: parseAddressList(data.bcc),
		subject: typeof data.subject === "string" ? data.subject : "",
		html,
		files
	};
}

