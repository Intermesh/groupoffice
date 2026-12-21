import {expect} from "chai";
import {client, modules} from "@intermesh/groupoffice-core";
import {readEmail} from "../script/composeActions.js";
import {MessageReader} from "../script/MessageBody.js";

describe("composeActions", () => {
	describe("readEmail", () => {
		const encrypted = {id: "7", messageId: ["m@example.com"], htmlBody: [], textBody: [], attachments: [{type: "application/pkcs7-mime"}], bodyValues: {}};
		const jmap = client.jmap, getExtensions = modules.getExtensions;
		let readers: MessageReader[] = [];

		beforeEach(() => {
			(client as any).jmap = async () => ({list: [encrypted]});
			(modules as any).getExtensions = () => readers;
		});

		afterEach(() => {
			(client as any).jmap = jmap;
			(modules as any).getExtensions = getExtensions;
		});

		const reader = (body: any): MessageReader => ({
			handles: (email: any) => email.attachments[0]?.type === "application/pkcs7-mime",
			read: async () => ({}),
			readBody: async () => body
		});

		it("Uses the body of the reader and keeps the other properties", async () => {
			readers = [reader({htmlBody: [{type: "text/plain", partId: "1"}], bodyValues: {"1": {value: "Secret"}}})];
			const email = await readEmail("7");
			expect(email.messageId).to.deep.equal(["m@example.com"]);
			expect(email.bodyValues["1"].value).to.equal("Secret");
			expect(email.attachments).to.deep.equal([], "Not the encrypted part");
		});

		it("Has an empty body when the reader can't read it", async () => {
			readers = [reader(undefined)];
			const email = await readEmail("7");
			expect(email.htmlBody).to.deep.equal([]);
			expect(email.attachments).to.deep.equal([]);
		});

		it("Reads a message without a reader as it is", async () => {
			readers = [];
			expect(await readEmail("7")).to.equal(encrypted);
		});
	});
});
