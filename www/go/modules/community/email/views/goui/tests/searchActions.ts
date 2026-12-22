import {expect} from "chai";
import {Button, Menu, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {SearchActions} from "../script/searchActions.js";
import {emailDS, Mailbox, mailboxDS} from "../script/Index.js";

describe("SearchActions", () => {
	const saved: Record<string, any> = {};
	let calls: any[];
	let confirmed: boolean;
	let filter: Record<string, any> | undefined;
	let listed: Mailbox | undefined;
	let masks: boolean[];
	let actions: SearchActions;

	const allRights = (): Mailbox["myRights"] => ({
		mayReadItems: true, mayAddItems: true, mayRemoveItems: true, maySetSeen: true, maySetKeywords: true,
		mayCreateChild: true, mayRename: true, mayDelete: true, maySubmit: true
	});
	const mailbox = (id: string, role: string | null, name: string): Mailbox => ({
		id, emailAccountId: "1", parentId: null, name, imapName: name, role, sortOrder: 0, totalEmails: 0,
		unreadEmails: 0, totalThreads: 0, unreadThreads: 0, isFavorite: false, favoriteName: null,
		showOnStartPage: false, myRights: allRights(), permissionLevel: 50
	} as Mailbox);
	const inbox = mailbox("10", "inbox", "Inbox"), trash = mailbox("11", "trash", "Trash"), archive = mailbox("12", null, "Archive");

	beforeEach(() => {
		calls = [];
		confirmed = true;
		masks = [];
		filter = {operator: "AND", conditions: [{inMailbox: "10"}, {text: "invoice"}]};
		listed = inbox;
		inbox.myRights = allRights();
		Object.assign(saved, {jmap: client.jmap, confirm: Window.confirm, query: emailDS.query,
			emailUpdate: emailDS.updateFromServer, mailboxUpdate: mailboxDS.updateFromServer});
		(client as any).jmap = async (method: string, params: any) => {
			calls.push({method, ...params});
			return {notUpdated: 0, notDestroyed: 0};
		};
		(Window as any).confirm = async () => confirmed;
		(emailDS as any).query = async () => ({ids: ["1"], total: 120});
		(emailDS as any).updateFromServer = async () => {};
		(mailboxDS as any).updateFromServer = async () => {};
		actions = new SearchActions({
			filter: () => filter,
			mailbox: () => listed,
			accountId: () => "1",
			mailboxes: () => [inbox, trash, archive],
			account: () => undefined,
			mask: (masked) => masks.push(masked)
		});
	});

	afterEach(() => {
		(client as any).jmap = saved.jmap;
		(Window as any).confirm = saved.confirm;
		Object.assign(emailDS, {query: saved.query, updateFromServer: saved.emailUpdate});
		(mailboxDS as any).updateFromServer = saved.mailboxUpdate;
	});

	const open = (): Menu => {
		const target = actions.button.menu!;
		actions.update(target);
		return target;
	};
	const item = (text: string, target: Menu): Button => {
		const button = target.items.find(i => i instanceof Button && i.text == text) as Button | undefined;
		expect(button, "item " + text).to.not.equal(undefined);
		return button!;
	};
	const click = async (button: Button) => {
		await (button.handler as any)(button, new MouseEvent("click"));
	};

	it("Is only enabled while the list shows a search", () => {
		filter = undefined;
		actions.update();
		expect(actions.button.disabled).to.equal(true);
		filter = {text: "invoice"};
		actions.update();
		expect(actions.button.disabled).to.equal(false);
	});

	it("Marks and flags all results on the server", async () => {
		const target = open();
		await click(item("Mark all as read", target));
		await click(item("Remove all flags", target));
		expect(calls).to.deep.equal([
			{method: "Email/setAll", filter, update: {"keywords/$seen": true}},
			{method: "Email/setAll", filter, update: {"keywords/$flagged": null}}
		]);
		expect(masks).to.deep.equal([true, false, true, false]);
	});

	it("Moves all results to the trash after the user confirmed it, and deletes them for good in the trash", async () => {
		confirmed = false;
		await click(item("Delete all", open()));
		expect(calls).to.deep.equal([]);

		confirmed = true;
		await click(item("Delete all", open()));
		expect(calls).to.deep.equal([{method: "Email/setAll", filter, update: {mailboxIds: {"11": true}}}]);

		listed = trash;
		calls = [];
		await click(item("Delete all", open()));
		expect(calls).to.deep.equal([{method: "Email/setAll", filter, destroy: true}]);
	});

	it("Moves all results to another mailbox than the one of the list", async () => {
		const move = item("Move all to", open()).menu as Menu;
		expect(move.items.all().map(i => (i as Button).text)).to.deep.equal(["Trash", "Archive"]);
		await click(item("Archive", move));
		expect(calls).to.deep.equal([{method: "Email/setAll", filter, update: {mailboxIds: {"12": true}}}]);
	});

	it("Disables what the user may not do in the mailbox", () => {
		inbox.myRights = {...allRights(), maySetSeen: false, mayRemoveItems: false};
		const target = open();
		expect(item("Mark all as read", target).disabled).to.equal(true);
		expect(item("Delete all", target).disabled).to.equal(true);
		expect(item("Move all to", target).disabled).to.equal(true);
		expect(item("Flag all", target).disabled).to.equal(false);
	});
});
