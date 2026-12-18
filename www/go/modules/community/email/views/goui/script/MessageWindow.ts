import {comp, Format, h3, t, Window} from "@intermesh/goui";
import {MessageBody} from "./MessageBody.js";
import {fieldList} from "./EmailDetail.js";
import {EmailAddress, formatAddress} from "./Index.js";

/**
 * A message that isn't in the mail store, like a linked e-mail, shown from its blob through Email/parse
 */
export class MessageWindow extends Window {
	private readonly headers = comp();
	private readonly body = new MessageBody();

	constructor() {
		super();
		this.title = t("E-mail");
		this.width = 800;
		this.height = 600;
		this.maximizable = true;
		this.resizable = true;
		this.collapsible = true;

		this.items.add(
			comp({cls: "pad scroll email-detail", flex: 1},
				this.headers,
				this.body
			)
		);
	}

	/**
	 * Show the message in a blob that the user may read
	 */
	public async load(blobId: string) {
		const email = await this.body.loadParsed(blobId);
		if (!email) {
			return;
		}
		this.title = email.subject || t("No subject");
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
