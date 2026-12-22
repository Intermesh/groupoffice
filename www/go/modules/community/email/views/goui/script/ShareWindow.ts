import {btn, checkbox, comp, Component, h4, tbar, textfield, TextField, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client} from "@intermesh/groupoffice-core";
import {mailboxName} from "./emailActions.js";
import {EmailAccount, Mailbox, mailboxDS} from "./Index.js";

/**
 * The rights of the IMAP ACL (RFC 4314) in groups, as the old e-mail module shows them
 */
export const RIGHT_GROUPS: {key: string, letters: string, text: () => string}[] = [
	{key: "read", letters: "lrs", text: () => t("Read")},
	{key: "write", letters: "wip", text: () => t("Write")},
	{key: "delete", letters: "te", text: () => t("Delete")},
	{key: "createMailbox", letters: "k", text: () => t("Create mailboxes")},
	{key: "deleteMailbox", letters: "x", text: () => t("Delete mailbox")},
	{key: "admin", letters: "a", text: () => t("Administer")}
];

/**
 * The groups of {@link RIGHT_GROUPS} that rights have: all letters of a group
 */
export function groupsOf(rights: string): Record<string, boolean> {
	const groups: Record<string, boolean> = {};
	for (const group of RIGHT_GROUPS) {
		groups[group.key] = group.letters.split("").every(l => rights.includes(l));
	}
	return groups;
}

/**
 * The rights of the groups that are on
 */
export function rightsOf(groups: Record<string, boolean>): string {
	return RIGHT_GROUPS.filter(g => groups[g.key]).map(g => g.letters).join("");
}

interface AclEntry {
	identifier: string,
	rights: string
}

/**
 * Who a mailbox is shared with on the mail server (IMAP ACL), with Mailbox/getImapAcl and Mailbox/setImapAcl
 *
 * The identifiers are logins of the mail server, not users of GroupOffice. The login of the account itself can't be
 * changed, so the account can't lock itself out.
 */
export class ShareWindow extends Window {
	private readonly list: Component;
	private readonly identifierField: TextField;

	constructor(private readonly account: EmailAccount, private readonly mailbox: Mailbox) {
		super();
		this.title = t("Share") + ": " + mailboxName(mailbox);
		this.width = 900;
		this.height = 600;
		this.modal = true;
		this.resizable = true;

		this.items.add(
			comp({cls: "vbox fit"},
				comp({cls: "pad"},
					comp({tagName: "p", text: t("Share the mailbox with other users of the mail server. Use their login of the mail server.")}),
					comp({cls: "hbox gap"},
						this.identifierField = textfield({label: t("Login"), flex: 1}),
						btn({icon: "add", cls: "filled primary", text: t("Add"), handler: () => void this.add()})
					)
				),
				this.list = comp({flex: 1, cls: "scroll pad email-acl"})
			)
		);
	}

	/**
	 * Read who the mailbox is shared with
	 */
	public async load() {
		await this.run(() => client.jmap("Mailbox/getImapAcl", {mailboxId: this.mailbox.id}));
	}

	private async add() {
		const identifier = (this.identifierField.value as string ?? "").trim();
		if (!identifier) {
			return;
		}
		// reading, like the old module
		if (await this.set(identifier, "lrs")) {
			this.identifierField.reset();
		}
	}

	/**
	 * Change the rights of a login, or stop sharing with "" as rights
	 */
	public set(identifier: string, rights: string): Promise<boolean> {
		return this.run(() => client.jmap("Mailbox/setImapAcl", {mailboxId: this.mailbox.id, identifier, rights}));
	}

	private async run(call: () => Promise<{acl: AclEntry[]}>): Promise<boolean> {
		this.mask();
		try {
			this.renderList((await call()).acl);
			// the rights of the account itself may change too
			void mailboxDS.updateFromServer();
			return true;
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
			return false;
		} finally {
			this.unmask();
		}
	}

	private renderList(acl: AclEntry[]) {
		this.list.items.clear();
		this.list.items.add(
			comp({cls: "email-acl-row email-acl-header"},
				h4({text: t("Login")}),
				...RIGHT_GROUPS.map(g => h4({text: g.text()})),
				comp({})
			)
		);
		for (const entry of acl) {
			this.list.items.add(this.row(entry));
		}
	}

	private row(entry: AclEntry): Component {
		// the account itself
		const own = entry.identifier.toLowerCase() === this.account.username.toLowerCase();
		const groups = groupsOf(entry.rights);
		const boxes = RIGHT_GROUPS.map(group => checkbox({
			value: groups[group.key],
			disabled: own,
			title: group.text(),
			listeners: {
				change: ({newValue}) => {
					groups[group.key] = !!newValue;
					void this.set(entry.identifier, rightsOf(groups));
				}
			}
		}));
		return comp({cls: "email-acl-row"},
			comp({text: entry.identifier}),
			...boxes,
			btn({
				icon: "delete",
				title: t("Stop sharing"),
				hidden: own,
				handler: () => void this.set(entry.identifier, "")
			})
		);
	}
}

/**
 * Show who a mailbox is shared with on the mail server
 */
export function showShare(account: EmailAccount, mailbox: Mailbox) {
	const win = new ShareWindow(account, mailbox);
	win.show();
	void win.load();
}
