import {btn, comp, Component, EntityID, Format, t, tbar} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import DOMPurify from "dompurify";

interface EmailBodyPart {
	partId: string,
	blobId: string,
	size: number,
	name: string | null,
	type: string,
	cid: string | null,
	disposition: string | null
}

interface EmailBodyValue {
	value: string,
	isTruncated: boolean
}

/**
 * The largest body that is fetched, in bytes
 */
const MAX_BODY_BYTES = 2 * 1024 * 1024;

// Its own instance, so the hooks don't change how the rest of GroupOffice sanitizes
const purify = DOMPurify(window);
purify.addHook("afterSanitizeAttributes", (node) => {
	if (node.tagName === "A") {
		// open links in a new window, without access to GroupOffice
		node.setAttribute("target", "_blank");
		node.setAttribute("rel", "noopener noreferrer");
	}
});

/**
 * The body of a message and its attachments
 *
 * The message is shown in an iframe:
 * - the HTML is sanitized with DOMPurify;
 * - a Content Security Policy allows no scripts, frames, forms or plugins, and no images, styles and fonts from
 *   other servers until the user allows them: they can tell the sender that the message was read;
 * - the frame is sandboxed without "allow-scripts".
 * Text parts are escaped, never parsed as HTML.
 */
export class MessageBody extends Component {
	private readonly frame: Component;
	private readonly imagesBar: Component;
	private readonly attachmentList: Component;
	private emailId?: EntityID;
	private messageHtml = "";
	private allowExternal = false;
	private objectUrls: string[] = [];

	constructor() {
		super();
		this.cls = "vbox email-body";

		this.items.add(
			this.imagesBar = tbar({cls: "email-images-bar", hidden: true},
				comp({flex: 1, text: t("Images from other servers are blocked, so the sender can't see that you opened the message.")}),
				btn({
					text: t("Show images"),
					handler: () => {
						this.allowExternal = true;
						this.imagesBar.hidden = true;
						this.showMessage();
					}
				})
			),
			this.frame = comp({
				tagName: "iframe",
				cls: "email-body-frame",
				attr: {
					title: t("Message"),
					sandbox: "allow-same-origin allow-popups allow-popups-to-escape-sandbox"
				}
			}),
			this.attachmentList = comp({cls: "email-attachments"})
		);

		this.on("remove", () => this.releaseObjectUrls());
	}

	private releaseObjectUrls() {
		// the blob URLs of the client are shared and cached, so only ours are revoked
		this.objectUrls.forEach(url => URL.revokeObjectURL(url));
		this.objectUrls = [];
	}

	public async load(emailId: EntityID) {
		this.emailId = emailId;
		this.allowExternal = false;
		this.imagesBar.hidden = true;
		this.releaseObjectUrls();

		const response = await client.jmap("Email/get", {
			ids: [emailId],
			properties: ["htmlBody", "attachments", "bodyValues"],
			fetchHTMLBodyValues: true,
			maxBodyValueBytes: MAX_BODY_BYTES
		});

		// another message was opened in the meantime
		if (this.emailId !== emailId) {
			return;
		}

		const email = response.list[0];
		if (!email || !email.htmlBody) {
			this.messageHtml = this.textToHtml(t("The message isn't on the mail server anymore."));
		} else {
			this.messageHtml = await this.buildHtml(email.htmlBody, email.attachments ?? [], email.bodyValues ?? {});
		}
		this.renderAttachments(email?.attachments ?? []);
		this.showMessage();
	}

	private async buildHtml(parts: EmailBodyPart[], attachments: EmailBodyPart[], values: Record<string, EmailBodyValue>): Promise<string> {
		const html: string[] = [];
		for (const part of parts) {
			const value = values[part.partId];
			if (part.type === "text/html" && value) {
				html.push(purify.sanitize(value.value, {
					WHOLE_DOCUMENT: false,
					FORBID_TAGS: ["form", "input", "button", "textarea", "select", "base", "meta", "link"]
				}) as string);
			} else if (part.type.startsWith("text/") && value) {
				html.push(this.textToHtml(value.value));
			} else if (part.type.startsWith("image/")) {
				// an image between two text parts
				html.push('<img src="cid:' + this.escape(part.partId) + '" data-part-id="' + this.escape(part.partId) + '">');
			}
			if (value?.isTruncated) {
				html.push(this.textToHtml(t("The message is too large to show completely.")));
			}
		}

		return this.replaceCids(html.join(""), [...parts, ...attachments]);
	}

