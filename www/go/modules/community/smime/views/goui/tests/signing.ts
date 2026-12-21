import {expect} from "chai";
import {Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {findUntrusted, SigningPlugin, untrustedQuestion} from "../script/signing.js";

describe("signing", () => {
	const certificates = [
		{id: "1", email: "bob@example.com", problem: null},
		{id: "2", email: "carol@example.com", problem: "The certificate expired on 1-1-2026."}
	];
	let calls: {method: string, params: any}[] = [];
	let confirms = 0;
	const jmap = client.jmap, confirm = Window.confirm;

	beforeEach(() => {
		calls = [];
		confirms = 0;
		(client as any).jmap = async (method: string, params: any) => {
			calls.push({method, params});
			if (method === "SmimePublicCertificate/query") {
				return {ids: certificates.filter(c => params.filter.email.includes(c.email)).map(c => c.id)};
			}
			return {list: certificates.filter(c => params.ids.includes(c.id))};
		};
		(Window as any).confirm = async () => {
			confirms++;
			return true;
		};
	});

	afterEach(() => {
		(client as any).jmap = jmap;
		(Window as any).confirm = confirm;
	});

	describe("findUntrusted", () => {
		it("Finds the certificates of the recipients with a problem in one query", async () => {
			const untrusted = await findUntrusted(["Bob@Example.com", "carol@example.com", "carol@example.com", "dave@example.com"]);
			expect(untrusted).to.deep.equal([{email: "carol@example.com", problem: "The certificate expired on 1-1-2026."}]);
			expect(calls[0].params.filter.email).to.deep.equal(["bob@example.com", "carol@example.com", "dave@example.com"]);
		});
	});

	describe("untrustedQuestion", () => {
		it("Escapes the address and the problem", () => {
			const html = untrustedQuestion([{email: "<i>x</i>@example.com", problem: "Issued by <b>Evil</b>"}]);
			expect(html).to.contain("&lt;i&gt;x&lt;/i&gt;@example.com");
			expect(html).to.contain("Issued by &lt;b&gt;Evil&lt;/b&gt;");
		});
	});

	describe("beforeSend", () => {
		const recipients = {to: [{email: "bob@example.com"}], cc: [{email: "carol@example.com"}], bcc: []};

		it("Doesn't ask without encrypting", async () => {
			expect(await new SigningPlugin().beforeSend(recipients)).to.equal(true);
			expect(calls).to.deep.equal([]);
		});

		it("Asks once for the same certificates", async () => {
			const plugin = new SigningPlugin();
			(plugin as any).encrypt = true;
			expect(await plugin.beforeSend(recipients)).to.equal(true);
			expect(await plugin.beforeSend(recipients)).to.equal(true);
			expect(confirms).to.equal(1);
		});

		it("Doesn't send when the user says no", async () => {
			(Window as any).confirm = async () => false;
			const plugin = new SigningPlugin();
			(plugin as any).encrypt = true;
			expect(await plugin.beforeSend(recipients)).to.equal(false);
		});
	});
});
