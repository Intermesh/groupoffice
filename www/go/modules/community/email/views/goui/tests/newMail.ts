import {expect} from "chai";
import {NewEmail, NewMailWatcher} from "../script/newMail.js";

describe("NewMailWatcher", () => {
	const email = (id: string, receivedAt: string): NewEmail => ({id, from: [{name: "Alice", email: "alice@example.com"}], subject: "Hi " + id, receivedAt});

	const watcher = (found: Record<string, NewEmail[]>) => {
		const told: NewEmail[][] = [];
		const asked: string[] = [];
		const w = new NewMailWatcher(emails => told.push(emails), async (mailboxId, since) => {
			asked.push(mailboxId + "@" + since);
			return (found[mailboxId] ?? []).filter(e => e.receivedAt >= since);
		});
		return {w, told, asked};
	};

	it("Only counts at the first check: the mail that was there isn't new", async () => {
		const {w, told, asked} = watcher({});
		await w.check([{id: "1", unreadEmails: 5}]);
		expect(told).to.be.empty;
		expect(asked).to.be.empty;
	});

	it("Tells about the messages that arrived in an inbox with more unread messages, newest first", async () => {
		const found = {"1": [email("a", "2099-01-01T10:00:00Z")], "2": [email("b", "2099-01-01T11:00:00Z")]};
		const {w, told, asked} = watcher(found);
		await w.check([{id: "1", unreadEmails: 5}, {id: "2", unreadEmails: 0}, {id: "3", unreadEmails: 1}]);
		await w.check([{id: "1", unreadEmails: 6}, {id: "2", unreadEmails: 1}, {id: "3", unreadEmails: 0}]);
		expect(asked.map(a => a.split("@")[0])).to.deep.equal(["1", "2"], "not the inbox with fewer");
		expect(told).to.have.length(1);
		expect(told[0].map(e => e.id)).to.deep.equal(["b", "a"]);
	});

	it("Tells about a message once", async () => {
		const found = {"1": [email("a", "2099-01-01T10:00:00Z")]};
		const {w, told} = watcher(found);
		await w.check([{id: "1", unreadEmails: 0}]);
		await w.check([{id: "1", unreadEmails: 1}]);
		await w.check([{id: "1", unreadEmails: 0}]);
		// marked as unread again: it's found again at the same time
		await w.check([{id: "1", unreadEmails: 1}]);
		expect(told).to.have.length(1);
	});

	it("Ignores an inbox that wasn't there, like of a new account", async () => {
		const {w, told, asked} = watcher({"2": [email("b", "2099-01-01T11:00:00Z")]});
		await w.check([{id: "1", unreadEmails: 0}]);
		await w.check([{id: "1", unreadEmails: 0}, {id: "2", unreadEmails: 40}]);
		expect(asked).to.be.empty;
		expect(told).to.be.empty;
	});
});