	/**
	 * Point the images of the message (cid: URLs) to the parts, through blob URLs that the frame may load
	 */
	private async replaceCids(html: string, parts: EmailBodyPart[]): Promise<string> {
		const doc = new DOMParser().parseFromString("<body>" + html + "</body>", "text/html");
		const images = Array.from(doc.querySelectorAll("img[src^='cid:'], img[data-part-id]"));
		for (const img of images) {
			const cid = (img.getAttribute("src") ?? "").substring(4);
			const part = parts.find(p => p.partId === img.getAttribute("data-part-id"))
				?? parts.find(p => p.cid === cid);
			if (!part || !part.type.startsWith("image/")) {
				img.removeAttribute("src");
				continue;
			}
			const url = await client.getBlobURL(part.blobId);
			img.setAttribute("src", url);
		}
		return doc.body.innerHTML;
	}

	private escape(text: string): string {
		const div = document.createElement("div");
		div.textContent = text;
		return div.innerHTML.replace(/"/g, "&quot;");
	}

	private textToHtml(text: string): string {
		return '<div class="text-part">' + this.escape(text) + '</div>';
	}

	private hasExternalContent(): boolean {
		return /(?:src|href|background)\s*=\s*["']?\s*(?:https?:)?\/\/|url\(\s*["']?\s*(?:https?:)?\/\//i.test(this.messageHtml);
	}

	private contentSecurityPolicy(): string {
		const external = this.allowExternal ? " https: http:" : "";
		return "default-src 'none'; script-src 'none'; object-src 'none'; frame-src 'none'; base-uri 'none'; form-action 'none'; " +
			"img-src blob: data:" + external + "; media-src blob: data:" + external + "; " +
			"style-src 'unsafe-inline'" + external + "; font-src data:" + external;
	}

	private showMessage() {
		this.imagesBar.hidden = this.allowExternal || !this.hasExternalContent();

		const iframe = this.frame.el as HTMLIFrameElement;
		iframe.onload = () => this.fitFrame(iframe);
		// the CSP comes first, so it applies to all of the message
		iframe.srcdoc = '<!DOCTYPE html><html><head>' +
			'<meta http-equiv="Content-Security-Policy" content="' + this.contentSecurityPolicy() + '">' +
			'<meta charset="utf-8"><base target="_blank">' +
			'<style>body{margin:0;padding:16px;font-family:system-ui,sans-serif;font-size:14px;line-height:1.4;color:#000;background:#fff;overflow-wrap:anywhere}' +
			'img{max-width:100%;height:auto}.text-part{white-space:pre-wrap}</style>' +
			'</head><body>' + this.messageHtml + '</body></html>';
	}

	/**
	 * The frame gets the height of the message, so the panel scrolls the message
	 */
	private fitFrame(iframe: HTMLIFrameElement) {
		const doc = iframe.contentDocument;
		if (!doc || !doc.body) {
			return;
		}
		// the height of the content is only known when it's shown, so it can't come from a stylesheet
		const update = () => {
			iframe.style.height = doc.documentElement.scrollHeight + "px";
		};
		update();
		new ResizeObserver(update).observe(doc.body);
	}

	private renderAttachments(attachments: EmailBodyPart[]) {
		this.attachmentList.items.clear();
		// inline images are shown in the message already
		const files = attachments.filter(a => a.disposition === "attachment" || !a.cid);
		for (const a of files) {
			this.attachmentList.items.add(btn({
				icon: "attach_file",
				text: (a.name || t("Unnamed")) + " (" + Format.fileSize(a.size) + ")",
				handler: () => void client.downloadBlobId(a.blobId, a.name || "attachment")
			}));
		}
	}
}
