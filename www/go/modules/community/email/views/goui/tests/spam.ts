import {expect} from "chai";
import {Email, Mailbox} from "../script/Index.js";
import {spamTarget} from "../script/emailActions.js";

describe("spamTarget", () => {
	const mailbox = (id: string, role: string | null) => ({id, role, name: id} as Mailbox);
	const email = (mailboxId: string) => ({id: "e" + mailboxId, mailboxIds: {[mailboxId]: true}} as unknown as Email);
	const mailboxes = [mailbox("1", "inbox"), mailbox("2", "junk"), mailbox("3", null)];

	it("Moves messages to the spam mailbox, and out of it to the inbox", () => {
		expect(spamTarget([email("1"), email("3")], mailboxes)).to.deep.equal({mailbox: mailboxes[1], spam: true});
		expect(spamTarget([email("2")], mailboxes)).to.deep.equal({mailbox: mailboxes[0], spam: false});
		// not all of them are spam yet
		expect(spamTarget([email("2"), email("1")], mailboxes)!.spam).to.equal(true);
	});

	it("Has no target without a spam mailbox", () => {
		expect(spamTarget([email("1")], [mailboxes[0], mailboxes[2]])).to.equal(undefined);
		expect(spamTarget([], mailboxes)).to.equal(undefined);
	});
});
