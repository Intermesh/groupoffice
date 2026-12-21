import {comp, Component, Format, h3, t, Window} from "@intermesh/goui";
import {MessageBody} from "./MessageBody.js";
import {fieldList} from "./EmailDetail.js";
import {EmailAddress, formatAddress} from "./Index.js";

/**
 * A message that isn't in the mail store, like a linked e-mail, shown from its blob through Email/parse: its headers
 * and its body. Other modules show it in their link windows, see go.createEmailBlobPanel.
 */
export class MessagePanel extends Component {
	private readonly headers = comp();
	private readonly body = new MessageBody();

	/**
	 * @param blobOf Turns the ID that {@link load} gets into the blob of the message, like the ID of a linked e-mail.
	 *   Without it load() gets the blob ID.
	 */
	constructor(private readonly blobOf?: (id: string) => Promise<string | undefined>) {
		super();
		this.cls = "pad scroll email-detail";
		this.width = 800;
		this.height = 600;
		this.items.add(this.headers, this.body);
	}

	/**
	 * Show the message in a blob that the user may read
	 *
	 * @param id The blob ID, or the ID for the function of the constructor
	 * @return The subject, or undefined when the message can't be shown
	 */
	public async load(id: string): Promise<string | undefined> {
		const blobId = this.blobOf ? await this.blobOf(String(id)) : id;
		if (!blobId) {
			this.headers.items.replace(comp({tagName: "p", text: t("The message could not be loaded.")}));
			return undefined;
		}
		const email = await this.body.loadParsed(blobId);
		if (!email) {
			return undefined;
		}
		const addresses = (list: EmailAddress[] | null) => (list ?? []).map(formatAddress).join(", ");
		this.headers.items.replace(
			h3(email.subject || t("No subject")),
			fieldList([
				[t("From"), addresses(email.from)],
				[t("To"), addresses(email.to)],
				[t("CC"), addresses(email.cc)],
				[t("Sent"), email.sentAt ? Format.dateTime(email.sentAt) : ""]
			])
		);
		return email.subject || t("No subject");
	}
}

/**
 * A window with a {@link MessagePanel}
 */
export class MessageWindow extends Window {
	private readonly panel = new MessagePanel();

	constructor() {
		super();
		this.title = t("E-mail");
		this.width = 800;
		this.height = 600;
		this.maximizable = true;
		this.resizable = true;
		this.collapsible = true;
		this.panel.flex = 1;
		this.items.add(this.panel);
	}

	/**
	 * Show the message in a blob that the user may read
	 */
	public async load(blobId: string) {
		const subject = await this.panel.load(blobId);
		if (subject) {
			this.title = subject;
		}
	}
}

/**
 * Open a message in a blob, like a linked e-mail, see {@link MessageWindow}
 */
export function showMessageBlob(blobId: string): MessageWindow {
	const win = new MessageWindow();
	win.show();
	void win.load(blobId);
	return win;
}
