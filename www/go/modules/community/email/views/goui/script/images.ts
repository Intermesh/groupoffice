import {client} from "@intermesh/groupoffice-core";

/**
 * A part of the body of a message, as Email/get returns it in bodyStructure
 */
export interface EmailBodyPart {
	partId: string,
	blobId: string,
	size: number,
	name: string | null,
	type: string,
	cid: string | null,
	disposition: string | null
}

/**
 * Show the images of a message (cid: URLs) in the editor through blob URLs, with their blobs in data attributes so
 * that they become inline parts again, see {@see embedImages()}
 */
export async function showImages(html: string, parts: EmailBodyPart[]): Promise<{html: string, used: Set<string>}> {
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
