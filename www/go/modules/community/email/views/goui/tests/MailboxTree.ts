import {expect} from "chai";
import {comp, root, State} from "@intermesh/goui";
import {emailAccountDS, mailboxDS} from "../script/Index.js";
import {compareAccounts, MailboxTree, syncProgressText} from "../script/MailboxTree.js";

describe("MailboxTree", () => {
	const rights = {mayReadItems: true, mayAddItems: true, mayRemoveItems: true, maySetSeen: true, maySetKeywords: true, mayCreateChild: true, mayRename: true, mayDelete: true, maySubmit: true};
	const mailbox = (id: string, emailAccountId: string, name: string, changes: Record<string, any> = {}) => ({
		id, emailAccountId, name, role: null, parentId: null, sortOrder: 0, isSubscribed: true, isFavorite: false,
		favoriteName: null, unreadEmails: 0, myRights: rights, ...changes
	});
	const accounts = [
		{id: "1", username: "anne", syncStatus: "ok", permissionLevel: 50, labels: []},
		{id: "2", username: "bob", syncStatus: "ok", permissionLevel: 50, labels: []}
	];
	const mailboxes = [
		mailbox("10", "1", "Inbox", {role: "inbox", unreadEmails: 3}),
		mailbox("11", "1", "Projects", {isFavorite: true}),
		mailbox("12", "1", "Alpha", {parentId: "11"}),
		mailbox("13", "1", "Beta", {parentId: "12"}),
		mailbox("20", "2", "Inbox", {role: "inbox"})
	];

	const saved: Record<string, any> = {};
	let mailboxTree: MailboxTree;

	// the tree saves its expanded nodes in the state; jsdom-global has no localStorage
	before(() => {
		saved.localStorage = (globalThis as any).localStorage;
		const items = new Map<string, string>();
		(globalThis as any).localStorage = {
			get length() { return items.size; },
			key: (i: number) => [...items.keys()][i] ?? null,
			getItem: (key: string) => items.get(key) ?? null,
			setItem: (key: string, value: string) => { items.set(key, String(value)); },
			removeItem: (key: string) => { items.delete(key); },
			clear: () => { items.clear(); }
		};
	});

	after(() => {
		(globalThis as any).localStorage = saved.localStorage;
	});

	beforeEach(() => {
		Object.assign(saved, {
			accountQuery: emailAccountDS.query, accountGet: emailAccountDS.get,
			mailboxQuery: mailboxDS.query, mailboxGet: mailboxDS.get
		});
		(emailAccountDS as any).query = async () => ({ids: accounts.map(a => a.id)});
		(emailAccountDS as any).get = async () => ({list: accounts});
		(mailboxDS as any).query = async (params: any) =>
			({ids: mailboxes.filter(m => m.emailAccountId == params.filter.emailAccountId).map(m => m.id)});
		(mailboxDS as any).get = async (ids: string[]) => ({list: mailboxes.filter(m => ids.includes(m.id))});
		State.get().removeItem("email-mailboxTree");
	});

	afterEach(() => {
		mailboxTree?.remove();
		Object.assign(emailAccountDS, {query: saved.accountQuery, get: saved.accountGet});
		Object.assign(mailboxDS, {query: saved.mailboxQuery, get: saved.mailboxGet});
		State.get().removeItem("email-mailboxTree");
	});

	const createTree = async () => {
		mailboxTree = new MailboxTree();
		root.items.add(mailboxTree);
		await mailboxTree.load();
		return mailboxTree;
	};
	const texts = () => mailboxTree.tree.store.getArray().map(r => r.text);
	const node = (id: string) => mailboxTree.tree.store.find(r => r.id === id)!;

	it("Updates the rows that changed in place when the structure stays the same", async () => {
		await createTree();
		const rows = () => [...mailboxTree.tree.el.getElementsByClassName("data")];
		const before = rows();
		const inbox = mailboxes[0];
		inbox.unreadEmails = 4;
		try {
			await mailboxTree.reload();
			const after = rows();
			expect(node("mailbox-10").unread).to.equal(4);
			const index = mailboxTree.tree.store.findIndex(r => r.id === "mailbox-10");
			expect(after[index]).to.not.equal(before[index], "the changed row is rendered again");
			expect(after.filter((row, i) => i !== index && row !== before[i])).to.be.empty;
		} finally {
			inbox.unreadEmails = 3;
		}
	});

	it("Loads the tree again when a mailbox was added", async () => {
		await createTree();
		mailboxes.push(mailbox("14", "1", "Gamma"));
		try {
			await mailboxTree.reload();
			expect(texts()).to.include("Gamma");
		} finally {
			mailboxes.pop();
		}
	});

	it("Shows the favourites and the accounts with their mailboxes, expanded", async () => {
		await createTree();
		expect(texts()).to.deep.equal(["Favorites", "Projects", "anne", "Inbox", "Projects", "Alpha", "Beta", "bob", "Inbox"]);
		expect(node("mailbox-10").unread).to.equal(3);
		expect(mailboxTree.accounts["2"].username).to.equal("bob");
		expect(Object.keys(mailboxTree.mailboxes)).to.have.length(5);
	});

	it("Remembers the collapsed nodes", async () => {
		await createTree();
		mailboxTree.tree.collapse(node("mailbox-12"));
		mailboxTree.tree.collapse(node("account-2"));
		mailboxTree.remove();

		await createTree();
		expect(texts()).to.deep.equal(["Favorites", "Projects", "anne", "Inbox", "Projects", "Alpha", "bob"]);
	});

	it("Selects a mailbox in a collapsed folder by expanding its parents", async () => {
		await createTree();
		mailboxTree.tree.collapse(node("account-1"));
		const selected: string[] = [];
		mailboxTree.on("mailboxselect", ({mailbox}) => selected.push(mailbox.id));

		expect(await mailboxTree.select("13")).to.equal(true);
		expect(selected).to.deep.equal(["13"]);
		expect(mailboxTree.selectedNode()).to.deep.include({accountId: "1"});
		expect(mailboxTree.selectedNode().mailbox?.name).to.equal("Beta");

		expect(await mailboxTree.select("99")).to.equal(false);
	});

	it("Allows a drop of a mailbox or messages only where it's allowed", async () => {
		await createTree();
		const list = comp();
		mailboxTree.messageList = list;
		const drag = (...records: any[]) => ({selectedRowIndexes: records.map(record => ({record}))});
		const target = (id: string, source: any, data: any) => (mailboxTree as any).dropTarget(node(id), source, data);
		const tree = mailboxTree.tree;

		expect(target("mailbox-10", tree, drag(node("mailbox-11"))), "into another mailbox")
			.to.deep.include({parentId: "10"});
		expect(target("mailbox-13", tree, drag(node("mailbox-11"))), "into its own child").to.equal(undefined);
		expect(target("account-1", tree, drag(node("mailbox-10"))), "a mailbox with a role").to.equal(undefined);
		expect(target("account-2", tree, drag(node("mailbox-11"))), "into another account").to.equal(undefined);
		expect(target("favorites", tree, drag(node("mailbox-12"))), "into the favourites").to.equal(undefined);

		const email = {id: "5", emailAccountId: "1", mailboxIds: {"10": true}};
		expect(target("mailbox-11", list, drag(email)), "a message into a mailbox").to.deep.equal({emails: [email], mailboxId: "11"});
		expect(target("mailbox-10", list, drag(email)), "into its own mailbox").to.equal(undefined);
		expect(target("mailbox-20", list, drag(email)), "into another account the user may use").to.deep.equal({emails: [email], mailboxId: "20"});
		mailboxTree.accounts["2"].permissionLevel = 10;
		expect(target("mailbox-20", list, drag(email)), "into another account the user may only read").to.equal(undefined);
		mailboxTree.accounts["2"].permissionLevel = 50;
		expect(target("mailbox-11", comp(), drag(email)), "from another list").to.equal(undefined);
	});

	it("Orders the accounts the user placed first, then the others in the order they were added", () => {
		const account = (id: string, sortOrder: number | null) => ({id, sortOrder} as any);
		const list = [account("3", null), account("1", null), account("4", 2), account("2", 1)];
		expect(list.sort(compareAccounts).map(a => a.id)).to.deep.equal(["2", "4", "1", "3"]);
	});

	it("Moves an account up and down, and onto another account, saving only the places that changed", async () => {
		const updates: [string, any][] = [];
		saved.accountUpdate = emailAccountDS.update;
		(emailAccountDS as any).update = async (id: string, changes: any) => updates.push([id, changes]);
		try {
			accounts.push({id: "3", username: "carol", syncStatus: "ok", permissionLevel: 10, labels: [], sortOrder: null} as any);
			await createTree();
			expect(texts().filter(t => ["anne", "bob", "carol"].includes(t as string))).to.deep.equal(["anne", "bob", "carol"]);

			(mailboxTree as any).menuNode = {accountId: "2"};
			await (mailboxTree as any).moveAccount(-1);
			expect(updates).to.deep.equal([["2", {sortOrder: 1}], ["1", {sortOrder: 2}], ["3", {sortOrder: 3}]]);

			// with the places saved, only the two that swap change
			Object.assign(mailboxTree.accounts["1"], {sortOrder: 2});
			Object.assign(mailboxTree.accounts["2"], {sortOrder: 1});
			Object.assign(mailboxTree.accounts["3"], {sortOrder: 3});
			updates.length = 0;
			(mailboxTree as any).menuNode = {accountId: "1"};
			await (mailboxTree as any).moveAccount(1);
			expect(updates).to.deep.equal([["3", {sortOrder: 2}], ["1", {sortOrder: 3}]]);

			// a reader drags an account too: the order is their own
			const target = (mailboxTree as any).dropTarget(node("account-1"), mailboxTree.tree, {selectedRowIndexes: [{record: node("account-3")}]});
			expect(target).to.deep.equal({accountOrder: ["2", "3", "1"]});
			expect((mailboxTree as any).dropTarget(node("mailbox-10"), mailboxTree.tree, {selectedRowIndexes: [{record: node("account-3")}]}),
				"an account into a mailbox").to.equal(undefined);
		} finally {
			accounts.pop();
			accounts.forEach(a => delete (a as any).sortOrder);
			(emailAccountDS as any).update = saved.accountUpdate;
		}
	});

	it("Has Mark all as read for a mailbox with unread messages, and Empty only for the trash and spam", async () => {
		await createTree();
		const t = mailboxTree as any;
		const shown = (id: string) => {
			t.updateMailboxMenu(node(id));
			return {markRead: !t.markReadButton.hidden, empty: !t.emptyButton.hidden};
		};
		expect(shown("mailbox-10")).to.deep.equal({markRead: true, empty: false});
		expect(shown("mailbox-11")).to.deep.equal({markRead: false, empty: false});

		const inbox = mailboxTree.mailboxes["10"] as any;
		Object.assign(inbox, {role: "trash", totalEmails: 5});
		try {
			expect(shown("mailbox-10")).to.deep.equal({markRead: true, empty: true});
			inbox.totalEmails = 0;
			expect(shown("mailbox-10").empty, "an empty trash").to.equal(false);
		} finally {
			Object.assign(inbox, {role: "inbox", totalEmails: undefined});
		}
	});

	it("Shows how far the first sync of an account is", () => {
		expect(syncProgressText({indexed: 50, total: 200}).text).to.equal("25%");
		// not 100% while it isn't complete, and no division by zero before the mailboxes were counted
		expect(syncProgressText({indexed: 1999, total: 2000}).text).to.equal("99%");
		expect(syncProgressText({indexed: 0, total: 0}).text).to.equal("0%");
		expect(syncProgressText({indexed: 50, total: 200}).title).to.contain("50").and.contain("200");
	});
});
