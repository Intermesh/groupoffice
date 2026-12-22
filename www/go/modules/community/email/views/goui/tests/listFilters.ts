import {expect} from "chai";
import {listFilters, ListState} from "../script/listFilters.js";

describe("listFilters", () => {
	const state = (changes: Partial<ListState> = {}): ListState =>
		({mailboxId: "7", accountId: "1", allMailboxes: false, unread: false, flagged: false, hasAttachment: false, ...changes});

	it("Lists the opened mailbox", () => {
		expect(listFilters(state())).to.deep.equal(
			{mailbox: {inMailbox: "7"}, search: undefined, label: undefined, unread: undefined, flagged: undefined, hasAttachment: undefined});
	});

	it("Searches the index or the bodies of the opened mailbox", () => {
		expect(listFilters(state({search: {text: "invoice"}})).search).to.deep.equal({operator: "OR", conditions: [
			{text: "invoice"},
			{inMailbox: "7", body: "invoice"}
		]});
	});

	it("Searches the bodies of all mailboxes of an account with a full-text index", () => {
		const filters = listFilters(state({search: {text: "invoice"}, allMailboxes: true, fullTextSearch: true}));
		expect(filters.mailbox).to.deep.equal({emailAccountId: "1"});
		expect(filters.search.conditions[1]).to.deep.equal({emailAccountId: "1", body: "invoice"});
	});

	it("Searches only the index of all mailboxes without a full-text index, and the bodies of one mailbox", () => {
		const all = listFilters(state({search: {text: "invoice"}, allMailboxes: true}));
		expect(all.mailbox).to.deep.equal({emailAccountId: "1"});
		expect(all.search).to.deep.equal({text: "invoice"});
		expect(listFilters(state({search: {text: "invoice"}})).search.conditions[1]).to.deep.equal({inMailbox: "7", body: "invoice"});
	});

	it("Lists the opened mailbox again without a search, also with all mailboxes on", () => {
		expect(listFilters(state({allMailboxes: true})).mailbox).to.deep.equal({inMailbox: "7"});
	});

	it("Searches only the index without bodies, like after a body search failed", () => {
		expect(listFilters(state({search: {text: "invoice"}}), false).search).to.deep.equal({text: "invoice"});
	});

	it("Searches the messages from a sender in the index", () => {
		expect(listFilters(state({search: {from: "anne@example.com"}, allMailboxes: true}))).to.deep.include({
			mailbox: {emailAccountId: "1"},
			search: {from: "anne@example.com"}
		});
	});

	it("Filters unread, flagged, with attachments and a label together", () => {
		expect(listFilters(state({unread: true, flagged: true, hasAttachment: true, label: "$label1"}))).to.deep.include({
			label: {hasKeyword: "$label1"},
			unread: {notKeyword: "$seen"},
			flagged: {hasKeyword: "$flagged"},
			hasAttachment: {hasAttachment: true}
		});
	});

	describe("advanced search", () => {
		it("Has every field that was filled in, and all have to match", () => {
			const search = listFilters(state({search: {advanced: {
				subject: " invoice ", from: "alice", to: "", cc: "bob", body: "total",
				after: "2026-12-01T00:00:00Z", before: "2026-12-21T22:59:59Z",
				seen: false, flagged: true, answered: undefined, label: "$label1", hasAttachment: true
			}}})).search;
			expect(search).to.deep.equal({operator: "AND", conditions: [
				{subject: "invoice"},
				{from: "alice"},
				{cc: "bob"},
				{inMailbox: "7", body: "total"},
				{after: "2026-12-01T00:00:00Z"},
				{before: "2026-12-21T22:59:59Z"},
				{notKeyword: "$seen"},
				{hasKeyword: "$flagged"},
				{hasKeyword: "$label1"},
				{hasAttachment: true}
			]});
		});

		it("Is one condition for one field, and none for an empty search", () => {
			expect(listFilters(state({search: {advanced: {answered: true}}})).search).to.deep.equal({hasKeyword: "$answered"});
			expect(listFilters(state({search: {advanced: {subject: " "}}})).search).to.equal(undefined);
		});

		it("Searches the bodies of all mailboxes only with a full-text index", () => {
			const advanced = {subject: "invoice", body: "total"};
			expect(listFilters(state({search: {advanced}, allMailboxes: true})).search).to.deep.equal({subject: "invoice"});
			expect(listFilters(state({search: {advanced}, allMailboxes: true, fullTextSearch: true})).search).to.deep.equal({operator: "AND", conditions: [
				{subject: "invoice"},
				{emailAccountId: "1", body: "total"}
			]});
			expect(listFilters(state({search: {advanced}}), false).search).to.deep.equal({subject: "invoice"}, "after a body search failed");
		});
	});
});
