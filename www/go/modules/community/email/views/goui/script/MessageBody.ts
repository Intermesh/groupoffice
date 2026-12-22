import {browser, Button, btn, comp, Component, EntityID, QuoteStripper, tbar} from "@intermesh/goui";
import {t} from "./translate.js";
import {client, modules, parseMailto, sharedAddressMenu} from "@intermesh/groupoffice-core";
import type {EmailAddress} from "./Index.js";
import {allAttachmentsButton, attachmentItem} from "./attachments.js";
import {escapeHtml, frameDocument, hasExternalContent, sanitizeHtml, textToHtml} from "./MessageHtml.js";

/**
 * The header in which a sender asks for a read notification (RFC 8098)
 */
const READ_NOTIFICATION_HEADER = "header:Disposition-Notification-To:asAddresses";

export interface EmailBodyPart {
	partId: string,
	blobId: string,
	size: number,
	name: string | null,
	type: string,
	cid: string | null,
	disposition: string | null
}

export interface EmailBodyValue {
	value: string,
	isTruncated: boolean
}

/**
 * The body properties of an Email
 */
export interface BodyOf {
	/** The Message-IDs it replies to: the quote of a reply is hidden */
	inReplyTo?: string[] | null,
	htmlBody?: EmailBodyPart[] | null,
	attachments?: EmailBodyPart[] | null,
	bodyValues?: Record<string, EmailBodyValue>
	/** Where the sender asks to send a read notification to, see {@link MessageBody.readNotificationTo} */
	"header:Disposition-Notification-To:asAddresses"?: EmailAddress[] | null
}

/**
 * An Email of Email/parse, as {@link MessageBody.loadParsed} asks for it
 */
export interface ParsedEmail extends BodyOf {
	subject: string,
	from: EmailAddress[] | null,
	to: EmailAddress[] | null,
	cc: EmailAddress[] | null,
	sentAt: string | null
}

/**
 * The largest body that is fetched, in bytes
 */
export const MAX_BODY_BYTES = 2 * 1024 * 1024;

/**
 * The extension point of reading messages that need more than Email/get, like signed or encrypted messages: another
 * module adds a reader with `modules.register({..., extensions: {[MESSAGE_READERS]: [reader]}})`. The first reader
 * that handles a message reads it.
 */
export const MESSAGE_READERS = "community/email/messageReaders";

/**
 * A reader of the {@link MESSAGE_READERS} extension point
 */
export interface MessageReader {
	/**
	 * Whether it reads the message
	 *
	 * @param email The body of the message as Email/get gives it: htmlBody, attachments and bodyValues
	 */
	handles(email: BodyOf): boolean

	/**
	 * Read the message
	 *
	 * @param reload Shows the message again, like after the user entered a password
	 * @param email The body as Email/get gives it
	 * @return The body to show instead, with the properties of {@link BodyOf}, and a component to show above it, like
	 *   the state of a signature. Without email nothing of the message is shown.
	 */
	read(emailId: EntityID, reload: () => void, email: BodyOf): Promise<{email?: BodyOf, banner?: Component}>

	/**
	 * The body to quote, forward or save, like in a reply. It may ask the user for what it needs, like a password.
	 *
	 * @param email The body as Email/get gives it, with textBody too
	 * @return The body with the properties of {@link BodyOf} and textBody, or undefined when it can't be read
	 */
	readBody?(emailId: EntityID, email: BodyOf): Promise<BodyOf | undefined>

	/**
	 * Read a message in a blob, like a linked e-mail, as Email/parse gives it. Without this method the message is shown
	 * as it is.
	 *
	 * @param reload Shows the message again, like after the user entered a password
	 * @return As {@link read}
	 */
	readParsed?(blobId: string, reload: () => void, email: BodyOf): Promise<{email?: BodyOf, banner?: Component}>
}

/**
 * The extension point of the calendar invitations in messages: a module shows the invitation, cancellation or reply of
 * a message with `modules.register({..., extensions: {[MESSAGE_INVITATIONS]: [(itip) => element]}})`. The e-mail module
 * calls Email/invitation for a message with an iCalendar attachment, which processes it for the user, and only when a
 * module is registered here. The element is shown above the message.
 */
export const MESSAGE_INVITATIONS = "community/email/messageInvitations";

