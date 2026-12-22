import {expect} from "chai";
import {Button, Window} from "@intermesh/goui";
import {EmailAccount, emailAccountDS, EmailLabel} from "../script/Index.js";
import {LabelsPanel, LabelWindow} from "../script/Labels.js";

describe("Labels", () => {
	const saved: Record<string, any> = {};
	const labels: EmailLabel[] = [
		{keyword: "$label2", name: "Later", color: "7A7AFF"},
		{keyword: "$label1", name: "Urgent", color: "FF5959"}
	];
	let permissionLevel: number;
	let updates: any[];
	let confirmed: boolean;

	beforeEach(() => {
		permissionLevel = 30;
		updates = [];
		confirmed = true;
		Object.assign(saved, {single: emailAccountDS.single, update: emailAccountDS.update, confirm: Window.confirm});
		(emailAccountDS as any).single = async (id: string) => ({id, labels, permissionLevel} as unknown as EmailAccount);
		(emailAccountDS as any).update = async (id: string, changes: any) => updates.push({id, ...changes});
		(Window as any).confirm = async () => confirmed;
	});

	afterEach(() => {
		Object.assign(emailAccountDS, {single: saved.single, update: saved.update});
		(Window as any).confirm = saved.confirm;
	});

	const panel = async () => {
		const p = new LabelsPanel({id: "5"} as EmailAccount);
		await p.load();
		return p;
	};
	const rows = (p: LabelsPanel) => (p as any).list.items.getArray();
	const deleteButton = (row: any) => row.items.getArray().find((i: any) => i instanceof Button) as Button;

	it("Lists the labels; only who may change the account adds and deletes them", async () => {
		let p = await panel();
		expect(rows(p).map((r: any) => r.items.get(1).text)).to.deep.equal(["Later", "Urgent"]);
		expect((p as any).addButton.hidden).to.equal(false);
		expect(deleteButton(rows(p)[0]).hidden).to.equal(false);

		permissionLevel = 10;
		p = await panel();
		expect((p as any).addButton.hidden).to.equal(true);
		expect(deleteButton(rows(p)[0]).hidden).to.equal(true);
	});

	it("Deletes a label by saving the others", async () => {
		const p = await panel();
		await (p as any).delete(labels[0]);
		expect(updates).to.deep.equal([{id: "5", labels: [labels[1]]}]);

		confirmed = false;
		await (p as any).delete(labels[0]);
		expect(updates).to.have.length(1);
	});

	it("Changes a label and adds one without a keyword", async () => {
		const p = await panel();
		await (p as any).save([{...labels[0], name: "Today"}, labels[1], {name: "New", color: "59BD59"}]);
		expect(updates[0].labels).to.deep.equal([
			{keyword: "$label2", name: "Today", color: "7A7AFF"},
			labels[1],
			{name: "New", color: "59BD59"}
		]);
	});

	it("The window gives the trimmed name and the colour in capitals", async () => {
		let given: string[] = [];
		const win = Object.assign(new LabelWindow(undefined, async (name, color) => {
			given = [name, color];
			return true;
		}), {close: () => {}});
		expect(win.form.value).to.deep.equal({name: "", color: "7A7AFF"});
		win.form.value = {name: " Waiting ", color: "59bd59"};
		await (win as any).submit();
		expect(given).to.deep.equal(["Waiting", "59BD59"]);
	});
});
