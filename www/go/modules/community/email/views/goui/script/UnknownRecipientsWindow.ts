import {btn, checkbox, CheckboxField, comp, Component, tbar, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {addressMenuServices, client, jmapds, userDS} from "@intermesh/groupoffice-core";
import {EmailAddress} from "./Index.js";

/**
 * What the unknown recipients use of the rest of GroupOffice. Tests replace the functions.
 */
export const unknownRecipientServices = {
	/** Whether the user wants to be asked, see UserSettings.askUnknownRecipients */
	ask: (): boolean => (client.user as any)?.mailSettings?.askUnknownRecipients ?? true,
	/** Whether the address book module is available to the user */
	hasAddressBook: () => addressMenuServices.hasAddressBook(),
	/** The addresses, in lower case, of the contacts that the user may read with one of the given addresses */
	knownAddresses: async (emails: string[]): Promise<Set<string>> => {
		const contactDS = jmapds("Contact");
		const ids = (await contactDS.query({filter: {email: emails}} as any)).ids;
		const contacts = ids.length ? (await contactDS.get(ids)).list as any[] : [];
		return new Set(contacts.flatMap(c => (c.emailAddresses ?? []).map((a: {email: string}) => a.email.toLowerCase())));
	},
	/** Don't ask again */
	neverAsk: () => userDS.update(client.user.id, {mailSettings: {askUnknownRecipients: false}} as any)
};

/**
 * After sending: offer to add the recipients that aren't in an address book, like the old e-mail module. It doesn't
 * block the user, and errors are only logged: the message is sent already.
 *
 * @param recipients The recipients of the message
 * @param own The addresses of the user's identities, which aren't offered
 */
export async function offerUnknownRecipients(recipients: EmailAddress[], own: string[] = []): Promise<UnknownRecipientsWindow | undefined> {
	try {
		if (!unknownRecipientServices.ask() || !await unknownRecipientServices.hasAddressBook()) {
			return undefined;
		}
		const skip = new Set(own.map(e => e.toLowerCase()));
		const byEmail = new Map<string, EmailAddress>();
		for (const r of recipients) {
			const email = r.email.trim().toLowerCase();
			if (email && !skip.has(email) && !byEmail.has(email)) {
				byEmail.set(email, r);
			}
		}
		if (!byEmail.size) {
			return undefined;
		}
		const known = await unknownRecipientServices.knownAddresses([...byEmail.keys()]);
		const unknown = [...byEmail].filter(([email]) => !known.has(email)).map(([, r]) => r);
		if (!unknown.length) {
			return undefined;
		}
		const win = new UnknownRecipientsWindow(unknown);
		win.show();
		return win;
	} catch (e) {
		console.warn("The unknown recipients could not be checked", e);
		return undefined;
	}
}

/**
 * The recipients of a sent message that aren't in an address book, to create a contact for or to add to one
 */
export class UnknownRecipientsWindow extends Window {
	private readonly neverAskField: CheckboxField;

	constructor(recipients: EmailAddress[]) {
		super();
		this.title = t("Add unknown recipients");
		this.width = 560;
		// the user goes on working: it's offered, not asked
		this.modal = false;
		this.resizable = true;
		this.cls = "vbox";

		this.items.add(
			comp({cls: "pad", tagName: "p", text: t("These recipients aren't in your address book. Add them as a contact or to a contact, or close this window.")}),
			comp({cls: "scroll email-unknown-recipients", flex: 1}, ...recipients.map(r => this.row(r))),
			tbar({},
				this.neverAskField = checkbox({label: t("Don't show this window next time")}),
				"->",
				btn({text: t("Close"), handler: () => this.close()})
			)
		);

		this.on("close", () => {
			if (this.neverAskField.value) {
				void unknownRecipientServices.neverAsk();
			}
		});
	}

	private row(recipient: EmailAddress): Component {
		const name = recipient.name?.trim() ?? "";
		const addressBook = () => addressMenuServices.addressBook();
		return comp({cls: "hbox gap email-unknown-recipient"},
			comp({flex: 1},
				comp({tagName: "h3", text: name || recipient.email}),
				comp({tagName: "h4", text: name ? recipient.email : ""})
			),
			btn({
				icon: "person_add",
				title: t("Create contact"),
				handler: () => addressBook().createContact(name, recipient.email)
			}),
			btn({
				icon: "person_search",
				title: t("Add to contact"),
				handler: async () => {
					const id = await addressBook().selectContact(name);
					if (id) {
						await addressBook().addEmailToContact(id, recipient.email);
					}
				}
			})
		);
	}
}