/**
 * @param itip The invitation as Email/invitation returns it: method, event, feedback and recurrenceId
 */
export type MessageInvitation = (itip: any) => Promise<HTMLElement | undefined>;

/**
 * Whether a part is an iCalendar file, like an invitation
 */
export function isICalendar(part: EmailBodyPart): boolean {
	return part.type.toLowerCase() === "text/calendar" || !!part.name?.toLowerCase().endsWith(".ics");
}

/**
 * The body of a message and its attachments
 *
 * The message is shown in an iframe, see {@see MessageHtml} for the sanitizer and the Content Security Policy.
 * The frame isn't sandboxed, like in the old e-mail module: Safari runs no event listeners (and observers) of this
 * page on a document sandboxed without "allow-scripts".
 * Text parts are escaped, never parsed as HTML.
 */
/** The headers above a printed message */
const PRINT_STYLE = ".email-print-header{margin-bottom:16px;padding-bottom:8px;border-bottom:1px solid #999}" +
	".email-print-header h2{margin:0 0 8px;font-size:18px}.email-print-header table{border-collapse:collapse}" +
	".email-print-header th{text-align:left;padding:0 16px 0 0;vertical-align:top;font-weight:normal;color:#555}";

export class MessageBody extends Component {
	private readonly frame: Component;
	private readonly imagesBar: Component;
	/** What a {@link MessageReader} shows above the message */
	private readonly banner: Component;
	/** The calendar invitation of the message, see {@link MESSAGE_INVITATIONS} */
	private readonly invitationBar: Component;
	private readonly attachmentList: Component;
	/** Shows the quote of a reply, which is hidden */
	private readonly quoteButton: Button;
	/** Hide the quote: the message is a reply, so the quote is the message it replies to */
	private hideQuote = false;
	/** What is shown: the e-mail ID or the blob ID of a parsed message, to ignore what an earlier load returns */
	private loading?: string;
	private messageHtml = "";
	private messageStyle = "";
	private allowExternal = false;
	/** The parts that the client keeps a blob URL of, for the images in the message */
	private imageBlobIds: string[] = [];
	private resizeObserver?: ResizeObserver;
	/** The stored message that is shown, when its attachments may be deleted: not one that a reader showed */
	private storedEmailId?: EntityID;

	/**
	 * Called after the attachments of the message were deleted, with the ID of the copy that replaced it. Without it
	 * the attachments can't be deleted: set it when the user may add and remove messages in the mailboxes.
	 */
	public onAttachmentsDeleted?: (emailId: EntityID) => void;

	/**
	 * The addresses that the sender of the stored message asks to send a read notification to, after {@link load}
	 */
	public readNotificationTo?: EmailAddress[];

	constructor() {
		super();
		this.cls = "vbox email-body";

		this.items.add(
			this.banner = comp({cls: "email-reader-banner", hidden: true}),
			this.invitationBar = comp({cls: "email-invitation", hidden: true}),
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
			this.quoteButton = btn({
				cls: "small email-quote-button",
				icon: "more_horiz",
				text: t("Show more..."),
				title: t("Show quoted text"),
				hidden: true,
				handler: () => {
					this.hideQuote = false;
					this.showMessage();
				}
			}),
			this.attachmentList = comp({cls: "email-attachments"})
		);

		this.on("remove", () => {
			this.loading = undefined;
			this.resizeObserver?.disconnect();
			this.releaseImages();
		});
	}

	/**
	 * Let the calendar show the invitation of a stored message, see {@link MESSAGE_INVITATIONS}
	 */
	private async showInvitation(key: string, emailId: EntityID) {
		const extensions = modules.getExtensions<MessageInvitation>(MESSAGE_INVITATIONS);
		if (!extensions.length) {
			return;
		}
		try {
			const {itip} = await client.jmap("Email/invitation", {emailId});
			if (!itip || this.loading !== key) {
				return;
			}
			for (const extension of extensions) {
				const element = await extension(itip);
				if (element && this.loading === key) {
					this.invitationBar.el.append(element);
					this.invitationBar.hidden = false;
				}
			}
		} catch (e) {
			// the message is shown without it
			console.error(e);
		}
	}

