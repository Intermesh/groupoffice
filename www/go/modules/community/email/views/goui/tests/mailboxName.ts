import {expect} from "chai";
import {mailboxName, mailboxPath} from "../script/emailActions.js";
import {Mailbox} from "../script/Index.js";

describe("mailboxName", () => {
	const mailbox = (id: string, name: string, role: string | null, parentId: string | null = null) => ({id, name, role, parentId} as Mailbox);

	it("Translates the mailboxes with a role like the old module, and keeps the others' names", () => {
		// the English text of t() without translations
		expect(mailboxName(mailbox("1", "INBOX", "inbox"))).to.equal("Inbox");
		expect(mailboxName(mailbox("2", "[Gmail]/Sent Mail", "sent"))).to.equal("Sent items");
		expect(mailboxName(mailbox("3", "Junk", "junk"))).to.equal("Spam");
		expect(mailboxName(mailbox("4", "Archief", "archive"))).to.equal("Archief", "not in the old module either");
		expect(mailboxName(mailbox("5", "Projects", null))).to.equal("Projects");
	});

	it("Uses the names in a path", () => {
		const inbox = mailbox("1", "INBOX", "inbox");
		expect(mailboxPath(mailbox("6", "Clients", null, "1"), [inbox])).to.equal("Inbox / Clients");
	});
});
