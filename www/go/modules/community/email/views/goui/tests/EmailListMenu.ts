import {expect} from "chai";
import {Button, Menu, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {AllResultsSelection} from "../script/allResults.js";
import {EmailGrid} from "../script/EmailGrid.js";
import {EmailListContext, EmailListMenu} from "../script/EmailListMenu.js";
import {Email, EmailAccount, emailDS, Mailbox, threadDS} from "../script/Index.js";

describe("EmailListMenu", () => {
	const saved: Record<string, any> = {};
	let grid: EmailGrid;
	let listMenu: EmailListMenu;
	let updates: Record<string, any>[];
	let destroyed: string[];
	let searched: string[];
	let collapse: boolean;
	let rights: Mailbox["myRights"];
	/** All messages of the filter, when selected */
	let allResults: AllResultsSelection | undefined;
	let setAllCalls: any[];
	let confirmed: boolean;

	const allRights = (): Mailbox["myRights"] => ({
		mayReadItems: true, mayAddItems: true, mayRemoveItems: true, maySetSeen: true, maySetKeywords: true,
		mayCreateChild: true, mayRename: true, mayDelete: true, maySubmit: true
	});
	const mailbox = (id: string, role: string | null, name: string): Mailbox => ({
		id, emailAccountId: "1", parentId: null, name, imapName: name, role, sortOrder: 0, totalEmails: 0,
		unreadEmails: 0, totalThreads: 0, unreadThreads: 0, isFavorite: false, favoriteName: null,
		showOnStartPage: false, myRights: allRights(), permissionLevel: 50
	} as Mailbox);
	const message = (id: string, keywords: Record<string, true>, mailboxId = "10", threadId = id): Email => ({
		id, threadId, emailAccountId: "1", mailboxIds: {[mailboxId]: true}, keywords,
		from: [{name: "Sender " + id, email: id + "@example.com"}], subject: "Subject " + id,
		receivedAt: "2026-12-21T10:00:00Z", hasAttachment: false, permissionLevel: 50
	} as Email);

	let inbox: Mailbox, trash: Mailbox, archive: Mailbox;
	/** The mailbox of the list, undefined for a search in all mailboxes */
	let listed: Mailbox | undefined;
	let emails: Email[];

	beforeEach(() => {
		inbox = mailbox("10", "inbox", "Inbox");
		trash = mailbox("11", "trash", "Trash");
		archive = mailbox("12", null, "Archive");
		rights = allRights();
		inbox.myRights = rights;
		listed = inbox;
		emails = [message("1", {"$seen": true}), message("2", {}), message("3", {"$seen": true, "$label1": true})];
		updates = [];
		destroyed = [];
		searched = [];
		collapse = false;
		allResults = undefined;
		setAllCalls = [];
		confirmed = true;
		Object.assign(saved, {update: emailDS.update, get: emailDS.get, confirmDestroy: emailDS.confirmDestroy, single: threadDS.single,
			jmap: client.jmap, confirm: Window.confirm, updateFromServer: emailDS.updateFromServer});
		(client as any).jmap = async (method: string, params: any) => {
			setAllCalls.push({method, ...params});
			return {updated: allResults?.total, notUpdated: 0, destroyed: allResults?.total, notDestroyed: 0};
		};
		(Window as any).confirm = async () => confirmed;
		(emailDS as any).updateFromServer = async () => {};
		(emailDS as any).update = async (id: string, patch: any) => {
			updates.push({id, ...patch});
			return {id};
		};
		(emailDS as any).get = async (ids: string[]) => ({list: emails.filter(e => ids.includes(e.id)), notFound: []});
		(emailDS as any).confirmDestroy = async (ids: string[]) => {
			destroyed.push(...ids);
			return ids;
		};

		const account = {id: "1", labels: [{keyword: "$label1", name: "Important", color: "FF5959"}, {keyword: "$label2", name: "Later", color: "bad;color"}]} as unknown as EmailAccount;
		const context: EmailListContext = {
			mailbox: () => listed,
			mailboxes: () => [inbox, trash, archive],
			account: () => account,
			collapseThreads: () => collapse,
			searchSender: (email) => searched.push(email),
			allResults: () => allResults
		};

		grid = new EmailGrid();
		grid.rowSelectionConfig = {multiSelect: true};
		listMenu = new EmailListMenu(grid, context);
		grid.store.loadData(emails.map(e => ({...e})), false);
	});

	afterEach(() => {
		Object.assign(emailDS, {update: saved.update, get: saved.get, confirmDestroy: saved.confirmDestroy});
		(threadDS as any).single = saved.single;
		(client as any).jmap = saved.jmap;
		(Window as any).confirm = saved.confirm;
		(emailDS as any).updateFromServer = saved.updateFromServer;
		listMenu.menu.remove();
	});

	/** Show the menu of a row, like a click on its button */
	const open = (rowIndex: number): boolean => (listMenu as any).update(rowIndex);
	const item = (text: string, menu: Menu = listMenu.menu): Button => {
		const button = menu.items.find(i => i instanceof Button && i.text == text) as Button | undefined;
		expect(button, "item " + text).to.not.equal(undefined);
		return button!;
	};
	const click = async (button: Button) => {
		await (button.handler as any)(button, new MouseEvent("click"));
	};

	it("Has the rights of the mailboxes of the rows in a search of all mailboxes", () => {
		listed = undefined;
		emails[1].mailboxIds = {"12": true};
		grid.store.loadData(emails.map(e => ({...e})), false);
		archive.myRights = {...allRights(), maySetSeen: false};

		open(0);
		expect(item("Mark as unread").disabled).to.equal(false, "in the inbox");
		open(1);
		expect(item("Mark as read").disabled).to.equal(true, "in the archive");
		expect(item("Delete").disabled).to.equal(false);

		grid.rowSelection!.add(grid.store.get(0)!);
		grid.rowSelection!.add(grid.store.get(1)!);
		open(0);
		expect(item("Mark as read").disabled).to.equal(true, "not in all of them");
	});

	it("Has no menu column, but a swipe with More and then Delete at the edge", () => {
		expect(grid.getRowMenu()).to.equal(undefined);
		const end = (grid.swipeActions as any).end(emails[0]);
		expect(end.map((a: any) => a.text)).to.deep.equal(["More", "Delete"]);
		expect(end[0].menu).to.equal(listMenu.menu);

		rights.mayRemoveItems = false;
		expect((grid.swipeActions as any).end(emails[0]).map((a: any) => a.text)).to.deep.equal(["More"]);
	});

	it("Opens the menu with a right click, again after it closed", () => {
		let removed = false;
		listMenu.menu.on("remove", () => removed = true);
		for (let i = 0; i < 2; i++) {
			grid.fire("rowcontextmenu", {storeIndex: 1, ev: new MouseEvent("contextmenu", {clientX: 10, clientY: 10})} as any);
			expect(listMenu.menu.hidden).to.equal(false);
			expect(listMenu.menu.isDropdown).to.equal(true);
			expect(listMenu.menu.items.count()).to.be.greaterThan(0);
			listMenu.menu.close();
			expect(listMenu.menu.hidden).to.equal(true);
			expect(removed).to.equal(false, "hidden, not removed");
		}
	});

	it("Acts on the row of the menu when it isn't selected", async () => {
		grid.rowSelection!.add(grid.store.get(0)!);
		open(1);
		await click(item("Mark as read"));
		expect(updates).to.deep.equal([{id: "2", "keywords/$seen": true}]);
	});

	it("Acts on all selected rows when the row of the menu is one of them", async () => {
		grid.rowSelection!.add(grid.store.get(0)!);
		grid.rowSelection!.add(grid.store.get(1)!);
		open(0);
		// not all of them are read
		await click(item("Mark as read"));
		expect(updates).to.deep.equal([{id: "2", "keywords/$seen": true}], "only what changes is updated");

		updates = [];
		grid.rowSelection!.add(grid.store.get(2)!);
		open(0);
		await click(item("Flag"));
		expect(updates.map(u => u.id)).to.deep.equal(["1", "2", "3"]);
	});

	it("Adds and removes the labels of the account", async () => {
		open(0);
		const labels = item("Labels").menu!;
		expect(labels.items.getArray().map(i => (i as Button).text)).to.deep.equal(["Important", "Later"]);
		expect(item("Important", labels).el.style.getPropertyValue("--email-label-color")).to.equal("#FF5959");
		expect(item("Later", labels).el.style.getPropertyValue("--email-label-color")).to.equal("", "not a colour");
		await click(item("Important", labels));
		expect(updates).to.deep.equal([{id: "1", "keywords/$label1": true}]);

		updates = [];
		open(2);
		await click(item("Important", item("Labels").menu!));
		expect(updates).to.deep.equal([{id: "3", "keywords/$label1": null}]);
	});

	it("Moves to the trash, and deletes for good in the trash", async () => {
		open(0);
		await click(item("Delete"));
		expect(updates).to.deep.equal([{id: "1", mailboxIds: {"11": true}}]);
		expect(destroyed).to.deep.equal([]);

		updates = [];
		emails[1].mailboxIds = {"11": true};
		grid.store.loadData(emails.map(e => ({...e})), false);
		open(1);
		await click(item("Delete"));
		expect(updates).to.deep.equal([]);
		expect(destroyed).to.deep.equal(["2"]);
	});

	it("Moves to the mailboxes that the user may add to, except the one of the list", async () => {
		archive.myRights.mayAddItems = false;
		open(0);
		const move = item("Move to").menu!;
		expect(move.items.getArray().map(i => (i as Button).text)).to.deep.equal(["Trash"]);
		await click(item("Trash", move));
		expect(updates).to.deep.equal([{id: "1", mailboxIds: {"11": true}}]);
	});

	it("Acts on the messages of the thread in the mailbox when a row is a conversation", async () => {
		collapse = true;
		emails.push(message("4", {}, "10", "1"), message("5", {}, "12", "1"));
		(threadDS as any).single = async (id: string) => ({id, emailIds: id == "1" ? ["1", "4", "5"] : [id]});
		open(0);
		await click(item("Flag"));
		expect(updates.map(u => u.id)).to.deep.equal(["1", "4"], "not 5, which is in another mailbox");
	});

	it("Disables what the user may not do in the mailbox", () => {
		rights.maySetSeen = false;
		rights.mayRemoveItems = false;
		open(0);
		expect(item("Mark as unread").disabled).to.equal(true);
		expect(item("Delete").disabled).to.equal(true);
		expect(item("Move to").disabled).to.equal(true);
		expect(item("Flag").disabled).to.equal(false);
	});

	it("Searches the messages from the sender", () => {
		open(1);
		item("Messages from this sender").handler!(item("Messages from this sender"), new MouseEvent("click") as any);
		expect(searched).to.deep.equal(["2@example.com"]);

		grid.rowSelection!.add(grid.store.get(0)!);
		grid.rowSelection!.add(grid.store.get(1)!);
		open(0);
		expect(listMenu.menu.items.find(i => i instanceof Button && i.text == "Messages from this sender")).to.equal(undefined);
	});

	describe("with all messages of the filter selected", () => {
		const filter = {operator: "AND", conditions: [{inMailbox: "10"}, {text: "invoice"}]};
		beforeEach(() => {
			allResults = {filter, total: 120};
			grid.rowSelection!.add(grid.store.get(0)!);
			grid.rowSelection!.add(grid.store.get(1)!);
		});

		it("Changes them on the server, not the rows", async () => {
			open(0);
			await click(item("Mark as read"));
			await click(item("Flag"));
			expect(updates).to.deep.equal([]);
			expect(setAllCalls).to.deep.equal([
				{method: "Email/setAll", filter, update: {"keywords/$seen": true}},
				{method: "Email/setAll", filter, update: {"keywords/$flagged": true}}
			]);
			expect(grid.rowSelection!.getSelected().length).to.equal(0, "the selection is cleared");
		});

		it("Moves them to the trash, after the user confirmed it", async () => {
			confirmed = false;
			open(0);
			await click(item("Delete"));
			expect(setAllCalls).to.deep.equal([]);

			confirmed = true;
			await click(item("Delete"));
			expect(setAllCalls).to.deep.equal([{method: "Email/setAll", filter, update: {mailboxIds: {"11": true}}}]);
			expect(destroyed).to.deep.equal([]);
		});

		it("Deletes them for good in the trash", async () => {
			listed = trash;
			open(0);
			await click(item("Delete"));
			expect(setAllCalls).to.deep.equal([{method: "Email/setAll", filter, destroy: true}]);
		});

		it("Moves them to a mailbox", async () => {
			open(0);
			const move = item("Move to");
			await click(item("Archive", move.menu as Menu));
			expect(setAllCalls).to.deep.equal([{method: "Email/setAll", filter, update: {mailboxIds: {"12": true}}}]);
		});

		it("Changes only the row of the menu when it isn't selected", async () => {
			open(2);
			await click(item("Mark as unread"));
			expect(setAllCalls).to.deep.equal([]);
			expect(updates.map(u => u.id)).to.deep.equal(["3"]);
		});
	});

	it("Doesn't show without a row", () => {
		expect(open(9)).to.equal(false);
	});
});
