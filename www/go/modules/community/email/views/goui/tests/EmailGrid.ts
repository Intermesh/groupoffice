import {expect} from "chai";
import {DateTime, Format} from "@intermesh/goui";
import {dayOf, EmailGrid} from "../script/EmailGrid.js";
import {emailDS, threadDS} from "../script/Index.js";

describe("EmailGrid", () => {
	const saved: Record<string, any> = {};
	let grid: EmailGrid;

	/** A date this many days ago, at noon in the time zone of the user */
	const daysAgo = (days: number, hour = 12) => {
		const date = new DateTime().toTimezone(Format.timezone);
		date.setHours(hour, 0, 0);
		return date.addDays(-days).format("c");
	};
	const message = (id: string, receivedAt: string) => ({
		id, threadId: id, emailAccountId: "1", mailboxIds: {"1": true}, keywords: {"$seen": true},
		from: [{name: "Sender " + id, email: id + "@example.com"}], subject: "Subject " + id, preview: "Preview " + id,
		receivedAt, hasAttachment: false, permissionLevel: 50
	});

	beforeEach(async () => {
		const emails = [message("1", daysAgo(0, 13)), message("2", daysAgo(0, 9)), message("3", daysAgo(1))];
		Object.assign(saved, {
			query: emailDS.query, get: emailDS.get, getState: emailDS.getState, threadSingle: threadDS.single,
			matchMedia: (window as any).matchMedia, observer: (globalThis as any).IntersectionObserver
		});
		(emailDS as any).query = async () => ({ids: emails.map(e => e.id), total: emails.length});
		(emailDS as any).get = async (ids: string[]) => ({list: emails.filter(e => ids.includes(e.id)), notFound: []});
		(emailDS as any).getState = async () => "1";
		(threadDS as any).single = async (id: string) => ({id, emailIds: [id]});
		// jsdom has no media queries: "all" matches, the media query of a phone doesn't
		(window as any).matchMedia = (query: string) => ({matches: query === "all", addEventListener() {}, removeEventListener() {}});
		// nor IntersectionObserver, which the table uses to size its columns once it's visible
		(globalThis as any).IntersectionObserver = class {
			observe() {}
			unobserve() {}
			disconnect() {}
		};

		grid = new EmailGrid();
		grid.render(document.body);
		await grid.store.load();
	});

	afterEach(() => {
		grid.remove();
		Object.assign(emailDS, {query: saved.query, get: saved.get, getState: saved.getState});
		(threadDS as any).single = saved.threadSingle;
		(window as any).matchMedia = saved.matchMedia;
		(globalThis as any).IntersectionObserver = saved.observer;
	});

	const headings = () => Array.from(grid.el.querySelectorAll<HTMLElement>("tr.group th")).map(th => th.innerText || th.textContent);

	it("Groups the messages by the day they were received", () => {
		expect(headings()).to.deep.equal(["Today", "Yesterday"]);
		expect(grid.el.querySelectorAll("tr.data").length).to.equal(3);
	});

	it("Shows compact rows, or a table on a large screen", () => {
		expect(grid.isCompact()).to.equal(true);
		// jsdom keeps innerText as a property of the element that a component sets it on
		const lines = Array.from(grid.el.querySelectorAll<HTMLElement>(".compact-cell *")).map(e => e.innerText);
		expect(lines).to.include("Preview 1");
		grid.view = "table";
		expect(grid.isCompact()).to.equal(false);
		expect(grid.el.querySelector(".compact-cell")).to.equal(null);
		expect(headings()).to.deep.equal(["Today", "Yesterday"], "The table is grouped too");
	});

	it("Shows the number of messages of a conversation in a compact row", async () => {
		(threadDS as any).single = async (id: string) => ({id, emailIds: id == "1" ? ["1", "7", "8"] : [id]});
		await grid.store.load();
		// in the cell of the icons, as HTML of the renderer
		const counts = () => Array.from(grid.el.querySelectorAll<HTMLElement>(".compact-cell .email-status .email-thread-count")).map(e => e.textContent);
		expect(counts()).to.deep.equal(["3"]);

		// a list that isn't grouped by conversation
		grid.findColumnById("thread")!.hidden = true;
		await grid.store.load();
		expect(counts()).to.deep.equal([]);
	});

	it("Isn't grouped when it's sorted by something else than the date", async () => {
		grid.store.sort = [{property: "subject", isAscending: true}];
		await grid.store.load();
		expect(headings()).to.deep.equal([]);
	});

	it("Shows the labels of the account on the messages", async () => {
		grid.labels = [{keyword: "$label1", name: "Important", color: "FF5959"}, {keyword: "$label2", name: "<b>Later</b>", color: "x"}];
		grid.view = "table";
		const record = grid.store.get(0)!;
		grid.store.loadData([{...record, keywords: {"$seen": true, "$label1": true, "$label2": true}}], false);
		const chips = Array.from(grid.el.querySelectorAll<HTMLElement>(".email-label-chip"));
		expect(chips.map(c => c.innerText)).to.deep.equal(["Important", "<b>Later</b>"], "as text");
		expect(chips.map(c => c.style.getPropertyValue("--email-label-color"))).to.deep.equal(["#FF5959", ""]);
	});

	it("Takes the day in the time zone of the user", () => {
		expect(dayOf(daysAgo(0, 0))).to.equal(new DateTime().toTimezone(Format.timezone).format("Y-m-d"));
	});
});
