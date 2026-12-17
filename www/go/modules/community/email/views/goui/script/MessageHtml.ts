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
		'img{max-width:100%;height:auto}.text-part{white-space:pre-wrap}</style>' +
		(style ? '<style>' + style + '</style>' : '') +
		'</head><body>' + html + '</body></html>';
}
