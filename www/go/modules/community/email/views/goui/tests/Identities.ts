import {expect} from "chai";
import {Button, TextField} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {EmailAccount, Identity, identityDS} from "../script/Index.js";
import {IdentitiesPanel, IdentityWindow} from "../script/Identities.js";

describe("Identities", () => {
	const saved: Record<string, any> = {};
	const account = {id: "5", username: "jane"} as EmailAccount;
	const identity = (id: string, email: string, changes: Partial<Identity> = {}) => ({
		id, emailAccountId: "5", name: "Jane", email, textSignature: "", isDefault: false, mayDelete: true, ...changes
	} as Identity);
	let calls: [string, any][];
	let mayChangeIdentities: boolean;

	beforeEach(() => {
		calls = [];
		mayChangeIdentities = true;
		Object.assign(saved, {
			jmap: client.jmap, query: identityDS.query, get: identityDS.get, update: identityDS.update, create: identityDS.create
		});
		(client as any).jmap = async (method: string, params: any) => {
			calls.push([method, params]);
			return {list: [{id: "5", mayChangeIdentities}]};
		};
		(identityDS as any).query = async (params: any) => {
			calls.push(["query", params]);
			return {ids: ["2", "1", "3"]};
		};
		(identityDS as any).get = async () => ({
			list: [
				identity("2", "sales@example.com"),
				identity("1", "jane@example.com", {isDefault: true, mayDelete: false}),
				identity("3", "info@example.com")
			]
		});
		(identityDS as any).update = async (id: string, changes: any) => calls.push(["update", {id, changes}]);
		(identityDS as any).create = async (values: any) => calls.push(["create", values]);
	});

	afterEach(() => {
		(client as any).jmap = saved.jmap;
		Object.assign(identityDS, {query: saved.query, get: saved.get, update: saved.update, create: saved.create});
	});

	const rows = (panel: IdentitiesPanel) => (panel as any).list.items.getArray();
	const deleteButton = (row: any) => row.items.getArray().find((i: any) => i instanceof Button) as Button;

	it("Lists the default identity first, then by address, and the default one can't be deleted", async () => {
		const panel = new IdentitiesPanel(account);
		await panel.load();

		expect(calls[0]).to.deep.equal(["EmailAccount/get", {ids: ["5"], properties: ["mayChangeIdentities"]}]);
		expect(calls[1]).to.deep.equal(["query", {filter: {emailAccountId: "5"}}]);
		expect(rows(panel).map((r: any) => r.items.get(0).items.get(1).text))
			.to.deep.equal(["jane@example.com", "info@example.com", "sales@example.com"]);
		expect(rows(panel).map((r: any) => deleteButton(r).hidden)).to.deep.equal([true, false, false]);
		expect((panel as any).addButton.hidden).to.equal(false);
	});

	it("Has no add button when the user may not add identities", async () => {
		mayChangeIdentities = false;
		const panel = new IdentitiesPanel(account);
		await panel.load();
		expect((panel as any).addButton.hidden).to.equal(true);
	});

	it("Saves only what changed of an identity, and the address can't be changed without the right", async () => {
		const win = new IdentityWindow(account, identity("2", "sales@example.com"), false);
		(win as any).mask = () => {};
		(win as any).unmask = () => {};
		(win as any).close = () => {};
		expect(win.form.findField<TextField>("email")!.readOnly).to.equal(true);

		win.form.findField("textSignature")!.value = "Regards";
		await (win as any).save();
		expect(calls).to.deep.equal([["update", {id: "2", changes: {textSignature: "Regards"}}]]);
	});

	it("Adds an identity to the account", async () => {
		const win = new IdentityWindow(account, undefined, true);
		(win as any).mask = () => {};
		(win as any).unmask = () => {};
		(win as any).close = () => {};
		win.form.value = {name: " Sales ", email: " sales@example.com ", textSignature: ""};
		await (win as any).save();
		expect(calls).to.deep.equal([["create", {emailAccountId: "5", name: "Sales", email: "sales@example.com", textSignature: ""}]]);
	});
});
