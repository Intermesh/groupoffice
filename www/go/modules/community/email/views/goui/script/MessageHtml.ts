import DOMPurify from "dompurify";

/**
 * The HTML of a message, for the frame that shows it, see {@see MessageBody}
 *
 * Scripts in a message are stopped twice: DOMPurify removes them, and the frame document starts with a Content
 * Security Policy that allows no scripts at all, also when something gets past DOMPurify.
 */

// Its own instance, so the hooks don't change how the rest of GroupOffice sanitizes
const purify = DOMPurify(window);
purify.addHook("afterSanitizeAttributes", (node) => {
	// "a" in SVG keeps its lower case tag name
	const name = node.nodeName.toUpperCase();
	if (name === "A" || name === "AREA") {
		// open links in a new window, without access to GroupOffice
		node.setAttribute("target", "_blank");
		node.setAttribute("rel", "noopener noreferrer");
	}
});

/**
 * Sanitize the HTML of a message
 *
 * Its style elements are returned separately, so that styles from the head of the message are kept: the frame keeps
 * them away from GroupOffice.
 */
export function sanitizeHtml(html: string): {html: string, style: string} {
	const doc = purify.sanitize(html, {
		WHOLE_DOCUMENT: true,
		RETURN_DOM: true,
		FORBID_TAGS: ["form", "input", "button", "textarea", "select", "base", "meta", "link"]
	});
	const style: string[] = [];
	doc?.querySelectorAll("style").forEach(el => {
		style.push(el.textContent ?? "");
		el.remove();
	});
	return {
		html: doc?.querySelector("body")?.innerHTML ?? "",
		// a style element can't contain its end tag, but its text is put in one again
		style: style.join("\n").replace(/<\/style/gi, "<\\/style")
	};
}

/**
 * The attributes that load something
 */
const URL_ATTRIBUTES = ["src", "srcset", "background", "poster"];

/**
 * The HTML of a message for the editor of the composer, eg. the quote of a reply
 *
 * The editor is part of the page of GroupOffice and has no Content Security Policy, unlike the frame that shows a
 * message. So besides sanitizing, everything that loads from another server is removed, so the sender can't see that
 * the message is answered or forwarded: images, backgrounds and styles with a URL. The styles of the head of the
 * message, and IDs and classes, are left out too: they would apply to GroupOffice. Data attributes are left out
 * because the composer uses them, see {@see embedImages()}.
 * Images of the message itself (cid: URLs) stay, for the composer to show.
 *
 * @param keepExternal Keep what loads from another server, for a draft of the user, eg. a logo in the signature
 */
