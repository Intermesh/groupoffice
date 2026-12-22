import {expect} from "chai";
import {Window} from "@intermesh/goui";
import {client, entities, modules} from "@intermesh/groupoffice-core";
import {AccountWindow} from "../script/AccountWindow.js";
import {EmailAccount, emailAccountDS} from "../script/Index.js";

describe("AccountWindow", () => {
	const saved: Record<string, any> = {};
	let calls: [string, any][];
	let responses: Record<string, any>;
	let closed: boolean;

	before(() => {
		// the entities of the registered modules get their server info after the login
		entities.init();
	});

	beforeEach(() => {
		calls = [];
		closed = false;
		responses = {
			"EmailAccount/set": {created: {account: {id: "5"}}},
			"Identity/set": {created: {identity: {id: "9"}}},
			"EmailTemplate/query": {ids: []},
			"EmailTemplate/get": {list: []}
		};
		Object.assign(saved, {jmap: client.jmap, isAvailable: modules.isAvailable, updateFromServer: emailAccountDS.updateFromServer});
		(client as any).jmap = async (method: string, params: any) => {
			calls.push([method, params]);
			return responses[method];
		};
		// the "Change accounts" right
		(modules as any).isAvailable = () => true;
		(emailAccountDS as any).updateFromServer = async () => {};
	});

	afterEach(() => {
		(client as any).jmap = saved.jmap;
		(modules as any).isAvailable = saved.isAvailable;
		(emailAccountDS as any).updateFromServer = saved.updateFromServer;
	});

	const newWindow = () => {
		const win = new AccountWindow();
		// the mask needs a rendered window
		(win as any).mask = () => {};
		(win as any).unmask = () => {};
		(win as any).internalClose = () => {
			closed = true;
		};
		(win as any).identityField.value = {name: "Jane Doe", email: " jane@example.com "};
		(win as any).passwordField.value = "secret";
		return win;
	};

	const detected = (changes: Record<string, any> = {}) => ({
		found: true, source: "autoconfig", host: "imap.example.com", port: 993, imapEncryption: "ssl", username: "jane",
		smtpHost: "smtp.example.com", smtpPort: 587, smtpEncryption: "tls", smtpUsername: "jane",
		imapLogin: "ok", imapError: null, smtpLogin: "ok", smtpError: null, ...changes
	});

	it("Creates the account and its identity right away when the server logs in with the detected settings", async () => {
		responses["EmailAccount/detect"] = detected();
		const win = newWindow();
		await (win as any).detect();

		expect(calls[0]).to.deep.equal(["EmailAccount/detect", {email: "jane@example.com", password: "secret"}]);
		const account = calls.find(c => c[0] == "EmailAccount/set")![1].create.account;
		expect(account).to.include({
			host: "imap.example.com", port: 993, imapEncryption: "ssl", username: "jane", password: "secret",
			smtpHost: "smtp.example.com", smtpPort: 587, smtpEncryption: "tls", forceSmtpLogin: true
		});
		// the SMTP server takes the IMAP login, so the account doesn't need one of its own
		expect(account).not.to.have.property("smtpUsername");
		expect(account).not.to.have.property("smtpPassword");
		expect(calls.map(c => c[0])).not.to.include("EmailAccount/verify", "the detect step checked the logins already");
		expect(account).not.to.have.property("identity");
		expect(calls.find(c => c[0] == "Identity/set")![1]).to.deep.equal({
			create: {identity: {emailAccountId: "#account", name: "Jane Doe", email: "jane@example.com"}}
		});
		expect(closed).to.equal(true);
	});

	it("Shows the server settings when the password is refused, and saves nothing", async () => {
		responses["EmailAccount/detect"] = detected({imapLogin: "refused", imapError: "NO [AUTHENTICATIONFAILED]", smtpLogin: null});
		const win = newWindow();
		await (win as any).detect();

		expect(calls.map(c => c[0])).not.to.include("EmailAccount/set");
		expect(closed).to.equal(false);
		expect((win as any).notice.hidden).to.equal(false);
		expect((win as any).notice.text).to.contain("NO [AUTHENTICATIONFAILED]");
		expect(win.form.findField("host")!.value).to.equal("imap.example.com");
		expect((win as any).step).to.equal("settings");
	});

	it("Sends without a login when the SMTP server needs none", async () => {
		responses["EmailAccount/detect"] = detected({smtpUsername: null, smtpLogin: null});
		const win = newWindow();
		await (win as any).detect();

		const account = calls.find(c => c[0] == "EmailAccount/set")![1].create.account;
		expect(account.smtpUsername).to.equal(null);
		expect(account.smtpPassword).to.equal("");
	});

	it("Fills the address as username when nothing was found", async () => {
		responses["EmailAccount/detect"] = {found: false};
		const win = newWindow();
		await (win as any).detect();

		expect(calls.map(c => c[0])).not.to.include("EmailAccount/set");
		expect(win.form.findField("username")!.value).to.equal("jane@example.com");
	});

	it("An update leaves out empty passwords and the identity, and doesn't touch the SMTP login unless it changed", () => {
		const win = new AccountWindow({id: "5", username: "jane", permissionLevel: 30} as EmailAccount, []);
		(win as any).smtpAuthField.value = false;
		(win as any).smtpAuthField.trackReset();

		const data: Record<string, any> = {password: "", smtpPassword: "", identity: {name: "x"}, imapEncryption: "", saveSent: false};
		(win as any).cleanValues(data);
		expect(data).to.deep.equal({imapEncryption: null, saveSent: false});
	});
	it("Uses its own SMTP login when the server has another username", async () => {
		responses["EmailAccount/detect"] = detected({smtpUsername: "jane@example.com"});
		const win = newWindow();
		await (win as any).detect();

		const account = calls.find(c => c[0] == "EmailAccount/set")![1].create.account;
		expect(account).to.include({forceSmtpLogin: false, smtpUsername: "jane@example.com", smtpPassword: "secret"});
	});

	it("Checks the login before saving changed server settings, and saves only when the user wants to after a refusal", async () => {
		const win = new AccountWindow({id: "5", username: "jane", permissionLevel: 50} as EmailAccount, []);
		(win as any).mask = () => {};
		(win as any).unmask = () => {};
		win.form.value = {host: "mail.example.com", port: 143, imapEncryption: "", username: "jane", smtpHost: "mail.example.com", smtpPort: 25, smtpEncryption: "", forceSmtpLogin: true} as any;
		(win as any).smtpAuthField.value = true;
		(win as any).updateSmtpAuth();
		win.form.trackReset();
		(win as any).smtpAuthField.trackReset();
		expect((win as any).serverSettingsModified()).to.equal(false);

		win.form.findField("host")!.value = "imap.example.com";
		expect((win as any).serverSettingsModified()).to.equal(true);

		responses["EmailAccount/verify"] = {imapLogin: "refused", imapError: "NO [AUTHENTICATIONFAILED]", smtpLogin: "ok", smtpError: null};
		let asked = "";
		const confirm = (Window as any).confirm;
		(Window as any).confirm = async (text: string) => {
			asked = text;
			return false;
		};
		try {
			expect(await (win as any).verifyLogin()).to.equal(false);
		} finally {
			(Window as any).confirm = confirm;
		}
		expect(asked).to.contain("NO [AUTHENTICATIONFAILED]");
		// the stored password is used on the server; the SMTP server gets the IMAP login
		expect(calls.find(c => c[0] == "EmailAccount/verify")![1]).to.include({
			id: "5", host: "imap.example.com", username: "jane", password: undefined, smtpUsername: null, forceSmtpLogin: true
		});
	});
});
