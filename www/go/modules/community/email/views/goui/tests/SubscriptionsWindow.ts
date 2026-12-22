import {expect} from "chai";
import {client} from "@intermesh/groupoffice-core";
import {isShown, setSubscriptions, SubscriptionsWindow} from "../script/SubscriptionsWindow.js";
import {EmailAccount, Mailbox, mailboxDS} from "../script/Index.js";

describe("Subscriptions", () => {
	const mailbox = (id: string, name: string, parentId: string | null, isSubscribed: boolean, role: string | null = null) =>
		({id, name, parentId, isSubscribed, role, emailAccountId: "1"}) as Mailbox;

	let mailboxes: Mailbox[];
	const saved: Record<string, any> = {};
	let calls: [string, any][];

	beforeEach(() => {
		mailboxes = [
			mailbox("1", "INBOX", null, false, "inbox"),
			mailbox("2", "Projects", null, false),
			mailbox("3", "2026", "2", true),
			mailbox("4", "Old", null, false),
			mailbox("5", "Archive", null, true)
		];
		calls = [];
		Object.assign(saved, {jmap: client.jmap, updateFromServer: mailboxDS.updateFromServer});
		(client as any).jmap = async (method: string, params: any) => {
			calls.push([method, params]);
			return {updated: {}, notUpdated: {}};
		};
		(mailboxDS as any).updateFromServer = async () => {};
	});

	afterEach(() => {
		(client as any).jmap = saved.jmap;
		(mailboxDS as any).updateFromServer = saved.updateFromServer;
	});

	describe("isShown", () => {
		it("Shows subscribed mailboxes, those with a role, and the parents of subscribed ones", () => {
			expect(mailboxes.filter(m => isShown(m, mailboxes)).map(m => m.name)).to.deep.equal(["INBOX", "Projects", "2026", "Archive"]);
		});
	});

	describe("SubscriptionsWindow", () => {
		it("Lists the mailboxes by path and saves only what changed", async () => {
			const win = new SubscriptionsWindow({id: "1", username: "me"} as EmailAccount, mailboxes);
			const fields = (win as any).fields as {mailbox: Mailbox, field: any}[];
			expect(fields.map(f => f.field.label)).to.deep.equal(["Archive", "Inbox", "Old", "Projects", "Projects / 2026"], "the inbox by its translated name");
			const inbox = fields.find(f => f.mailbox.id == "1")!.field;
			expect(inbox.value).to.equal(true);
			expect(inbox.disabled).to.equal(true, "a mailbox with a role always shows");
			expect(win.changes()).to.deep.equal({});

			fields.find(f => f.mailbox.id == "4")!.field.value = true;
			fields.find(f => f.mailbox.id == "5")!.field.value = false;
			inbox.value = false;
			expect(win.changes()).to.deep.equal({"4": true, "5": false});

			await setSubscriptions(win.changes());
			expect(calls).to.deep.equal([["Mailbox/set", {update: {"4": {isSubscribed: true}, "5": {isSubscribed: false}}}]]);
		});

		it("Doesn't call the server without changes", async () => {
			expect(await setSubscriptions({})).to.equal(true);
			expect(calls).to.deep.equal([]);
		});
	});
});