export function editableHtml(html: string, keepExternal = false): string {
	const template = document.createElement("template");
	template.innerHTML = sanitizeHtml(html).html;
	for (const el of Array.from(template.content.querySelectorAll("*"))) {
		el.removeAttribute("id");
		el.removeAttribute("class");
		// the composer keeps its own data in data attributes, like the blob of an image and the signature. A draft of
		// the user keeps its signature and template, to replace them when the user chooses another identity or template.
		for (const name of el.getAttributeNames()) {
			if (name.startsWith("data-") && !(keepExternal && (name === "data-signature" || name === "data-template"))) {
				el.removeAttribute(name);
			}
		}
		// only a link may point elsewhere: an SVG image or use element loads its href
		if (el.nodeName.toUpperCase() !== "A" && el.nodeName.toUpperCase() !== "AREA") {
			el.removeAttribute("href");
			el.removeAttribute("xlink:href");
		}
		if (keepExternal) {
			continue;
		}
		if (/url\s*\(|@import|expression\s*\(/i.test(el.getAttribute("style") ?? "")) {
			el.removeAttribute("style");
		}
		for (const name of URL_ATTRIBUTES) {
			const value = el.getAttribute(name);
			if (value === null || (name === "src" && /^\s*cid:/i.test(value))) {
				continue;
			}
			if (name === "src" && el.nodeName === "IMG") {
				el.remove();
				break;
			}
			el.removeAttribute(name);
		}
	}
	template.content.querySelectorAll("style").forEach(el => el.remove());
	return template.innerHTML;
}

/**
 * Escape text for HTML, also for an attribute value in double quotes
 */
export function escapeHtml(text: string): string {
	return text.replace(/&/g, "&amp;").replace(/</g, "&lt;").replace(/>/g, "&gt;").replace(/"/g, "&quot;");
}

/**
 * A text part of a message, as HTML. The text is never parsed as HTML.
 */
export function textToHtml(text: string): string {
	return '<div class="text-part">' + escapeHtml(text) + '</div>';
}

/**
 * Text as HTML for the editor of the composer, with its line breaks. The text is never parsed as HTML.
 */
export function textToEditableHtml(text: string): string {
	return escapeHtml(text).replace(/\r?\n/g, "<br>");
}

/**
 * The text of an HTML part, with line breaks for breaks, paragraphs and other blocks, for a message without a text part.
 * The HTML is parsed in a template, which loads and runs nothing.
 */
export function htmlToText(html: string): string {
	const template = document.createElement("template");
	template.innerHTML = html;
	template.content.querySelectorAll("style, script, title, head").forEach(el => el.remove());
	template.content.querySelectorAll("br").forEach(el => el.replaceWith("\n"));
	template.content.querySelectorAll("p, div, li, tr, h1, h2, h3, h4, h5, h6, blockquote, pre, table").forEach(el => el.append("\n"));
	return (template.content.textContent ?? "")
		.replace(/\u00a0/g, " ")
		.replace(/[ \t]+\n/g, "\n")
		.replace(/\n{3,}/g, "\n\n")
		.trim();
}

/**
 * Whether the message loads something from another server, like images and styles. Links aren't loaded, so they
 * don't count.
 */
export function hasExternalContent(html: string, style: string): boolean {
	const external = /(?:src|srcset|background|poster)\s*=\s*["']?\s*(?:https?:)?\/\/|url\(\s*["']?\s*(?:https?:)?\/\/|@import/i;
	return external.test(html) || external.test(style);
}

/**
 * The Content Security Policy of the frame: no scripts, frames, forms or plugins, and no images, styles and fonts from
 * other servers until the user allows them, because they can tell the sender that the message was read.
 */
export function contentSecurityPolicy(allowExternal: boolean): string {
	const external = allowExternal ? " https: http:" : "";
	return "default-src 'none'; script-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'; " +
		"img-src blob: data:" + external + "; media-src blob: data:" + external + "; " +
		"style-src 'unsafe-inline'" + external + "; font-src data:" + external;
}

/**
 * The document of the frame. The Content Security Policy comes first, so it applies to all of the message.
 *
 * @param html Sanitized HTML of the message
 * @param style The styles of the message, from {@see sanitizeHtml()}
 * @param allowExternal Allow images, styles and fonts from other servers
 */
export function frameDocument(html: string, style: string, allowExternal: boolean): string {
	return '<!DOCTYPE html><html><head>' +
		'<meta http-equiv="Content-Security-Policy" content="' + contentSecurityPolicy(allowExternal) + '">' +
		'<meta charset="utf-8"><base target="_blank">' +
		'<style>body{margin:0;padding:16px;font-family:system-ui,sans-serif;font-size:14px;line-height:1.4;color:#000;background:#fff;overflow-wrap:anywhere}' +
		'img{max-width:100%;height:auto}.text-part{white-space:pre-wrap}' +
		// the calendar puts its Accept and Decline links in invitations in .go-hidden: they are for other mail clients,
		// GroupOffice shows its own buttons above the message
		'.go-hidden{display:none!important}</style>' +
		(style ? '<style>' + style + '</style>' : '') +
		'</head><body>' + html + '</body></html>';
}
