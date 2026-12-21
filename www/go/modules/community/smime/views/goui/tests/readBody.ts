import {expect} from "chai";
import {Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {originals, smimeReader} from "../script/reader.js";
import {SigningPlugin} from "../script/signing.js";

describe("readBody", () => {
	const encrypted = {htmlBody: [], attachments: [{type: "application/pkcs7-mime"}]};
	const signed = {htmlBody: [{type: "text/plain"}], attachments: [{type: "application/pkcs7-signature"}]};
	const decrypted = {htmlBody: [{type: "text/plain", partId: "1"}], attachments: [], bodyValues: {"1": {value: "Secret"}}};
	const jmap = client.jmap, prompt = Window.prompt, error = Window.error;
	let passwords: (string | undefined)[] = [];
	let prompts: (string | undefined)[] = [];

	/**
	 * openEmail with a certificate whose password is "right"
	 */
	beforeEach(() => {
		passwords = [];
		(client as any).jmap = async (_method: string, params: any) => {
			passwords.push(params.password);
			if (params.password === "right") {
				return {isEncrypted: true, signature: null, email: decrypted, error: null};
			}
			const type = params.password === undefined ? "smimePasswordRequired" : "smimeWrongPassword";
			return {isEncrypted: null, signature: null, email: null, error: {type, description: type}};
		};
		(Window as any).prompt = async () => prompts.shift();
		(Window as any).error = async () => {};
	});

	afterEach(() => {
		(client as any).jmap = jmap;
		(Window as any).prompt = prompt;
		(Window as any).error = error;
	});

	it("Asks for the password until it's right", async () => {
		prompts = ["wrong", "right"];
		expect(await smimeReader.readBody("7", encrypted)).to.deep.equal(decrypted);
		expect(passwords).to.deep.equal([undefined, "wrong", "right"]);
		expect(originals.get("7")).to.deep.equal({encrypted: true, signed: false});
	});

	it("Gives nothing when the user cancels", async () => {
		prompts = [undefined];
		expect(await smimeReader.readBody("8", encrypted)).to.equal(undefined);
	});

	it("Uses a signed message as it is when its signature can't be read", async () => {
		(client as any).jmap = async () => ({isEncrypted: false, signature: null, email: null, error: {type: "smimeInvalid", description: "x"}});
		expect(await smimeReader.readBody("9", signed)).to.equal(signed);
	});

	it("Encrypts an answer to an encrypted message", async () => {
		originals.set("10", {encrypted: true, signed: true});
		(client as any).jmap = async () => ({ids: ["1"]});
		const plugin = new SigningPlugin();
		plugin.setOriginal("10");
		plugin.setIdentity({id: "1", emailAccountId: "2"}, {id: "2", permissionLevel: 50, smime: {alwaysSign: false}});
		await new Promise(resolve => setTimeout(resolve, 0));
		expect(plugin.submissionProperties()).to.deep.equal({smime: {sign: true, encrypt: true}});
	});
});

describe("readParsed", () => {
	const jmap = client.jmap;
	afterEach(() => {
		(client as any).jmap = jmap;
	});

	it("Shows a signed message with its signature, as Email/parse read it", async () => {
		const signed = {htmlBody: [{type: "text/plain"}], attachments: [{type: "application/pkcs7-signature"}]};
		let params: any;
		(client as any).jmap = async (_method: string, p: any) => {
			params = p;
			return {isEncrypted: false, email: null, signature: {isValid: true, isIntact: true, signerIsSender: true, senderEmail: "bob@example.com", isRevoked: false, certificate: null, emailAddresses: ["bob@example.com"], name: null, issuer: null, validFrom: null, validUntil: null, error: null}, error: null};
		};
		const result = await smimeReader.readParsed("blob1", () => {}, signed);
		expect(params.blobId).to.equal("blob1");
		expect(result.email).to.equal(signed);
		expect(result.banner!.cls).to.contain("smime-valid");
	});

	it("Asks for the password of the account and opens it again with it", async () => {
		const encrypted = {htmlBody: [], attachments: [{type: "application/pkcs7-mime"}]};
		const decrypted = {htmlBody: [{type: "text/plain", partId: "1"}], attachments: [], bodyValues: {"1": {value: "Secret"}}};
		const calls: any[] = [];
		(client as any).jmap = async (_method: string, p: any) => {
			calls.push(p);
			return p.password === "right" ?
				{isEncrypted: true, signature: null, email: decrypted, error: null} :
				{isEncrypted: null, signature: null, email: null, error: {type: "smimePasswordRequired", description: "Enter the password", emailAccountId: "3"}};
		};
		let reloaded = false;
		const locked = await smimeReader.readParsed("blob2", () => reloaded = true, encrypted);
		expect(locked.email).to.equal(undefined);
		locked.banner!.render(document.body);
		const input = locked.banner!.el.querySelector<HTMLInputElement>("input[type=password]")!;
		input.value = "right";
		input.dispatchEvent(new Event("input"));
		input.dispatchEvent(new Event("change"));
		locked.banner!.el.querySelector<HTMLButtonElement>("button")!.click();
		expect(reloaded).to.equal(true);

		const opened = await smimeReader.readParsed("blob2", () => {}, encrypted);
		expect(calls[1]).to.include({blobId: "blob2", password: "right", emailAccountId: "3"});
		expect(opened.email).to.equal(decrypted);
	});
});
