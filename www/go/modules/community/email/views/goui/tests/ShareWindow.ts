import {expect} from "chai";
import {Button, CheckboxField} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {groupsOf, rightsOf, ShareWindow} from "../script/ShareWindow.js";
import {EmailAccount, Mailbox, mailboxDS} from "../script/Index.js";

describe("ShareWindow", () => {
	const saved: Record<string, any> = {};
	let calls: [string, any][];
	let acl: {identifier: string, rights: string}[];
	let win: ShareWindow;

	beforeEach(() => {
		calls = [];
		acl = [{identifier: "owner", rights: "lrswipkxtea"}, {identifier: "anne@example.com", rights: "lrs"}];
		Object.assign(saved, {jmap: client.jmap, updateFromServer: mailboxDS.updateFromServer});
		(client as any).jmap = async (method: string, params: any) => {
			calls.push([method, params]);
			return {mailboxId: "7", acl};
		};
		(mailboxDS as any).updateFromServer = async () => {};
		win = new ShareWindow({id: "1", username: "Owner"} as EmailAccount, {id: "7", name: "Projects"} as Mailbox);
		// the mask needs a rendered window
		(win as any).mask = () => {};
		(win as any).unmask = () => {};
	});

	afterEach(() => {
		(client as any).jmap = saved.jmap;
		(mailboxDS as any).updateFromServer = saved.updateFromServer;
	});

	/** The rows of the logins, without the header */
	const rows = () => (win as any).list.items.getArray().slice(1);

	describe("groupsOf and rightsOf", () => {
		it("Has a group when the rights have all its letters", () => {
			expect(groupsOf("lrswi")).to.deep.include({read: true, write: false, delete: false, admin: false});
			expect(rightsOf({read: true, delete: true, admin: true})).to.equal("lrstea");
			// all letters, in the order of the groups
			expect(rightsOf(groupsOf("lrswipkxtea"))).to.equal("lrswiptekxa");
		});
	});

	it("Shows the logins with their rights, and the account itself can't be changed", async () => {
		await win.load();
		expect(calls).to.deep.equal([["Mailbox/getImapAcl", {mailboxId: "7"}]]);
		expect(rows().length).to.equal(2);

		const [own, anne] = rows();
		const boxes = (row: any) => row.items.getArray().filter((i: any) => i instanceof CheckboxField) as CheckboxField[];
		expect(boxes(own).every(b => b.disabled)).to.equal(true, "the login of the account, in another case");
		expect(boxes(anne).map(b => b.value)).to.deep.equal([true, false, false, false, false, false]);
		expect(boxes(anne).some(b => b.disabled)).to.equal(false);
	});

	it("Changes the rights of a login, and stops sharing", async () => {
		await win.load();
		const anne = rows()[1];
		const write = anne.items.getArray().filter((i: any) => i instanceof CheckboxField)[1] as CheckboxField;
		// as a click of the user does
		write.value = true;
		(write as any).fire("change", {newValue: true, oldValue: false});
		await new Promise(resolve => setTimeout(resolve));
		expect(calls[1]).to.deep.equal(["Mailbox/setImapAcl", {mailboxId: "7", identifier: "anne@example.com", rights: "lrswip"}]);

		const remove = rows()[1].items.getArray().find((i: any) => i instanceof Button) as Button;
		await (remove.handler as any)(remove, new MouseEvent("click"));
		await new Promise(resolve => setTimeout(resolve));
		expect(calls[2]).to.deep.equal(["Mailbox/setImapAcl", {mailboxId: "7", identifier: "anne@example.com", rights: ""}]);
	});

	it("Adds a login to read", async () => {
		(win as any).identifierField.value = " bob@example.com ";
		await (win as any).add();
		expect(calls).to.deep.equal([["Mailbox/setImapAcl", {mailboxId: "7", identifier: "bob@example.com", rights: "lrs"}]]);
	});
});
