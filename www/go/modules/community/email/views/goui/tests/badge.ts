import {expect} from "chai";
import {main} from "@intermesh/groupoffice-core";
import {mailboxDS} from "../script/Index.js";
import {showUnreadBadge, unreadInInboxes} from "../script/badge.js";

describe("Unread badge", () => {
	const saved: Record<string, any> = {};
	let filters: any[];

	beforeEach(() => {
		Object.assign(saved, {query: mailboxDS.query, get: mailboxDS.get, badge: main.setPanelBadge});
		filters = [];
		(mailboxDS as any).query = async (q: any) => {
			filters.push(q.filter);
			return {ids: ["1", "2"]};
		};
		(mailboxDS as any).get = async () => ({list: [{id: "1", unreadEmails: 3}, {id: "2", unreadEmails: 4}]});
	});

	afterEach(() => {
		Object.assign(mailboxDS, {query: saved.query, get: saved.get});
		(main as any).setPanelBadge = saved.badge;
	});

	it("Counts the unread messages of the inboxes of all accounts", async () => {
		expect(await unreadInInboxes()).to.equal(7);
		expect(filters).to.deep.equal([{role: "inbox"}]);
	});

	it("Shows the count on the panel, and no badge without unread messages", async () => {
		const badges: [string, number | undefined][] = [];
		(main as any).setPanelBadge = (id: string, count: number | undefined) => badges.push([id, count]);
		await showUnreadBadge("mail");
		(mailboxDS as any).get = async () => ({list: [{id: "1", unreadEmails: 0}, {id: "2", unreadEmails: 0}]});
		await showUnreadBadge("mail");
		expect(badges).to.deep.equal([["mail", 7], ["mail", undefined]]);
	});
});
