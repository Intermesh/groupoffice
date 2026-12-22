import {expect} from "chai";
import {Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {MoveOldMailWindow} from "../script/MoveOldMailWindow.js";
import {emailDS, Mailbox, mailboxDS} from "../script/Index.js";

describe("MoveOldMailWindow", () => {
	const saved: Record<string, any> = {};
	let calls: any[];
	let total: number;
	let confirmed: boolean;

	const mailbox = (id: string, role: string | null, name: string, mayAddItems = true): Mailbox => ({
		id, emailAccountId: "1", parentId: null, name, role,
		myRights: {mayAddItems, mayRemoveItems: true}
	} as unknown as Mailbox);
	const inbox = mailbox("10", "inbox", "Inbox"), trash = mailbox("11", "trash", "Trash"),
		archive = mailbox("12", "archive", "Archive"), shared = mailbox("13", null, "Shared", false);

	beforeEach(() => {
		calls = [];
		total = 30;
		confirmed = true;
		Object.assign(saved, {jmap: client.jmap, query: emailDS.query, confirm: Window.confirm, alert: Window.alert,
			emailUpdate: emailDS.updateFromServer, mailboxUpdate: mailboxDS.updateFromServer});
		(client as any).jmap = async (method: string, params: any) => {
			calls.push({method, ...params});
			return {updated: total, notUpdated: 0};
		};
		(emailDS as any).query = async (params: any) => {
			calls.push({method: "Email/query", ...params});
			return {ids: [], total};
		};
		(Window as any).confirm = async () => confirmed;
		(Window as any).alert = async () => {};
		(emailDS as any).updateFromServer = async () => {};
		(mailboxDS as any).updateFromServer = async () => {};
	});

	afterEach(() => {
		Object.assign(client, {jmap: saved.jmap});
		Object.assign(Window, {confirm: saved.confirm, alert: saved.alert});
		Object.assign(emailDS, {query: saved.query, updateFromServer: saved.emailUpdate});
		(mailboxDS as any).updateFromServer = saved.mailboxUpdate;
	});

	// not shown: jsdom can't place a window
	const open = () => Object.assign(new MoveOldMailWindow(inbox, [inbox, trash, archive, shared]), {close: () => {}});

	it("Moves to the archive by default, to the mailboxes the user may add to", () => {
		const win = open();
		const form = (win as any).form;
		expect(form.value.mailboxId).to.equal("12");
		expect(form.findField("mailboxId").options.map((o: any) => o.name)).to.deep.equal(["Trash", "Archive"]);
	});

	it("Moves the messages received before the day on the server, after the user confirmed it", async () => {
		const win = open();
		(win as any).form.value = {before: "2025-12-22", mailboxId: "11"};
		const before = new Date(2025, 11, 22).toISOString().replace(/\.\d{3}Z$/, "Z");

		confirmed = false;
		await (win as any).move();
		expect(calls.map(c => c.method)).to.deep.equal(["Email/query"]);

		confirmed = true;
		calls = [];
		await (win as any).move();
		expect(calls[0]).to.deep.include({method: "Email/query", filter: {inMailbox: "10", before}});
		expect(calls[1]).to.deep.equal({method: "Email/setAll", filter: {inMailbox: "10", before}, update: {mailboxIds: {"11": true}}});
	});

	it("Moves nothing when no message is that old", async () => {
		total = 0;
		const win = open();
		await (win as any).move();
		expect(calls.map(c => c.method)).to.deep.equal(["Email/query"]);
	});
});
