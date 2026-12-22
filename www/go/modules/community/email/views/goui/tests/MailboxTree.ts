import {expect} from "chai";
import {comp, root, State} from "@intermesh/goui";
import {emailAccountDS, mailboxDS} from "../script/Index.js";
import {MailboxTree} from "../script/MailboxTree.js";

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

		const email = {id: "5", mailboxIds: {"10": true}};
		expect(target("mailbox-11", list, drag(email)), "a message into a mailbox").to.deep.equal({emails: [email], mailboxId: "11"});
		expect(target("mailbox-10", list, drag(email)), "into its own mailbox").to.equal(undefined);
		expect(target("mailbox-20", list, drag(email)), "into another account").to.equal(undefined);
		expect(target("mailbox-11", comp(), drag(email)), "from another list").to.equal(undefined);
	});
});
