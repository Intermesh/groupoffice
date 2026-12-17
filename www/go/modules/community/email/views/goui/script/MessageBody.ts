import {btn, comp, Component, EntityID, Format, t, tbar} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {escapeHtml, frameDocument, hasExternalContent, sanitizeHtml, textToHtml} from "./MessageHtml.js";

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

/**
 * The body of a message and its attachments
 *
 * The message is shown in an iframe, see {@see MessageHtml} for the sanitizer and the Content Security Policy.
 * The frame isn't sandboxed, like in the old e-mail module: Safari runs no event listeners (and observers) of this
 * page on a document sandboxed without "allow-scripts".
 * Text parts are escaped, never parsed as HTML.
 */
export class MessageBody extends Component {
	private readonly frame: Component;
	private readonly imagesBar: Component;
	private readonly attachmentList: Component;
	private emailId?: EntityID;
	private messageHtml = "";
	private messageStyle = "";
	private allowExternal = false;
	/** The parts that the client keeps a blob URL of, for the images in the message */
	private imageBlobIds: string[] = [];
	private resizeObserver?: ResizeObserver;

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
					title: t("Message")
				}
			}),
			this.attachmentList = comp({cls: "email-attachments"})
		);

		this.on("remove", () => {
			this.emailId = undefined;
			this.resizeObserver?.disconnect();
			this.releaseImages();
		});
	}

	private releaseImages() {
		this.imageBlobIds.forEach(blobId => void client.revokeBlobURL(blobId));
		this.imageBlobIds = [];
	}

	/**
	 * Show a message. Until it's loaded the previous message is cleared, so it's never shown under the headers of another.
	 */
	public async load(emailId: EntityID) {
		this.emailId = emailId;
		this.allowExternal = false;
		this.messageHtml = "";
		this.messageStyle = "";
		this.releaseImages();
		this.renderAttachments([]);
		this.showMessage();

		try {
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
			let html: string, style = "";
			if (!email || !email.htmlBody) {
				html = textToHtml(t("The message isn't on the mail server anymore."));
			} else {
				({html, style} = await this.buildHtml(email.htmlBody, email.attachments ?? [], email.bodyValues ?? {}));
			}

			// the images took time as well
			if (this.emailId !== emailId) {
				return;
			}

			this.messageHtml = html;
			this.messageStyle = style;
			this.renderAttachments(email?.attachments ?? []);
		} catch (e) {
			if (this.emailId !== emailId) {
				return;
			}
			console.error(e);
			this.messageHtml = textToHtml(t("The message could not be loaded."));
		}
		this.showMessage();
	}

	private async buildHtml(parts: EmailBodyPart[], attachments: EmailBodyPart[], values: Record<string, EmailBodyValue>): Promise<{html: string, style: string}> {
		const html: string[] = [], style: string[] = [];
		for (const part of parts) {
			const value = values[part.partId];
			if (part.type === "text/html" && value) {
				const sanitized = sanitizeHtml(value.value);
				html.push(sanitized.html);
				style.push(sanitized.style);
			} else if (part.type.startsWith("text/") && value) {
				html.push(textToHtml(value.value));
			} else if (part.type.startsWith("image/")) {
				// an image between two text parts
				html.push('<img src="cid:' + escapeHtml(part.partId) + '" data-part-id="' + escapeHtml(part.partId) + '">');
			}
			if (value?.isTruncated) {
				html.push(textToHtml(t("The message is too large to show completely.")));
			}
		}

		return {
			html: await this.replaceCids(html.join(""), [...parts, ...attachments]),
			style: style.filter(s => s).join("\n")
		};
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
			this.imageBlobIds.push(part.blobId);
			img.setAttribute("src", url);
		}
		return doc.body.innerHTML;
	}

	private showMessage() {
		this.imagesBar.hidden = this.allowExternal || !hasExternalContent(this.messageHtml, this.messageStyle);
		this.resizeObserver?.disconnect();

		const iframe = this.frame.el as HTMLIFrameElement;
		iframe.onload = () => this.fitFrame(iframe);
		iframe.srcdoc = frameDocument(this.messageHtml, this.messageStyle, this.allowExternal);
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
		this.resizeObserver?.disconnect();
		this.resizeObserver = new ResizeObserver(update);
		this.resizeObserver.observe(doc.body);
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
