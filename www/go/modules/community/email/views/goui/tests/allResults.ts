import {expect} from "chai";
import {AllResults} from "../script/allResults.js";
import {EmailGrid} from "../script/EmailGrid.js";
import {Email, emailDS} from "../script/Index.js";

describe("AllResults", () => {
	const saved: Record<string, any> = {};
	let grid: EmailGrid;
	let allResults: AllResults;
	let queries: any[];

	const message = (id: string): Email => ({
		id, threadId: id, emailAccountId: "1", mailboxIds: {"10": true}, keywords: {},
		from: [{name: "Sender", email: "sender@example.com"}], subject: "Subject " + id,
		receivedAt: "2026-12-21T10:00:00Z", hasAttachment: false, permissionLevel: 50
	} as unknown as Email);

	beforeEach(() => {
		queries = [];
		saved.query = emailDS.query;
		(emailDS as any).query = async (params: any) => {
			queries.push(params);
			return {ids: ["1"], total: 120};
		};
		grid = new EmailGrid();
		grid.rowSelectionConfig = {multiSelect: true};
		allResults = new AllResults(grid);
		grid.store.loadData([message("1"), message("2"), message("3")], false);
		grid.store.hasMore = true;
		grid.store.setFilter("search", {text: "invoice"});
	});

	afterEach(() => {
		(emailDS as any).query = saved.query;
	});

	const selectAll = async () => {
		grid.rowSelection!.selectAll();
		await allResults.selectionChanged(grid.rowSelection!.getSelected().length);
	};
	const button = () => allResults.bar.items.get(1) as any;

	it("Offers to select all messages when every loaded row is selected and there are more", async () => {
		grid.rowSelection!.add(grid.store.get(0)!);
		grid.rowSelection!.add(grid.store.get(1)!);
		await allResults.selectionChanged(2);
		expect(allResults.bar.hidden).to.equal(true, "not all rows");

		await selectAll();
		expect(allResults.bar.hidden).to.equal(false);
		expect(button().text).to.equal("Select all 120 messages");
		expect(queries).to.deep.equal([{filter: {text: "invoice"}, limit: 1, calculateTotal: true}]);
		expect(allResults.get()).to.equal(undefined, "not before the click");

		button().handler(button());
		expect(allResults.get()).to.deep.equal({filter: {text: "invoice"}, total: 120});
		expect(button().text).to.equal("Clear selection");
	});

	it("Doesn't offer it when the list has all messages", async () => {
		grid.store.hasMore = false;
		await selectAll();
		expect(allResults.bar.hidden).to.equal(true);
		expect(queries.length).to.equal(0);
	});

	it("Forgets the selection when the selection changes or the list loads again", async () => {
		await selectAll();
		button().handler(button());
		grid.rowSelection!.clear();
		await allResults.selectionChanged(0);
		expect(allResults.get()).to.equal(undefined);
		expect(allResults.bar.hidden).to.equal(true);

		await selectAll();
		button().handler(button());
		grid.store.fire("beforeload", {append: false} as any);
		expect(allResults.get()).to.equal(undefined);

		await selectAll();
		expect(queries.length).to.equal(2, "counted again after loading");
	});
});
