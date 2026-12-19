import {EntityID} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {loadBody} from "./composeActions.js";
import {htmlToText} from "./MessageHtml.js";
import {EmailBodyPart} from "./images.js";

/**
 * The largest text body that is fetched, in bytes, as in the reading pane
 */
const MAX_BODY_BYTES = 2 * 1024 * 1024;

/**
 * What another module saves of a message, like a note or a task made from it
 */
export interface EmailContent {
	/** The text body, or the text of the HTML body when the message has no text */
	text: string,
	/** The attachments, without the images in the body. Their blobs are routed IDs that the server stores when used. */
	attachments: {blobId: string, name: string | null, type: string, size?: number}[],
	/**
	 * The body as HTML, sanitised like a quoted message, see {@see editableHtml()}: nothing loads from another server.
	 * Its images are stored as blobs of the user, with download URLs, so an item made from it keeps them. Only an action
	 * that uses the HTML calls this, as storing the images uploads them.
	 */
	html: () => Promise<string>
}

/**
 * The body and the attachments of a message, for another module to save it, see {@see EmailContent}
 */
export async function loadContent(emailId: EntityID): Promise<EmailContent> {
	const [body, text] = await Promise.all([loadBody(emailId, false), loadText(emailId)]);
	let html: Promise<string> | undefined;
	return {
		text,
		attachments: body.attachments.map(a => ({blobId: a.blobId, name: a.name, type: a.type, size: a.size})),
		html: () => html ??= storeImages(body.html)
	};
}

async function loadText(emailId: EntityID): Promise<string> {
	const response = await client.jmap("Email/get", {
		ids: [emailId],
		properties: ["textBody", "bodyValues"],
		fetchTextBodyValues: true,
		maxBodyValueBytes: MAX_BODY_BYTES
	});
	const email = response.list[0];
	const parts: EmailBodyPart[] = email?.textBody ?? [];
	const values: Record<string, {value: string}> = email?.bodyValues ?? {};
	const texts: string[] = [];
	for (const part of parts) {
		const value = values[part.partId]?.value;
		if (value === undefined) {
			continue;
		}
		// textBody has the HTML part when there's no text alternative (RFC 8621)
		texts.push(part.type === "text/html" ? htmlToText(value) : value.trim());
	}
	return texts.join("\n\n");
}

/**
 * Store the images of the body, which are parts of the message shown through blob URLs, as blobs of the user, see
 * {@see showImages()}. An item like a note only keeps images whose URL has a stored blob, and a part of a message is
 * only readable by those with access to the account. An image that can't be stored is left out.
 */
async function storeImages(html: string): Promise<string> {
	const template = document.createElement("template");
	template.innerHTML = html;
	for (const img of Array.from(template.content.querySelectorAll("img"))) {
		const partBlobId = img.dataset.blobId;
		if (!partBlobId) {
			continue;
		}
		try {
			const data = await (await fetch(await client.getBlobURL(partBlobId))).blob();
			const uploaded = await client.upload(new File([data], img.dataset.name || "image", {type: img.dataset.type || data.type}));
			img.setAttribute("src", client.downloadUrl(uploaded.id));
		} catch (e) {
			img.remove();
			continue;
		}
		for (const name of img.getAttributeNames()) {
			if (name.startsWith("data-")) {
				img.removeAttribute(name);
			}
		}
	}
	return template.innerHTML;
}
