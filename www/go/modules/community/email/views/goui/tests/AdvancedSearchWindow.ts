import {expect} from "chai";
import {AdvancedSearchWindow, fromForm, toForm} from "../script/AdvancedSearchWindow.js";
import {AdvancedSearch} from "../script/listFilters.js";

describe("AdvancedSearchWindow", () => {
	it("Has only the fields that were filled in", () => {
		expect(fromForm({subject: " invoice ", from: "", to: "bob", cc: "", body: "", received: undefined,
			seen: "", flagged: "yes", answered: "no", label: "", hasAttachment: false}))
			.to.deep.equal({subject: "invoice", to: "bob", flagged: true, answered: false});
		expect(fromForm(toForm({}))).to.deep.equal({});
	});

	it("Searches from the start of the first day until the start of the day after the last one, in the time zone of the user", () => {
		const day = (y: number, m: number, d: number) => new Date(y, m - 1, d).toISOString().replace(/\.\d{3}Z$/, "Z");
		const search = fromForm({received: "2026-12-01..2026-12-31"});
		expect(search).to.deep.equal({after: day(2026, 12, 1), before: day(2027, 1, 1)});
		expect(toForm(search).received).to.equal("2026-12-01..2026-12-31");

		expect(fromForm({received: ">=2026-12-01"})).to.deep.equal({after: day(2026, 12, 1)});
		expect(toForm({after: day(2026, 12, 1)}).received).to.equal(">=2026-12-01");
		// the field gives the day after the last one
		expect(fromForm({received: "<2026-12-22"})).to.deep.equal({before: day(2026, 12, 22)});
		expect(toForm({before: day(2026, 12, 22)}).received).to.equal("<2026-12-22");
		expect(toForm({}).received).to.equal(undefined);
	});

	it("Opens with the search of the list, searches it again and resets it", () => {
		const searched: [AdvancedSearch | undefined, boolean][] = [];
		const advanced: AdvancedSearch = {from: "alice", seen: false, label: "$label1", hasAttachment: true};
		const config = {
			search: advanced, allMailboxes: true, fullTextSearch: false,
			labels: [{keyword: "$label1", name: "Important", color: "FF5959"}],
			onSearch: (search: AdvancedSearch | undefined, all: boolean) => searched.push([search, all])
		};
		// not shown: jsdom can't place a window
		const open = () => Object.assign(new AdvancedSearchWindow(config as any), {close: () => {}});
		let win = open();
		expect((win as any).form.value).to.include({from: "alice", seen: "no", label: "$label1", hasAttachment: true});
		(win as any).search();
		win = open();
		(win as any).reset();
		expect(searched).to.deep.equal([[advanced, true], [undefined, true]]);
	});
});