	private releaseImages() {
		this.imageBlobIds.forEach(blobId => void client.revokeBlobURL(blobId));
		this.imageBlobIds = [];
	}

	/**
	 * Show a message. Until it's loaded the previous message is cleared, so it's never shown under the headers of another.
	 */
	public load(emailId: EntityID) {
		this.storedEmailId = emailId;
		return this.loadWith("email-" + emailId, t("The message isn't on the mail server anymore."), async () => {
			const response = await client.jmap("Email/get", {
				ids: [emailId],
				properties: ["inReplyTo", "htmlBody", "attachments", "bodyValues", READ_NOTIFICATION_HEADER],
				fetchHTMLBodyValues: true,
				maxBodyValueBytes: MAX_BODY_BYTES
			});
			const email: BodyOf | undefined = response.list[0];
			if (this.loading === "email-" + emailId) {
				this.readNotificationTo = email?.[READ_NOTIFICATION_HEADER] ?? undefined;
			}
			// a forward isn't a reply: what the stripper sees as its quote is the forwarded message
			if (this.loading === "email-" + emailId) {
				this.hideQuote = !!email?.inReplyTo?.length;
			}
			return email ? this.read(emailId, email) : email;
		});
	}

	/**
	 * Let the reader of the message read it, see {@link MESSAGE_READERS}
	 */
	private async read(emailId: EntityID, email: BodyOf): Promise<BodyOf> {
		const reader = modules.getExtensions<MessageReader>(MESSAGE_READERS).find(r => r.handles(email));
		if (!reader) {
			return email;
		}
		// the attachments that a reader gives, like those of a decrypted message, aren't in the stored message
		this.storedEmailId = undefined;
		const key = this.loading;
		return this.showRead(await reader.read(emailId, () => void this.load(emailId), email), key);
	}

	/**
	 * Show the banner of a reader, and the body that it read
	 */
	private showRead(result: {email?: BodyOf, banner?: Component}, key: string | undefined): BodyOf {
		if (this.loading === key && result.banner) {
			this.banner.items.add(result.banner);
			this.banner.hidden = false;
		}
		return result.email ?? {htmlBody: [], attachments: [], bodyValues: {}};
	}

	/**
	 * Show a message in a blob, like a linked e-mail, through Email/parse
	 *
	 * @return The parsed Email with its subject, from, to, cc and sentAt, undefined when it can't be read
	 */
	public loadParsed(blobId: string): Promise<ParsedEmail | undefined> {
		this.storedEmailId = undefined;
		return this.loadWith("blob-" + blobId, t("The message could not be loaded."), async () => {
			const response = await client.jmap("Email/parse", {
				blobIds: [blobId],
				properties: ["subject", "from", "to", "cc", "sentAt", "htmlBody", "attachments", "bodyValues"],
				fetchHTMLBodyValues: true,
				maxBodyValueBytes: MAX_BODY_BYTES
			});
			const email: ParsedEmail | undefined = response.parsed[blobId];
			if (!email) {
				return email;
			}
			const reader = modules.getExtensions<MessageReader>(MESSAGE_READERS).find(r => r.readParsed && r.handles(email));
			if (!reader) {
				return email;
			}
			const key = this.loading;
			return {...email, ...this.showRead(await reader.readParsed!(blobId, () => void this.loadParsed(blobId), email), key)};
		});
	}

	/**
	 * @param missing The text when there's no such message
	 */
	private async loadWith<T extends BodyOf>(key: string, missing: string, fetch: () => Promise<T | undefined>): Promise<T | undefined> {
		this.loading = key;
		this.readNotificationTo = undefined;
		this.banner.items.clear();
		this.banner.hidden = true;
		this.invitationBar.el.replaceChildren();
		this.invitationBar.hidden = true;
		this.allowExternal = false;
		this.hideQuote = false;
		this.messageHtml = "";
		this.messageStyle = "";
		this.releaseImages();
		this.renderAttachments([]);
		this.showMessage();

		let email: T | undefined;
		try {
			email = await fetch();

			// another message was opened in the meantime
			if (this.loading !== key) {
				return email;
			}

			let html: string, style = "";
			if (!email || !email.htmlBody) {
				html = textToHtml(missing);
			} else {
				({html, style} = await this.buildHtml(email.htmlBody, email.attachments ?? [], email.bodyValues ?? {}));
			}

			// the images took time as well
			if (this.loading !== key) {
				return email;
			}

			this.messageHtml = html;
			this.messageStyle = style;
			if (this.storedEmailId !== undefined && email?.attachments?.some(isICalendar)) {
				void this.showInvitation(key, this.storedEmailId);
			}
			this.renderAttachments(email?.attachments ?? []);
		} catch (e) {
			if (this.loading !== key) {
				return undefined;
			}
			console.error(e);
			email = undefined;
			this.messageHtml = textToHtml(t("The message could not be loaded."));
		}
		this.showMessage();
		return email;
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
		iframe.onload = () => {
			this.fitFrame(iframe);
			iframe.contentDocument?.addEventListener("click", e => this.onLinkClick(e, iframe));
		};
		iframe.srcdoc = frameDocument(this.visibleHtml(), this.messageStyle, this.allowExternal);
	}

	/**
	 * Print the message with the headers above it, the quote included. The message is printed from a frame with the same
	 * Content Security Policy as the one it's shown in, so nothing in it runs.
	 *
	 * @param headerHtml Escaped HTML of the headers
	 * @param title The title of the document, which browsers use as the name of a PDF
	 */
	public printMessage(headerHtml: string, title: string) {
		// a browser that doesn't tell when printing ended leaves it
		document.querySelectorAll(".email-print-frame").forEach(f => f.remove());
		const frame = document.createElement("iframe");
		frame.className = "email-print-frame";
		frame.onload = () => {
			const win = frame.contentWindow!, doc = frame.contentDocument!;
			const oldTitle = document.title;
			const done = () => {
				document.title = oldTitle;
				frame.remove();
			};
			// the images are blob URLs, loaded quickly, but print only when they're there. Firefox waits itself, and
			// the promises didn't resolve there in the old module.
			void Promise.all(browser.isFirefox() ? [] : Array.from(doc.images).filter(img => !img.complete).map(img => new Promise(resolve => {
				img.addEventListener("load", resolve);
				img.addEventListener("error", resolve);
			}))).then(() => {
				document.title = title;
				win.addEventListener("afterprint", done, {once: true});
				win.focus();
				// like Component.print()
				browser.isSafari() ? doc.execCommand("print") : win.print();
			});
		};
		frame.srcdoc = frameDocument('<div class="email-print-header">' + headerHtml + '</div>' + this.messageHtml,
			this.messageStyle + PRINT_STYLE, this.allowExternal);
		document.body.append(frame);
	}

	/**
	 * The message without the quote of a reply, until the user shows it with the button under the message
	 */
	private visibleHtml(): string {
		const stripper = this.hideQuote ? new QuoteStripper(this.messageHtml) : undefined;
		const hasQuote = !!stripper?.getQuote();
		this.quoteButton.hidden = !hasQuote;
		return hasQuote ? stripper!.getBodyWithoutQuote() : this.messageHtml;
	}

	/**
	 * A mailto link opens the menu of the address, like in the old module, of which Compose writes with the program
	 * that the user chose, see go.showComposer(). Other links open in a new window, see {@see sanitizeHtml()}.
	 */
	private onLinkClick(e: MouseEvent, iframe: HTMLIFrameElement) {
		const link = (e.target as Element | null)?.closest?.("a, area");
		const fields = link ? parseMailto(link.getAttribute("href") ?? "") : undefined;
		if (!fields) {
			return;
		}
		e.preventDefault();
		const email = fields.to.split(",")[0].trim();
		// text from the sender: the composer escapes it
		if (!email) {
			go.showComposer(fields);
			return;
		}
		// the position in the frame, on the page
		const frame = iframe.getBoundingClientRect();
		sharedAddressMenu().extraItems = undefined;
		sharedAddressMenu().showForAddress({x: frame.left + e.clientX + window.scrollX, y: frame.top + e.clientY + window.scrollY},
			{email}, fields);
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
			this.attachmentList.items.add(attachmentItem(a, files));
		}
		if (files.length) {
			this.attachmentList.items.add(allAttachmentsButton(files, {
				emailId: this.onAttachmentsDeleted ? this.storedEmailId : undefined,
				onDeleted: this.onAttachmentsDeleted
			}));
		}
	}
}
